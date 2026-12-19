<?php

declare(strict_types=1);

namespace Prism\Harness;

use Prism\Harness\Enums\Durability;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\RunOutcome;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Text\Response;
use Prism\Prism\ValueObjects\ToolApprovalRequest;

/**
 * One run's result, and where that run sat in its tree.
 *
 * The lineage is exposed HERE rather than pushed through Prism's telemetry,
 * which carries only a user and session id. Widening that would mean teaching
 * the provider shuttle about a harness concept, and the boundary this package
 * holds is that the shuttle stays a shuttle.
 *
 * It exists so a consuming application can correlate its OWN live stream —
 * thinking, tool calls, tool results, rendered as they happen — against this
 * package's durable record, without routing its streaming through here. The
 * same three identifiers are on the stored rows (`run_id` on messages,
 * `parent_thread_id` and `root_run_id` on threads), so the join works after the
 * fact as well as during.
 */
final readonly class AgentResponse
{
    public function __construct(
        public string $runId,
        public Response $response,
        /** Null for a root run — this run was not called by another. */
        public ?string $parentRunId = null,
        /** The run at the top of the tree. Equals `$runId` for a root. */
        public ?string $rootRunId = null,
        /**
         * The approval ids still pending when the run returned (G-387 round
         * 17), read from the thread after the run's end events: a host or a
         * listener may have moved the conversation past the step since. Null:
         * every request on the steps is listed.
         *
         * @var list<string>|null
         */
        public ?array $stillPending = null,
        /**
         * Why a turn that parked is no longer waiting on anything it asked
         * for (G-387 round 17, decision 8), or null: `replaced` (a row
         * written meanwhile replaced the step, and no newer step waits) or
         * `parked_elsewhere` (a newer step on the session now waits on
         * approval). Either way {@see self::awaitingApproval()} is false and
         * {@see self::pendingApprovals()} is empty.
         */
        public ?string $stoppedBecause = null,
        /**
         * True when the step this turn parked on is still the paused step but
         * every approval it asked for was decided before the turn returned
         * (decision 8 as amended): nothing is left to decide, and a resume
         * (a send with an empty prompt) acts on the decisions. Then
         * {@see self::awaitingApproval()} is true with no pending approvals.
         */
        public bool $decidedAwaitingResume = false,
        /** Blank end_turn continuations the run took (G-391.3). */
        public int $blankContinuations = 0,
        /**
         * The run ended EMPTY (G-391.3): its last step was a blank end_turn
         * and the bounded continuations did not recover it. Not an error, and
         * never a clean finish: read {@see self::isEmpty()} or
         * {@see self::outcome()}.
         */
        public bool $empty = false,
        /**
         * The calls this turn waits on, each a tool that outlasts the turn
         * (G-391.6 A). Never a hash or a capability.
         *
         * @var list<array{toolCallId: string, toolName: string, deadlineAt: int, handle: ?string}>
         */
        public array $awaitingTool = [],
        /**
         * How many injected messages (G-391.4) were still undelivered when
         * the run ended: the turn finished before a step boundary took them.
         * They are not lost: the session's next turn opens with them.
         */
        public int $injectionsCarried = 0,
    ) {}

    /**
     * The calls this turn waits on (G-391.6 A): empty unless the run ended
     * `awaiting_tool`. Each completes through {@see Session::completeTool()}.
     *
     * @return list<array{toolCallId: string, toolName: string, deadlineAt: int, handle: ?string}>
     */
    public function awaitingTool(): array
    {
        return $this->awaitingTool;
    }

    /**
     * Whether the run ended with nothing for the person (G-391.3): a blank
     * end_turn its continuations did not recover. A host MUST check this (or
     * {@see self::outcome()}); the text is empty and it is not success.
     */
    public function isEmpty(): bool
    {
        return $this->empty;
    }

    /**
     * What the host must do with the run: `completed`, `empty`,
     * `awaiting_approval`, `awaiting_tool`, `max_steps`, `max_tokens`,
     * `refusal` or `failed`. A run holding a call that outlasts the turn
     * (G-391.6 A) reads `awaiting_tool`, never `completed` or `max_steps`.
     */
    public function outcome(): string
    {
        return RunOutcome::outcome($this->response->finishReason, $this->awaitingApproval(), $this->empty, $this->awaitingTool !== []);
    }

    /** Normalised provider truth: `end_turn`, `max_tokens`, `max_turn_requests`, `refusal`; null on a failure. */
    public function stopReason(): ?string
    {
        return RunOutcome::stopReason($this->response->finishReason, $this->awaitingApproval(), $this->empty, $this->awaitingTool !== []);
    }

    /** The provider's own stop reason, raw, or null when it gave none. */
    public function providerStopReason(): ?string
    {
        return RunOutcome::providerStopReason($this->response->raw);
    }

    /** True only for a run that failed; an empty run is not an error. */
    public function isError(): bool
    {
        return RunOutcome::isError($this->response->finishReason);
    }

    public function text(): string
    {
        return $this->response->text;
    }

    /**
     * The identifiers a consuming app joins its stream on.
     *
     * @return array{run_id: string, parent_run_id: string|null, root_run_id: string}
     */
    public function correlation(): array
    {
        return [
            'run_id' => $this->runId,
            'parent_run_id' => $this->parentRunId,
            'root_run_id' => $this->rootRunId ?? $this->runId,
        ];
    }

    public function isChildRun(): bool
    {
        return $this->parentRunId !== null;
    }

    /**
     * Whether this run stopped on a tool that needs a human.
     *
     * NOT a failure, and the distinction matters more here than almost
     * anywhere else in the package: a caller that treats this as an error will
     * retry, and retrying discards the half-executed action a person was asked
     * to authorise. That is the exact loss the durable state slot exists to
     * prevent — see {@see Durability}.
     */
    public function awaitingApproval(): bool
    {
        // ToolCalls as well as Pause. A real provider handler that stops on a
        // tool awaiting approval finishes with ToolCalls; only a fake reported
        // Pause, so this read false for every real run with a pending approval
        // and the documented `if ($response->awaitingApproval())` never fired.
        return in_array($this->response->finishReason, [FinishReason::Pause, FinishReason::ToolCalls], true)
            && ($this->pendingApprovals() !== [] || $this->decidedAwaitingResume);
    }

    /**
     * The approvals this run is waiting on, oldest first.
     *
     * Read from the steps rather than stored separately, so there is one
     * source of truth: the thread rows and this list are the same facts, and
     * a resume on another worker rebuilds it from storage identically.
     *
     * @return list<ToolApprovalRequest>
     */
    public function pendingApprovals(): array
    {
        $pending = [];

        foreach ($this->response->steps as $step) {
            foreach ($step->toolApprovalRequests as $request) {
                // Never one that is no longer pending (round 17).
                if ($this->stillPending === null || in_array($request->approvalId, $this->stillPending, true)) {
                    $pending[] = $request;
                }
            }
        }

        return $pending;
    }
}
