<?php

declare(strict_types=1);

namespace Prism\Harness\Models;

use Closure;
use LogicException;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Plans\PlanMachine;
use Prism\Harness\Plans\PlanRefusal;
use Prism\Harness\Sessions\SessionAddress;
use Prism\Harness\Subagents\AskedSubagents;
use Prism\Harness\Subagents\RunBudgets;
use Prism\Harness\Support\BlankTurns;
use Prism\Harness\Support\InjectedInput;
use Prism\Harness\Support\InRunRecording;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\RunLeases;
use Prism\Harness\Support\StepRows;
use Prism\Harness\Support\StoredAnswer;
use Prism\Harness\Support\UnsuppliedAtPark;
use Prism\Harness\Tools\CanonicalJson;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * What a run's own bookkeeping reads and writes of a thread: the run an
 * approval belongs to, the steps a parked run had used, the calls it wrote
 * down before they ran, and what of its step is still open.
 *
 * Every question about a step is answered by the thread's one reading of it
 * (see Thread::resolvableStep()), so a plan, a cancel or a reaped run never
 * sees another state of an approval than the run that resolves it.
 *
 * @internal
 *
 * @phpstan-require-extends Thread
 */
trait ThreadRunState
{
    /** The payload key marking a result row a runner start ended calls with. */
    public const ENDED_BY_START = 'harness_ended_by_start';

    /**
     * The payload key on a step's row naming the calls whose tool no source
     * supplied when the step parked: a list of `{tool_call_id, approval_id}`.
     * A call it names never runs, whatever is decided or registered later.
     */
    public const UNSUPPLIED_AT_PARK = 'harness_unsupplied';

    /** What a call of a superseded step reads, by the name this package's other classes use. */
    public const SUPERSEDED_RESULT = self::REPLACED_REASON;

    /**
     * What a gated call no person was asked about is answered when its step
     * is resumed: it needs an approval and none was requested. Core's own
     * answer for a gated call with no approval response.
     */
    public const NO_APPROVAL_RESULT = self::NO_ANSWER_RESULT;

    /**
     * Whether a tool is in this thread's session's offer now: set by the
     * session that hands the thread out. A thread reached any other way has
     * none (see unsuppliedNames()).
     *
     * @var (Closure(string): bool)|null
     */
    private ?Closure $offerProbe = null;

    /**
     * @internal Set by the session that hands this thread out.
     *
     * @param  Closure(string): bool  $offered
     */
    public function withOfferProbe(Closure $offered): self
    {
        $this->offerProbe = $offered;

        return $this;
    }

    /**
     * The live thread at this address, or null, creating nothing.
     *
     * @internal
     */
    public static function existingAt(SessionAddress $address): ?self
    {
        /** @var self|null $live */
        $live = static::lookupAddress($address)->first();

        return $live;
    }

    // ------------------------------------------------------------------
    // Writing
    // ------------------------------------------------------------------

    /**
     * Store one row. `$harness`: the runtime wrote it, in the column no
     * public write sets.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private function storeRow(int $position, string $type, ?string $runId, array $payload, bool $harness): ThreadMessage
    {
        /** @var ThreadMessage $row */
        $row = $this->storedMessages()->make(['position' => $position, 'type' => $type, 'run_id' => $runId, 'payload' => $payload]);
        if (ThreadMessage::hasTrustColumn($this->getConnectionName())) {
            $row->forceFill(['harness_written' => $harness]);
        }
        $row->save();

