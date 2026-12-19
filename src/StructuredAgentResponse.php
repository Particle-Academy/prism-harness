<?php

declare(strict_types=1);

namespace Prism\Harness;

use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\RunOutcome;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Structured\Response;
use Prism\Prism\ValueObjects\ToolApprovalRequest;

/**
 * One structured run's result: the document, and the text it was read from.
 *
 * BOTH, not one. `structured()` is the object the caller asked for, and
 * `text()` is what the model actually sent — which is also exactly what the
 * thread stored, so a transcript and a parse can be compared rather than
 * trusted. When a later turn reads the conversation back, it reads the text.
 *
 * Separate from {@see AgentResponse} because the runs differ in what they can
 * end as. A structured run returns a checked document, raises, or stops for a
 * person ({@see self::awaitingApproval()}), and then it has NO document yet:
 * {@see self::structured()} is empty and `$response->structured` is null
 * (G-405). `text()` is still the transcript, never a checked document.
 */
final readonly class StructuredAgentResponse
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
        /**
         * The calls this turn waits on, each a tool that outlasts the turn
         * (G-391.6 A). Never a hash or a capability.
         *
         * @var list<array{toolCallId: string, toolName: string, deadlineAt: int, handle: ?string}>
         */
        public array $awaitingTool = [],
        /** Blank end_turn continuations the run took (G-391.3). */
        public int $blankContinuations = 0,
        /**
         * The run ended EMPTY (G-391.3): its last step was a blank end_turn
         * and the bounded continuations did not recover it. Not an error, and
         * never a clean finish: read {@see self::isEmpty()} or
         * {@see self::outcome()}.
         */
        public bool $empty = false,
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

    /**
     * The parsed document, checked against the schema before it got here.
     *
     * Never null: a run that could not produce one raised
     * {@see StructuredSchemaViolation} instead of returning this object.
     *
     * EMPTY while the run is stopped for a person ({@see self::awaitingApproval()}):
     * a parked turn has no document (G-405). A provider may write one on the
     * step that stopped, and that one was never checked against the schema,
     * so it is not returned here, and `$response->structured` is null. Only
     * the turn that answers after the decision returns a document, checked.
     *
     * @return array<mixed>
     */
    public function structured(): array
    {
        if ($this->awaitingApproval()) {
            return [];
        }

        return $this->response->structured ?? [];
    }

    /** The document as the model wrote it, which is what the thread holds. */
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
     * Whether the run stopped for a person (round 13): a call it made needs
     * an approval. Such a turn has no document yet, and {@see self::structured()}
     * is empty; it is not a failure, so do not retry it. Answer the approvals
     * with Session::decide() / approve(), as for {@see AgentResponse}.
     */
    public function awaitingApproval(): bool
    {
        return in_array($this->response->finishReason, [FinishReason::Pause, FinishReason::ToolCalls], true)
            && ($this->pendingApprovals() !== [] || $this->decidedAwaitingResume);
    }

    /**
     * The approvals this run is waiting on, oldest first, read from its steps.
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