        return $row;
    }

    /** Whether the runtime wrote this stored row. */
    private static function isTrusted(mixed $stored): bool
    {
        return is_object($stored) && (bool) ($stored->harness_written ?? false);
    }

    /**
     * Inside a write's transaction: refuse the write unless the run still
     * holds its session's lease. No lease: not a fenced write.
     *
     * @param  array<array-key, mixed>|null  $lease
     */
    private static function assertLease(?array $lease): void
    {
        if ($lease !== null && is_string($lease['key'] ?? null) && is_string($lease['token'] ?? null)) {
            RunLeases::assertHeld(['key' => $lease['key'], 'token' => $lease['token']]);
        }
    }

    /**
     * What the runtime hands its one write, as writeRows() reads it. A write
     * that claimed no token carries none of it.
     *
     * @param  array<string, mixed>|null  $context  what {@see InRunRecording::take()} gave
     * @param  array{harness_steps_used: int, harness_steps_left: int}|null  $parked
     * @param  list<array{message: mixed, approvals: list<string>}>  $ended
     * @param  array{key: string, token: string}|null  $lease
     * @return array{trusted: bool, parked: array{harness_steps_used: int, harness_steps_left: int}|null, ended: list<array{message: mixed, approvals: list<string>}>, journal: list<int>, lease: array<array-key, mixed>|null, marks: BlankTurns|null, person: list<array{message: UserMessage, meta: array<string, mixed>}>, asking: array<array-key, mixed>, plans: list<array{session: string, plan: string, step: string}>, subagents: array<array-key, mixed>|null, asked_subagents: array{0?: mixed}}
     */
    private static function runFacts(?array $context, ?array $parked = null, array $ended = [], ?array $lease = null): array
    {
        $person = [];
        foreach (is_array($context['person'] ?? null) ? $context['person'] : [] as $entry) {
            if (is_array($entry) && ($entry['message'] ?? null) instanceof UserMessage && is_array($entry['meta'] ?? null)) {
                $person[] = ['message' => $entry['message'], 'meta' => $entry['meta']];
            }
        }

        return [
            'trusted' => $context !== null,
            'parked' => $parked,
            'ended' => $ended,
            'journal' => array_values(array_filter(is_array($context['journal'] ?? null) ? $context['journal'] : [], 'is_int')),
            'lease' => is_array($context['lease'] ?? null) ? $context['lease'] : $lease,
            'marks' => ($context['marks'] ?? null) instanceof BlankTurns ? $context['marks'] : null,
            'person' => $person,
            'asking' => is_array($context['asking'] ?? null) ? $context['asking'] : [],
            'plans' => self::planSteps($context['plans'] ?? null),
            // What the run's mode declares; or the list a held step was kept
            // with, handed on as it is.
            'subagents' => is_array($context['subagents'] ?? null) ? $context['subagents'] : null,
            'asked_subagents' => $context !== null && array_key_exists('asked_subagents', $context) ? [$context['asked_subagents']] : [],
        ];
    }

    /**
     * `$payload` with what the run says of this row, each key beside the
     * message and never inside it.
     *
     * @param  array<string, mixed>  $payload
     * @param  array{trusted: bool, parked: array{harness_steps_used: int, harness_steps_left: int}|null, ended: list<array{message: mixed, approvals: list<string>}>, journal: list<int>, lease: array<array-key, mixed>|null, marks: BlankTurns|null, person: list<array{message: UserMessage, meta: array<string, mixed>}>, asking: array<array-key, mixed>, plans: list<array{session: string, plan: string, step: string}>, subagents: array<array-key, mixed>|null, asked_subagents: array{0?: mixed}}  $facts
     * @return array{0: array<string, mixed>, 1: bool} the payload, and whether the row is the harness's own
     */
    private function withRunFacts(array $payload, object $message, array $facts): array
    {
        if ($message instanceof AssistantMessage && $message->toolApprovalRequests !== []) {
            // The steps the parked run used, its children included, and
            // what it had left: the count its resume continues.
            $payload = [...$payload, ...($facts['parked'] ?? [])];
            $asked = self::approvalsAskedByRun($message, $facts);
            if ($asked !== []) {
                $payload[self::ASKED_BY_RUN] = $asked;
            }
            if ($facts['trusted'] && $facts['plans'] !== []) {
                $payload[self::ASKED_FOR_PLAN] = $facts['plans'];
            }
            if ($facts['asked_subagents'] !== []) {
                $payload[self::ASKED_SUBAGENTS] = $facts['asked_subagents'][0];
            } elseif ($facts['subagents'] !== null) {
                $payload[self::ASKED_SUBAGENTS] = AskedSubagents::entries(self::requestedToolNames($message), $facts['subagents']);
            }
        }
        foreach ($facts['ended'] as $ended) {
            if ($message instanceof ToolResultMessage && $ended['message'] === $message) {
                // These calls were ended, never run. A tool controls only its
                // result text, never this key.
                $payload[self::ENDED_BY_START] = ['approval_ids' => array_values(array_filter($ended['approvals'], 'is_string'))];
            }
        }
        if ($message instanceof AssistantMessage || $message instanceof UserMessage) {
            $payload = [...$payload, ...($facts['marks']?->rowFor($message) ?? [])];
        }
        foreach ($facts['person'] as $entry) {
            if ($entry['message'] === $message) {
                // A person's injected message is the person's row, even
                // inside the run's own write.
                return [[...$payload, InjectedInput::ROW_KEY => $entry['meta']], false];
            }
        }

        return [$payload, $facts['trusted']];
    }

    /**
     * The payload key of a paused step naming the plan steps its run worked
     * on. Written with the question, so it is there before the plan itself
     * knows of the approval.
     */
    public const ASKED_FOR_PLAN = 'harness_asked_for_plan';

    /**
     * @internal
     *
     * @return list<array{session: string, plan: string, step: string}>
     */
    public static function planSteps(mixed $stored): array
    {
        $steps = [];
        foreach (is_array($stored) ? $stored : [] as $step) {
            if (is_array($step) && is_string($step['session'] ?? null) && is_string($step['plan'] ?? null) && is_string($step['step'] ?? null)) {
                $steps[] = ['session' => $step['session'], 'plan' => $step['plan'], 'step' => $step['step']];
            }
        }

        return $steps;
    }

    /**
     * The plan steps this approval was asked for, as the harness's own row
     * says; none for a question of an ordinary turn or of the application.
     *
     * @internal
     *
     * @return list<array{session: string, plan: string, step: string}>
     */
    public function approvalPlans(string $approvalId): array
    {
        $stored = $this->askingRow($approvalId);

        return self::isTrusted($stored) && is_array($stored->payload ?? null) ? self::planSteps($stored->payload[self::ASKED_FOR_PLAN] ?? null) : [];
    }

    /**
     * The plan steps the questions of the paused step were asked for: what a
     * turn with no message goes on with.
     *
     * @internal
     *
     * @return list<array{session: string, plan: string, step: string}>
     */
    public function pausedStepPlans(): array
    {
        $approvalId = $this->pausedApprovalIds()[0] ?? null;

        return $approvalId === null ? [] : $this->approvalPlans($approvalId);
    }

    /**
     * The payload key of a paused step naming what each tool it asks for was:
     * which subagent, or none ({@see AskedSubagents}).
     */
    public const ASKED_SUBAGENTS = 'harness_asked_subagents';

    /**
     * What is stored of the subagents the paused step asks for: whether the
     * application recorded the step, the run that asked, and the list, read
     * from a row the harness wrote only. `known` is false where there is none.
     *
     * @internal
     *
     * @return array{host: bool, run: string, known: bool, asked: mixed}|null
     */
    public function pausedStepSubagents(): ?array
    {
        $step = $this->resolvableStep();
        if ($step === null) {
            return null;
        }
        $stored = $this->rowAt($step['position']);
        $payload = self::isTrusted($stored) && is_array($stored->payload ?? null) ? $stored->payload : [];
        $run = $stored->run_id ?? null;

        return [
            'host' => self::recordedByHost($step['assistant']),
            'run' => is_string($run) ? $run : '',
            'known' => array_key_exists(self::ASKED_SUBAGENTS, $payload),
            'asked' => $payload[self::ASKED_SUBAGENTS] ?? null,
        ];
    }

    /**
     * The payload key of a paused step naming the approvals the run asked for
     * itself: neither the mode nor the tool asks for them.
     */
    public const ASKED_BY_RUN = 'harness_asked_by_run';

    /**
     * @param  array{trusted: bool, asking: array<array-key, mixed>, ...}  $facts  see runFacts()
     * @return list<string> the approval ids
     */
    private static function approvalsAskedByRun(AssistantMessage $step, array $facts): array
    {
        if (! $facts['trusted'] || $facts['asking'] === []) {
            return [];
        }
        $calls = array_filter($step->toolCalls, static fn (ToolCall $call): bool => isset($facts['asking'][$call->name]));
        $ids = array_fill_keys(array_map(static fn (ToolCall $call): string => $call->id, $calls), true);

        return array_values(array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId,
            array_filter($step->toolApprovalRequests, static fn (ToolApprovalRequest $request): bool => isset($ids[$request->toolCallId]))));
    }

    /**
     * Whether a run asked a person about this call itself. Read from a row the
     * harness wrote only: what an application's row says of it counts for nothing.
     */
    private function askedByRun(AssistantMessage $step, int $position, ToolCall $call): bool
    {
        $stored = $this->rowAt($position);
        $asked = self::isTrusted($stored) && is_array($stored->payload ?? null) ? ($stored->payload[self::ASKED_BY_RUN] ?? null) : null;

        return is_array($asked) && array_filter($step->toolApprovalRequests,
            static fn (ToolApprovalRequest $request): bool => $request->toolCallId === $call->id && in_array($request->approvalId, $asked, true)) !== [];
    }

    /**
     * The tools the steps of `$messages` ask about that no source supplies
     * now. The session that handed the thread out answers from its offer; a
     * source that fails is never read as "not supplied": the write fails.
     *
     * Without a session only what is certain counts: no registration for the
     * thread's agent could supply the tool, and it is not one the harness adds
     * itself. A tool a provider may supply is known only to a session, so
     * nothing is said of it.
     *
     * @param  list<Message>  $messages
     * @return array<array-key, true> by tool name
     */
    private function unsuppliedNames(array $messages): array
    {
        $supplied = [];
        foreach ($messages as $message) {
            if (! $message instanceof AssistantMessage || $message->toolApprovalRequests === []) {
                continue;
            }
            foreach ($message->toolCalls as $call) {
                $supplied[$call->name] ??= $this->offerProbe !== null ? ($this->offerProbe)($call->name) : $this->maySupply($call->name);
            }
        }

        return array_fill_keys(array_keys(array_filter($supplied, static fn (bool $is): bool => ! $is)), true);
    }

    /** Whether a tool of this name could be offered to this thread's agent in any session. */
    private function maySupply(string $name): bool
    {
        return app(ToolRegistry::class)->forAgent($this->agent_id)->mayProvide($name)
            || $name === 'skill_read' || in_array($name, PlanMachine::TOOLS, true)
            || app(ModeRegistry::class)->forAgent($this->agent_id)->declaresSubagent($name);
    }

    /**
     * The calls of `$step` whose tool `$unsupplied` names, each by its id and
     * the approval asked for it.
     *
     * @param  array<array-key, true>  $unsupplied  see unsuppliedNames()
     * @return list<array{tool_call_id: string, approval_id: string|null}>
     */
    private static function unsuppliedCalls(AssistantMessage $step, array $unsupplied): array
    {
        $entries = [];
        foreach ($step->toolCalls as $call) {
            if (! isset($unsupplied[$call->name])) {
                continue;
            }
            $asked = array_values(array_filter($step->toolApprovalRequests, static fn (ToolApprovalRequest $request): bool => $request->toolCallId === $call->id));
            $entries[] = ['tool_call_id' => $call->id, 'approval_id' => ($asked[0] ?? null)?->approvalId];
        }

        return $entries;
    }

    /**
     * Remove the rows of the calls whose results this write stores: a call
     * stays written down until its result is durable, and never after.
     *
     * @param  list<int>  $ids
     */
    private function removeJournal(array $ids, string $runId): void
    {
        if ($ids === []) {
            return;
        }
        $owned = $this->storedMessages()->whereIn('id', $ids)->where('run_id', $runId);
        if (ThreadMessage::hasTrustColumn($this->getConnectionName())) {
            $owned->where('harness_written', true);
        }
        $owned->delete();
    }

    /**
     * Record, before it runs, an ungated call the runtime is about to run
     * inside a model step. The call's step is not stored yet, so the row
     * names the call itself. The write that stores the call's result removes
     * it; one left standing is sent as interrupted. The row's id.
     *
     * @internal Called by the runtime, inside its own token window.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public function recordJournal(string $runId, string $toolName, array $arguments): int
    {
        $context = InRunRecording::take($runId);
        if ($context === null) {
            throw new LogicException('Only the harness runtime records a journal row.');
        }
        $lease = is_array($context['lease'] ?? null) ? $context['lease'] : null;

        return $this->deciding(function () use ($runId, $toolName, $arguments, $lease): int {
            self::assertLease($lease);
            $row = $this->storeRow((int) $this->storedMessages()->max('position') + 1, MessageMapper::TYPE_TOOL_RESULT, $runId,
                self::journalPayload($toolName, $arguments), true);
            self::assertLease($lease);
            $this->afterRecording();

            return (int) $row->getKey();
        });
    }

    /**
     * The stored payload of a journal row. Pure.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function journalPayload(string $toolName, array $arguments): array
    {
        return [...MessageMapper::toArray(new ToolResultMessage([])), StepRows::JOURNAL => ['tool_name' => $toolName, 'args' => $arguments]];
    }

    /**
     * The call a journal row still standing names, with its one outcome, as
     * it is sent; null for any other row. Read only on a row the runtime
     * wrote.
     *
     * @return array{0: AssistantMessage, 1: ToolResultMessage}|null
     */
    private static function journalledCall(mixed $stored): ?array
    {
        $payload = self::isTrusted($stored) && is_array($stored->payload ?? null) ? $stored->payload : [];
        $journal = $payload[StepRows::JOURNAL] ?? null;
        if (! is_array($journal) || ! is_string($journal['tool_name'] ?? null)) {
            return null;
        }
        $arguments = is_array($journal['args'] ?? null) ? $journal['args'] : [];
        $position = (int) $stored->position;
        $call = new ToolCall(StepRows::JOURNAL_ITEM_ID.$position, $journal['tool_name'], $arguments, StepRows::JOURNAL_CALL_ID.$position);

        return [
            new AssistantMessage('', [$call]),
            new ToolResultMessage([new ToolResult($call->id, $call->name, $arguments, self::INTERRUPTED_RESULT, $call->resultId)]),
        ];
    }

    // ------------------------------------------------------------------
    // Reading
    // ------------------------------------------------------------------

    /**
     * The user rows that name one of these injection ids, as
     * {@see InjectedInput::alreadyRecorded()} reads them.
     *
     * @internal
     *
     * @param  list<string>  $ids
     * @return list<array{type: mixed, run_id: mixed, payload: mixed}>
     */
    public function injectedRows(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = [];
        $query = (new ThreadMessage)->setConnection($this->getConnectionName())->newQuery()->where('thread_id', $this->getKey())->where('type', 'user')
            ->whereNotNull('run_id')->whereIn('payload->'.InjectedInput::ROW_KEY.'->id', $ids);
        foreach ($query->get() as $row) {
            $rows[] = ['type' => $row->type, 'run_id' => $row->run_id, 'payload' => $row->payload];
        }

        return $rows;
    }

    /**
     * The highest stored position (0 for an empty thread).
     *
     * @internal Read by the runtime when a run reads its history.
     */
    public function lastPosition(): int
    {
        return (int) $this->storedMessages()->max('position');
    }

    /**
     * The paused step with its open calls, or null when the conversation has
     * moved past it: every call has an outcome, and a reply or a message
     * stands behind it.
     *
     * @param  string|null  $exceptStartedBy  a run whose own started calls still count as open
     * @return array{assistant: AssistantMessage, position: int, open: list<ToolCall>, run_id: ?string, payload: array<array-key, mixed>, trusted: bool}|null
     */
    private function waitingStep(?string $exceptStartedBy = null): ?array
    {
        return $this->readOnce(function () use ($exceptStartedBy): ?array {
            $step = $this->resolvableStep($exceptStartedBy);
            if ($step === null) {
                return null;
            }
            $open = $this->callsWithoutResult($step['assistant']->toolCalls, $step['results']);
            if ($open === [] && ($step['replied'] !== null
                || $this->storedMessages()->where('type', MessageMapper::TYPE_USER)->where('position', '>', $step['position'])->exists())) {
                return null;
            }
            $stored = $this->rowAt($step['position']);
            $trusted = self::isTrusted($stored);

            return [
                'assistant' => $step['assistant'],
                'position' => $step['position'],
                'open' => $open,
                'run_id' => $trusted && is_string($stored->run_id ?? null) && $stored->run_id !== '' ? $stored->run_id : null,
                'payload' => is_array($stored->payload ?? null) ? $stored->payload : [],
                'trusted' => $trusted,
            ];
        });
    }

    /**
     * Those approvals of `$step` whose call has no outcome yet.
     *
     * @param  array{assistant: AssistantMessage, open: list<ToolCall>, ...}  $step
     * @return list<string>
     */
    private function openApprovals(array $step): array
    {
        $open = array_fill_keys(array_map(static fn (ToolCall $call): string => $call->id, $step['open']), true);
        $asked = array_filter($step['assistant']->toolApprovalRequests, static fn (ToolApprovalRequest $request): bool => isset($open[$request->toolCallId]));
        $ids = array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId, $asked);

        return array_values(array_unique(array_diff($ids, $this->replacedApprovalIds(), $this->answeredApprovalIds())));
    }

    /**
     * The run that wrote the paused step, when the runtime wrote it.
     *
     * @internal Read by the runtime after a parked turn's end events.
     */
    public function pausedStepRunId(): ?string
    {
        return $this->waitingStep()['run_id'] ?? null;
    }

    /**
     * Every approval id the paused step asked for, answered or not. A turn
     * with no new message continues exactly these calls.
     *
     * @internal
     *
     * @return list<string>
     */
    public function pausedApprovalIds(): array
    {
        return $this->waitingStep() === null ? [] : $this->requestedApprovalIds();
    }

    /**
     * The approval ids the paused step still waits on: asked for, not
     * decided, and the call has no outcome. An approval an earlier version
     * recorded that has to be given again waits too.
     *
     * @internal
     *
     * @return list<string>
     */
    public function pendingApprovalIds(): array
    {
        return $this->readOnce(function (): array {
            $step = $this->waitingStep();
            if ($step === null) {
                return [];
            }
            $decided = $this->approvalDecisions();

            return array_values(array_filter($this->openApprovals($step), static fn (string $id): bool => ! isset($decided[$id])));
        });
    }

    /**
     * The decision that stands for every decided approval: true when it is
     * an approval that a run may still act on or has acted on.
     *
     * @internal
     *
     * @return array<string, bool>
     */
    public function approvalDecisions(): array
    {
        return $this->readOnce(fn (): array => array_diff_key($this->recordedDecisions(), $this->approvalsToGiveAgain()));
    }

    /**
     * approvalDecisions() as a person reads them: an approved call that was
     * started, or has a result, before the first denial of it reads approved.
     * That denial came too late to stop it, and `denied` would say that it
     * did. Nothing that decides whether a call starts reads this.
     *
     * @internal Read for an approval's status and for a plan.
     *
     * @return array<string, bool>
     */
    public function reportedDecisions(): array
    {
        return $this->readOnce(function (): array {
            $decided = $this->approvalDecisions();
            $denied = array_filter($decided, static fn (bool $approved): bool => ! $approved);

            return $denied === [] ? $decided : array_replace($decided, array_intersect_key($this->approvalsDeniedTooLate(), $denied));
        });
    }

    /**
     * The approvals whose call was started, or got its result, behind a
     * stored approval and before any denial. One whose question or call is
     * not the only one with its id is left out, and so is one whose started
     * call was then refused for want of an approval: it did not run.
     *
     * @return array<string, true>
     */
    private function approvalsDeniedTooLate(): array
    {
        ['omit' => $omit, 'recovery' => $recovery, 'ignored' => $ignored] = $this->unreplayableRows();
        $rows = $steps = $asking = $yes = $no = $started = [];
        $asked = self::NOTHING_ASKED;
        $newest = 0;
        foreach ($this->rows() as $stored) {
            $at = (int) $stored->position;
            $leftOut = isset($omit[$at]) && ! isset($recovery[$at]);
            $asked = self::askedWith($asked, $stored, $leftOut);
            if (! isset($omit[$at])) {
                $rows[$at] = $stored;
                $message = $stored->type === MessageMapper::TYPE_ASSISTANT ? self::storedMessage($stored) : null;
                if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                    $steps[$newest = $at] = $message;
                    foreach ($message->toolApprovalRequests as $request) {
                        $asking[$request->approvalId][] = [$at, $request->toolCallId];
                    }
                }
                foreach ($stored->type === MessageMapper::TYPE_TOOL_RESULT ? self::startedMarks($stored) : [] as $start) {
                    // A mark that does not say its step means the newest one before it.
                    $of = $start['step'] ?: $newest;
                    foreach (isset($steps[$of]) ? self::startedCalls($start, $steps[$of]) : [] as $call) {
                        $started[$of][$call->id] ??= $at;
                    }
                }
            }
            if ($leftOut && ! isset($ignored[$at])) {
                continue;
            }
            foreach (StoredAnswer::ofRow((string) $stored->type, is_array($stored->payload ?? null) ? $stored->payload : []) as $response) {
                if (! $response['approved'] || isset($recovery[$at])) {
                    foreach (array_keys(self::denied($response['approval_id'], null, $asked)) as $id) {
                        $no[$id] ??= $at;
                    }
                } elseif (! $leftOut) {
                    $yes[$response['approval_id']] ??= $at;
                }
            }
        }

        $late = [];
        foreach (array_intersect_key($asking, $yes, $no) as $id => $questions) {
            [$position, $callId] = $questions[0];
            $calls = array_values(array_filter($steps[$position]->toolCalls, static fn (ToolCall $call): bool => $call->id === $callId));
            if (count($questions) !== 1 || count($calls) !== 1 || $yes[$id] <= $position || $yes[$id] >= $no[$id]) {
                continue;
            }
            $outcome = $this->outcomeOf((string) $id);
            $start = $started[$position][$callId] ?? null;
            if ($start !== null) {
                if ($start > $yes[$id] && $start < $no[$id] && ! self::refusedAfterStart($outcome)) {
                    $late[$id] = true;
                }

                continue;
            }
            // Stored by a version that wrote no started row: its result says that it ran.
            $before = static fn (int $end): array => array_filter($rows, static fn (int $at): bool => $at < $end, ARRAY_FILTER_USE_KEY);
            if (! (is_string($outcome) && preg_match(self::NOT_RUN, $outcome) === 1)
                && $this->hasOwnResult($before($no[$id]), $position, $calls[0], $omit)
                && ! $this->hasOwnResult($before($yes[$id]), $position, $calls[0], $omit)) {
                $late[$id] = true;
            }
        }

        return $late;
    }

    /**
     * Whether a started call reads that it was refused after its started row
     * was stored: a denial can still arrive between the two, and then the
     * run's own check for each gated call, or a plan tool's, stops it.
     */
    private static function refusedAfterStart(mixed $outcome): bool
    {
        return in_array($outcome, [
            'Not run: this call needs approval, and none is recorded.',
            PlanRefusal::forModel('plan.not_waiting'),
            PlanRefusal::forModel('plan.no_running_step'),
        ], true);
    }

    /**
     * The approvals of the paused step a person has decided and whose call
     * has no outcome yet: decisions a resume would act on.
     *
     * @internal
     *
     * @return list<string>
     */
    public function decidedApprovalIdsAwaitingResult(): array
    {
        return $this->readOnce(function (): array {
            $step = $this->waitingStep();
            if ($step === null) {
                return [];
            }
            $decided = $this->approvalDecisions();

            return array_values(array_filter($this->openApprovals($step), static fn (string $id): bool => isset($decided[$id])));
        });
    }

    /** Whether a resume has a person's decision to act on. @internal */
    public function decidedCallsAwaitingResult(): bool
    {
        return $this->decidedApprovalIdsAwaitingResult() !== [];
    }

    /**
     * Those of them that stand approved: a denial may still revoke them.
     *
     * @internal
     *
     * @return list<string>
     */
    public function approvedIdsAwaitingRun(): array
    {
        return $this->readOnce(function (): array {
            $decided = $this->approvalDecisions();

            return array_values(array_filter($this->decidedApprovalIdsAwaitingResult(), static fn (string $id): bool => $decided[$id]));
        });
    }

    /**
     * Whether a step newer than `$position` that the run `$runId` did not
     * write is now the paused step and waits on approval, or on a run that
     * acts on one. The run then takes no further model step: its answer would
     * replace the step a caller was just told is waiting.
     *
     * @internal Read by the runtime before each model step.
     */
    public function parkedAfter(int $position, string $runId): bool
    {
        $step = $this->waitingStep();

        return $step !== null && $step['position'] > $position && $step['run_id'] !== $runId && $this->openApprovals($step) !== [];
    }

    /**
     * The tool scope of the approval a resume would act on: `trusted` when
     * it is the offer the harness stored with its own step. The step of an
     * application, or of an older worker, has none, and each tool it asks for
     * needs a person for the whole resumed run. `requested` names the tools
     * the step asked a person about.
     *
     * @internal
     *
     * @return array{names: list<string>, trusted: bool, requested: list<string>}|null
     */
    public function approvalToolScope(): ?array
    {
        return $this->readOnce(function (): ?array {
            $names = $this->approvalToolNames();
            $step = $names === null ? null : $this->resolvableStep();
            if ($names === null || $step === null) {
                return null;
            }
            $stored = $this->rowAt($step['position'])->payload['harness_tool_names'] ?? null;

            return [
                'names' => $names,
                'trusted' => ! self::recordedByHost($step['assistant']) && is_array($stored) && array_values(array_unique($stored, SORT_REGULAR)) === $names,
                'requested' => self::requestedToolNames($step['assistant']),
            ];
        });
    }

    /**
     * What the run paused at the end of the conversation wrote it had used:
     * `none` when nothing waits on an approval, `absent` for a row without
     * the count or not written by the runtime, `invalid` for a value the
     * runtime could not have written, `valid` with the count otherwise.
     *
     * @internal Read by the runtime once, when a run that resumes it begins.
     *
     * @return array{0: 'none'|'absent'|'invalid'|'valid', 1: ?int}
     */
    public function pausedStepsUsed(): array
    {
        $omit = $this->unreplayableRows()['omit'];
        foreach ($this->rows(newestFirst: true) as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            if ($stored->type === MessageMapper::TYPE_USER) {
                return ['none', null];
            }
            if ($stored->type !== MessageMapper::TYPE_ASSISTANT) {
                continue;
            }
            $payload = is_array($stored->payload) ? $stored->payload : [];
            if (! is_array($payload['tool_approval_requests'] ?? null) || $payload['tool_approval_requests'] === []) {
                return ['none', null];
            }
            if (! self::isTrusted($stored) || ! array_key_exists('harness_steps_used', $payload)) {
                return ['absent', null];
            }
            $used = $payload['harness_steps_used'];

            return RunBudgets::validUsed($used) ? ['valid', $used] : ['invalid', null];
        }

        return ['none', null];
    }

    /**
     * The ids of the paused step's calls whose tool was not supplied when the
     * step was stored. The harness writes that beside the message on every
     * step that asks, whoever records it: nothing in the message can set it.
     * A step stored without it names none.
     *
     * @param  array{assistant: AssistantMessage, position: int, open: list<ToolCall>, run_id: ?string, payload: array<array-key, mixed>, trusted: bool}  $step
     * @return array<string, true>
     */
    private static function unsuppliedIds(array $step): array
    {
        $calls = array_values($step['assistant']->toolCalls);
        $named = app(UnsuppliedAtPark::class)->named($step['payload'], $calls, $step['position']);
        $ids = [];
        foreach ($calls as $at => $call) {
            if ($named[$at] ?? true) {
                $ids[$call->id] = true;
            }
        }

        return $ids;
    }

    /**
     * The paused step as the conversation reads it: its message, and the
     * results its calls have, in order. Empty when nothing is paused.
     *
     * @internal
     *
     * @return list<Message>
     */
    public function pausedStepMessages(): array
    {
        return $this->readOnce(function (): array {
            $step = $this->waitingStep() === null ? null : $this->resolvableStep();
            if ($step === null) {
                return [];
            }

            return $step['results'] === [] ? [$step['assistant']] : [$step['assistant'], new ToolResultMessage($step['results'])];
        });
    }

    /**
     * The open calls of the paused step that may have run: nobody was asked
     * about them, their approval has to be given again, or the application
     * stored the step itself and may have run them.
     *
     * @internal
     *
     * @return list<string> their call ids
     */
    public function openCallsThatMayHaveRun(): array
    {
        return $this->readOnce(function (): array {
            $step = $this->waitingStep();
            if ($step === null) {
                return [];
            }
            $byHost = array_fill_keys($this->hostApprovalIdsThatMayHaveRun(), true);
            $asked = [];
            foreach ($step['assistant']->toolApprovalRequests as $request) {
                $asked[$request->toolCallId] = ($asked[$request->toolCallId] ?? false) || isset($byHost[$request->approvalId]);
            }
            $again = array_fill_keys(array_values($this->approvalsToGiveAgain()), true);
            $ids = [];
            foreach ($step['open'] as $call) {
                if (($asked[$call->id] ?? true) || isset($again[$call->id])) {
                    $ids[] = $call->id;
                }
            }

            return $ids;
        });
    }

    /**
     * Gives each open call of the paused step whose tool was not supplied
     * when the step was stored its one outcome: the reason of its denial, or
     * that it was not offered. A person may have been asked about it, but no
     * tool stood behind the question, and one registered since is another
     * tool. A call whose approval has to be given again is left alone.
     *
     * @internal
     *
     * @return bool whether a call got its outcome
     */
    public function endCallsNotSupplied(string $runId, bool $locked = false): bool
    {
        $step = $this->waitingStep();
        $unsupplied = $step === null ? [] : self::unsuppliedIds($step);
        if ($step === null || $unsupplied === []) {
            return false;
        }
        $asked = array_fill_keys(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $step['assistant']->toolApprovalRequests), true);
        $again = array_fill_keys(array_values($this->approvalsToGiveAgain()), true);
        $denials = null;
        $results = [];
        foreach ($step['open'] as $call) {
            if (! isset($unsupplied[$call->id], $asked[$call->id]) || isset($again[$call->id])) {
                continue;
            }
            $denials ??= $this->denialReasons($step['assistant']);
            $results[] = new ToolResult($call->id, $call->name, $call->argumentsForResult(), $denials[$call->id] ?? self::NOT_OFFERED_RESULT, $call->resultId);
        }
        if ($results === []) {
            return false;
        }
        if (! $locked) {
            return $this->deciding(fn (): bool => $this->endCallsNotSupplied($runId, true));
        }
        $this->writeRows([new ToolResultMessage($results)], $runId, null, false, $step['position'], false, true);

        return true;
    }

    /**
     * The stored row that first asked for `$approvalId`, with its position in
     * the conversation, or null.
     */
    private function askingRow(string $approvalId): ThreadMessage|\stdClass|null
    {
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT]) as $stored) {
            $payload = is_array($stored->payload) ? $stored->payload : [];
            if (in_array($approvalId, array_column(StoredAnswer::questions($payload['tool_approval_requests'] ?? null), 'approval_id'), true)) {
                return $stored;
            }
        }

        return null;
    }

    /**
     * The run named by the row that asks for an approval, also where the
     * application recorded that row. Null when no row of this thread asks, or
     * when the row was recorded without a run id.
     *
     * @internal
     */
    public function approvalRunId(string $approvalId): ?string
    {
        $runId = $this->askingRow($approvalId)->run_id ?? null;

        return is_string($runId) && $runId !== '' ? $runId : null;
    }

    /**
     * Whether a step the application recorded asks for this approval: a
     * question about a call of its own row, which a request sends. One in a
     * row that is left out, or that names no call of its row, does not count.
     *
     * @internal Read for an approval's status.
     */
    public function askedByApplication(string $approvalId): bool
    {
        return $this->readOnce(function () use ($approvalId): bool {
            $stored = $this->askingRow($approvalId);
            $step = $stored === null || isset($this->unreplayableRows()['omit'][(int) $stored->position]) ? null : self::storedMessage($stored);
            if ($approvalId === '' || ! $step instanceof AssistantMessage || ! self::recordedByHost($step)) {
                return false;
            }
            $calls = array_map(static fn (ToolCall $call): string => $call->id, $step->toolCalls);

            return array_filter($step->toolApprovalRequests, static fn (ToolApprovalRequest $request): bool => $request->approvalId === $approvalId
                && in_array($request->toolCallId, $calls, true)) !== [];
        });
    }

    /**
     * The runs that began to act on the answers to the paused step while the
     * call of this approval stayed open: those that stored the start of a
     * call behind the step, or a message of their own. None once the call has
     * an outcome. A row that only holds an answer names the run that was
     * current then, not one that acted on it.
     *
     * @internal
     *
     * @return list<string>
     */
    public function runsCarryingOut(string $approvalId): array
    {
        return $this->readOnce(function () use ($approvalId): array {
            $step = $this->waitingStep();
            if ($step === null || ! in_array($approvalId, $this->openApprovals($step), true)) {
                return [];
            }
            $runs = [];
            foreach ($this->rows() as $stored) {
                if ((int) $stored->position > $step['position'] && self::isTrusted($stored) && is_string($stored->run_id ?? null) && $stored->run_id !== ''
                    && ($stored->type === MessageMapper::TYPE_USER || self::startedMark($stored) !== null)) {
                    $runs[$stored->run_id] = true;
                }
            }

            return array_map(strval(...), array_keys($runs));
        });
    }

    /**
     * Whether the call of this approval was ended because a person cancelled
     * the run, or because its plan was cancelled or replaced, and never started.
     *
     * @internal
     */
    public function endedByCancel(string $approvalId): bool
    {
        return $this->readOnce(function () use ($approvalId): bool {
            foreach ($this->stepsNewestFirst() as $step) {
                foreach ($step['assistant']->toolApprovalRequests as $request) {
                    if ($request->approvalId === $approvalId) {
                        return ! isset($step['started'][$request->toolCallId]) && in_array($this->outcomeOf($approvalId),
                            [self::CANCELLED_RESULT, self::PLAN_CANCELLED_RESULT, self::PLAN_ENDED_RESULT], true);
                    }
                }
            }

            return false;
        });
    }

    /**
     * The call an approval was asked for, or null when its question names
     * none of its step, or several.
     *
     * @internal
     *
     * @return array{name: string, arguments: mixed}|null
     */
    public function approvalCall(string $approvalId): ?array
    {
        $payload = $this->askingRow($approvalId)->payload ?? null;
        $payload = is_array($payload) ? $payload : [];
        $before = [];
        foreach (StoredAnswer::questions($payload['tool_approval_requests'] ?? null) as $question) {
            if ($question['approval_id'] !== $approvalId) {
                $before[] = $question['tool_call_id'];

                continue;
            }
            $calls = is_array($payload['tool_calls'] ?? null) ? $payload['tool_calls'] : [];
            $named = array_values(array_filter($calls, static fn (mixed $call): bool => is_array($call) && ($call['id'] ?? null) === $question['tool_call_id'] && is_string($call['name'] ?? null)));

            // Calls that share an id are asked about in their order: the
            // first question is about the first of them.
            $call = count($named) === 1 ? $named[0] : ($named[count(array_keys($before, $question['tool_call_id'], true))] ?? null);

            return $call === null ? null : ['name' => $call['name'], 'arguments' => $call['arguments'] ?? []];
        }

        return null;
    }

    /**
     * The calls of the pending approvals, in the order they were asked for.
     *
     * @internal
     *
     * @return list<array{name: string, arguments: mixed}>
     */
    public function unansweredApprovals(): array
    {
        return array_values(array_filter(array_map($this->approvalCall(...), $this->pendingApprovalIds())));
    }

    /**
     * Every pending approval with the tool it was asked for and the digest
     * of its stored arguments. A plan binds to these and to no other.
     *
     * @internal
     *
     * @return list<array{id: string, name: string, digest: string}>
     */
    public function pendingApprovalCalls(): array
    {
        $calls = [];
        foreach ($this->pendingApprovalIds() as $id) {
            $call = $this->approvalCall($id);
            if ($call !== null) {
                $calls[] = ['id' => $id, 'name' => $call['name'], 'digest' => self::argumentsDigest($call['arguments'])];
            }
        }

        return $calls;
    }

    private static function argumentsDigest(mixed $arguments): string
    {
        return CanonicalJson::digest(is_string($arguments) ? (json_decode($arguments, true) ?? []) : $arguments);
    }

    /**
     * How many calls of the paused step a person approved, for this tool and
     * these arguments, that have no result yet. A step that repeats an id
     * gives none.
     *
     * @internal
     *
     * @param  string|null  $runId  the run asking: a call it has started still waits for its result
     */
    public function approvedCallsAwaitingResult(string $name, string $argumentsDigest, ?string $runId = null): int
    {
        return count($this->approvedCallIdsAwaitingResult($name, $argumentsDigest, $runId));
    }

    /**
     * Whether a person approved this very call of the paused step, and it has
     * no result yet: the evidence a gated tool asks for before it runs. A
     * call of a step that repeats an id has none.
     *
     * @internal
     *
     * @param  string  $argumentsDigest  the arguments the tool is about to run with
     * @param  string  $runId  the run that started the call
     */
    public function approvedCallAwaitsResult(ToolCall $call, string $argumentsDigest, string $runId): bool
    {
        return in_array($call->id, $this->approvedCallIdsAwaitingResult($call->name, $argumentsDigest, $runId), true);
    }

    /** @return list<string> */
    private function approvedCallIdsAwaitingResult(string $name, string $argumentsDigest, ?string $runId): array
    {
        return $this->readOnce(function () use ($name, $argumentsDigest, $runId): array {
            $step = $this->waitingStep($runId);
            if ($step === null || $this->pausedStepRepeatsCallIds()) {
                return [];
            }
            $decided = $this->approvalDecisions();
            $replaced = array_fill_keys($this->replacedApprovalIds(), true);
            $ids = [];
            foreach ($step['open'] as $call) {
                foreach ($step['assistant']->toolApprovalRequests as $request) {
                    if ($request->toolCallId === $call->id && ($decided[$request->approvalId] ?? false) && ! isset($replaced[$request->approvalId])
                        && $call->name === $name && self::argumentsDigest($call->argumentsForResult()) === $argumentsDigest) {
                        $ids[] = $call->id;

                        break;
                    }
                }
            }

            return $ids;
        });
    }

    /**
     * Whether a runner start ended the call this approval was asked for: by
     * the mark on a row the runtime wrote, after the row that asked and before
     * the next step. Never by a result's text.
     *
     * @internal
     */
    public function endedByStart(string $approvalId): bool
    {
        $asked = $this->askingRow($approvalId);
        if ($asked === null) {
            return false;
        }
        foreach ($this->rows() as $stored) {
            if ((int) $stored->position <= (int) $asked->position) {
                continue;
            }
            if ($stored->type === MessageMapper::TYPE_ASSISTANT) {
                return false;
            }
            $mark = self::isTrusted($stored) && is_array($stored->payload) ? ($stored->payload[self::ENDED_BY_START]['approval_ids'] ?? null) : null;
            if (is_array($mark) && in_array($approvalId, $mark, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the step this approval was asked on was superseded with its
     * call open. The mark names every approval of the step, so the call's own
     * outcome says which of them was open.
     *
     * @internal
     */
    public function supersededByLaterStep(string $approvalId): bool
    {
        return in_array($approvalId, $this->replacedApprovalIds(), true) && $this->outcomeOf($approvalId) === self::REPLACED_REASON;
    }

    /**
     * Whether the call can never get an outcome of its own: its step was
     * superseded, and nothing answers the call.
     *
     * @internal
     */
    public function replacedWithoutOutcome(string $approvalId): bool
    {
        return in_array($approvalId, $this->replacedApprovalIds(), true) && $this->outcomeOf($approvalId) === null;
    }

    /** What the call this approval was asked for reads, or null when nothing answers it. */
    private function outcomeOf(string $approvalId): mixed
    {
        return $this->readOnce(function () use ($approvalId): mixed {
            foreach ($this->stepsNewestFirst() as $step) {
                foreach ($step['assistant']->toolApprovalRequests as $request) {
                    if ($request->approvalId !== $approvalId) {
                        continue;
                    }
                    $outcome = null;
                    foreach ($step['results'] as $result) {
                        $outcome = $result->toolCallId === $request->toolCallId ? $result->result : $outcome;
                    }

                    return $outcome;
                }
            }

            return null;
        });
    }
}
