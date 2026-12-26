<?php

declare(strict_types=1);

namespace Prism\Harness\Sessions;

use Closure;
use Generator;
use Illuminate\Database\Eloquent\Model;
use Prism\Harness\AgentResponse;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\AgentTaskSource;
use Prism\Harness\Contracts\FencedSessionStore;
use Prism\Harness\Contracts\HeldSessionLocks;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Events\DenialAfterCallStarted;
use Prism\Harness\Events\RunStepped;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Flow\FlowToolset;
use Prism\Harness\Models\Thread;
use Prism\Harness\Participants\ParticipantRef;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\StructuredAgentResponse;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Support\EmptyCallId;
use Prism\Harness\Support\StoredAnswer;
use Prism\Harness\Tasks\StoreTaskSource;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

/**
 * One participant's live runtime, reconstructed per request.
 *
 * Resolved, never held. A Laravel request boots, serves and dies, so nothing
 * survives in memory between turns — a fresh worker resolving the same address
 * has to see the same active mode, the same model and the same conversation as
 * the request that set them. Everything here reads through a store for that
 * reason, rather than being a property that happens to be populated.
 *
 * State is split deliberately:
 *
 *  - the mode has a lasting copy: it stays until it is switched or forgotten.
 *  - the model is **ephemeral**. Lose it and the next request falls
 *    back to a default, which is a shrug.
 *  - the thread is **durable**, and lives in the database as Eloquent rows.
 */
class Session
{
    /**
     * The reason a decision for a step whose call ids repeat is recorded as.
     */
    public const REPEATED_CALL_ID_REASON = 'Tool call was not run because another call in this step has the same id';

    /** The result a call gets when its step reuses the call id of an earlier step's call. */
    public const REUSED_CALL_ID_REASON = 'Tool call was not run because its step reuses an id of an earlier step\'s call';

    /**
     * The reason a decision for a step with a call of an empty id is
     * recorded as.
     */
    public const EMPTY_CALL_ID_REASON = 'Tool call was not run because a call in this step has an empty id';

    /** @var array<string, mixed>|null */
    protected ?array $cachedState = null;

    /** @var (Closure(array<string, mixed>): bool)|null */
    private ?Closure $writeFence = null;

    private bool $resolutionOnly = false;

    private ?string $resolvedMode = null;

    protected readonly SessionAddress $address;

    protected readonly SessionStore $ephemeral;

    protected readonly SessionStore $durable;

    public function __construct(
        protected readonly Model|ParticipantRef $participant,
        protected readonly string $scope,
        SessionStore $ephemeral,
        SessionStore $durable,
        protected readonly ?int $ttlSeconds = null,
        protected readonly ?AgentRuntime $runtime = null,
        protected readonly int $taskLeaseSeconds = AgentTaskSource::DEFAULT_LEASE_SECONDS,
        protected readonly ?string $agent = null,
        protected readonly ?object $actor = null,
    ) {
        if ($participant instanceof ParticipantRef && $actor === null) {
            throw new \LogicException('Typed participants require an explicit authorization actor.');
        }
        $this->address = SessionAddress::forParticipant($participant, $scope, $agent);
        $indexed = $agent !== null || $participant instanceof ParticipantRef;
        $index = $indexed ? DatabaseAddressIndex::configured((new Thread)->getConnection()) : null;
        $this->ephemeral = $index !== null && ! $ephemeral instanceof IndexedSessionStore
            ? new IndexedSessionStore($ephemeral, $index, $this->address, 'ephemeral') : $ephemeral;
        $this->durable = $index !== null && ! $durable instanceof IndexedSessionStore
            ? new IndexedSessionStore($durable, $index, $this->address, 'durable') : $durable;
    }

    public function agent(): ?string
    {
        return $this->agent;
    }

    public function actor(): object
    {
        return $this->actor ?? $this->participant;
    }

    public function address(): SessionAddress
    {
        return $this->address;
    }

    public function scope(): string
    {
        return $this->scope;
    }

    public function participant(): Model|ParticipantRef
    {
        return $this->participant;
    }

    /**
     * The address this session is resolved by.
     *
     * Participant AND scope, because one participant holds several unrelated
     * conversations at once and they must not collide. The morph class is
     * hashed rather than interpolated: a class name contains backslashes, which
     * make for awkward Redis keys and leak the application's namespace layout
     * into a key that may be visible in tooling.
     */
    public function key(): string
    {
        return $this->address->sessionKey();
    }

    /**
     * The mode this session was switched to, or null when it never was: the
     * next run then uses the default. See modeIn() for which copy counts.
     */
    public function mode(): ?string
    {
        return $this->resolvedMode ?? self::modeIn($this->state(), $this->durable, $this->key());
    }

    /**
     * The mode of the session at `$key`, whose short-lived state is `$state`.
     * The only place that decides which of its two copies counts.
     *
     * usingMode() writes the lasting copy first and then the mode twice into
     * the state, as `mode` and as `mode_kept`. A worker of an earlier version
     * writes only `mode`: where the two differ, that is the newest switch.
     * Otherwise the lasting copy counts, which a worker with a state of its
     * own may have switched since.
     *
     * @internal
     *
     * @param  array<string, mixed>  $state
     */
    public static function modeIn(array $state, SessionStore $durable, string $key): ?string
    {
        $mode = is_string($state['mode'] ?? null) ? $state['mode'] : null;
        if ($mode !== null && ($state['mode_kept'] ?? null) !== $mode) {
            return $mode;
        }

        $kept = self::keptMode($durable, $key);

        // Forgotten, whatever the state still holds. An entry that is gone was
        // lost: the state still has its mode.
        return $kept === false ? null : $kept ?? $mode;
    }

    /**
     * Switch the mode. It lasts until it is switched again or forget() is
     * called. The lasting copy is written first, and counts from then on. When
     * only one of the two can be written, the error reaches the caller.
     */
    public function usingMode(string $mode): self
    {
        return $this->changing(function () use ($mode): self {
            $this->durable->put($this->key().':mode', ['mode' => $mode]);

            return $this->put(['mode' => $mode, 'mode_kept' => $mode]);
        });
    }

    /**
     * The lasting copy of the mode of the session at `$key`: null when there
     * is none, false when forget() left its mark there. One that cannot be
     * read is an error, never the default mode: that one could allow more.
     */
    private static function keptMode(SessionStore $durable, string $key): string|false|null
    {
        $kept = $durable->get($key.':mode');
        $mode = $kept['mode'] ?? null;
        $forgotten = $kept !== null && array_key_exists('mode', $kept) && $mode === null && ($kept['forgotten'] ?? null) === true;
        if ($kept !== null && ! is_string($mode) && ! $forgotten) {
            throw new \RuntimeException('The stored mode of the session cannot be read.');
        }

        return $forgotten ? false : (is_string($mode) ? $mode : null);
    }

    public function model(): ?string
    {
        $model = $this->state()['model'] ?? null;

        return is_string($model) ? $model : null;
    }

    public function usingModel(string $model): self
    {
        return $this->write('model', $model);
    }

    public function provider(): ?string
    {
        $provider = $this->state()['provider'] ?? null;

        return is_string($provider) ? $provider : null;
    }

    public function usingProvider(string $provider): self
    {
        return $this->write('provider', $provider);
    }

    /**
     * The step ceiling this session asks for, if it asked for one.
     *
     * A mode declares a default ceiling for every run in it. That is right for
     * a mode used the same way every time and wrong for one driven by a caller
     * that knows more — a Lab benchmark carries a FROZEN, human-approved budget
     * and then hands the agent a task sized to it. When the mode's constant and
     * that budget disagree, the agent is told one number and cut off at
     * another: it plans for what it was promised, spends the promise, and its
     * work is discarded at the smaller limit. Measured: an agent told
     * `max_turns: 20` was truncated at the mode's 10, mid-build, and the run
     * recorded it as a completion.
     *
     * The override is BOUNDED, because the alternative is not a budget. See
     * `RunBudget::nestedWithin()` for the same argument about children: a limit
     * the thing being limited can raise without bound is a limit in name only.
     * A caller may ask for more than the mode's default and never for more than
     * the operator's ceiling.
     */
    public function maxSteps(): ?int
    {
        $steps = $this->state()['max_steps'] ?? null;

        return is_int($steps) && $steps > 0 ? $steps : null;
    }

    public function usingMaxSteps(int $steps): self
    {
        return $this->write('max_steps', max(1, $steps));
    }

    /** @return array<string, mixed>|null */
    public function capability(string $name): ?array
    {
        $state = $this->durable->get($this->durableKey()) ?? [];
        $capability = $state['capabilities'][$name] ?? null;

        return is_array($capability) ? $capability : null;
    }

    /** @param array<string, mixed> $state */
    public function usingCapability(string $name, array $state): self
    {
        $this->assertWritableResolution();

        return $this->durable->withLock($this->durableKey(), function () use ($name, $state): self {
            $durable = $this->durable->get($this->durableKey()) ?? [];
            $capabilities = is_array($durable['capabilities'] ?? null) ? $durable['capabilities'] : [];
            $capabilities[$name] = $state;
            $durable['capabilities'] = $capabilities;
            $this->durable->put($this->durableKey(), $durable);

            return $this;
        });
    }

    public function forgetCapability(string $name): self
    {
        $this->assertWritableResolution();

        return $this->durable->withLock($this->durableKey(), function () use ($name): self {
            $durable = $this->durable->get($this->durableKey()) ?? [];
            $capabilities = is_array($durable['capabilities'] ?? null) ? $durable['capabilities'] : [];
            unset($capabilities[$name]);
            $durable['capabilities'] = $capabilities;
            $this->durable->put($this->durableKey(), $durable);

            return $this;
        });
    }

    /**
     * The stored conversation this session is bound to.
     *
     * Durable by construction — an Eloquent thread, not session state — so it
     * is the one thing here that a flushed Redis cannot take away.
     */
    public function thread(): Thread
    {
        $this->assertWritableResolution();

        return Thread::forAddress($this->address);
    }

    /**
     * Start a fresh conversation at this same address.
     *
     * The "new chat" every chat product needs, and the harness had no way to
     * offer it: a thread is resolved by participant and scope, so a scope held
     * exactly one conversation for ever. Applications worked around it by
     * minting a scope per conversation, which defeats the addressing that lets
     * a restarted worker find the same session again.
     *
     * WHAT THIS IS NOT is a delete. The previous thread is retired, not
     * removed: every message it held stays readable and addressable by id.
     * "Clear my context" and "erase my history" are two different requests that
     * one button is very often asked to mean at once, and conflating them is
     * unrecoverable in the direction that matters.
     *
     * The session's own durable state — mode, model, provider, capabilities —
     * is deliberately untouched. Clearing the conversation should not silently
     * put the agent back into a different mode than the one the operator chose.
     */
    public function newConversation(): Thread
    {
        $this->assertWritableResolution();
        $this->thread()->retire();

        return $this->thread();
    }

    /**
     * The durable task list for this session.
     *
     * Addressed at `<session key>:tasks`, beside the session's own durable
     * state and mirroring how {@see self::thread()} is addressed — so a
     * restarted worker that resolves the same session finds the same list, and
     * any task its predecessor was holding is either still leased or has
     * expired back to `todo`.
     *
     * ON THE DURABLE STORE, ALWAYS. The list is the record of what is left to
     * do: a half-finished list that vanishes on a deploy is indistinguishable
     * from a finished one, and the run that resolves this session afterwards
     * reports success having dropped the rest of its work.
     */
    public function tasks(): StoreTaskSource
    {
        $this->assertWritableResolution();

        return new StoreTaskSource(
            store: $this->durable instanceof IndexedSessionStore ? $this->durable->forTasks() : $this->durable,
            list: $this->key(),
            leaseSeconds: $this->taskLeaseSeconds,
        );
    }

    /**
     * Take a turn.
     *
     * `$additionalContent` is media sent with the prompt: an Image, Document,
     * Audio or Video built from its bytes or a provider file id. Media built
     * from a URL or a path is refused, and so is media with an empty prompt.
     *
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $additionalContent
     */
    public function send(string $prompt, ?array $toolNames = null, array $additionalContent = [], ?RunContext $context = null): AgentResponse
    {
        $this->assertWritableResolution();
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        return $this->runtime->send($this, $prompt, $toolNames, $context, $additionalContent);
    }

    /**
     * This session's tools, for fancy-flow's `llm_call`, `tool_use` and `agent`
     * nodes. Build the workflow adapters from what this returns:
     *
     *     $tools = $session->flowTools();
     *     $llm = $tools->llmClient();
     *     $invoker = $tools->toolInvoker();
     *
     * A tool that needs approval fails its node, because a workflow node cannot
     * ask a person. Use a session turn for those.
     *
     * Each tool call and each model call holds the session lock while it runs,
     * as a turn does. When another turn holds it, nothing is read, sent, run or
     * written, and the node fails.
     *
     * @param  list<string>|null  $toolNames  narrows the mode, and cannot widen it
     */
    public function flowTools(?array $toolNames = null): FlowToolset
    {
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        return FlowToolset::of($this, $toolNames);
    }

    /** @internal The workflow toolset's route to the runtime. */
    public function flowRuntime(): AgentRuntime
    {
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        return $this->runtime;
    }

    /** @internal Makes the next read come from the store, for a long-held session. */
    public function forgetCachedState(): void
    {
        $this->cachedState = null;
    }

    /**
     * This session as it is stored now, the mode included, for a check made
     * while a run goes on. Where no mode is stored it has the run's own.
     *
     * @internal
     */
    public function asStoredNow(): self
    {
        $now = clone $this;
        $now->cachedState = null;
        $now->resolvedMode = null;
        $now->resolvedMode = $now->mode() ?? $this->resolvedMode;

        return $now;
    }

    /**
     * Take a turn whose answer is a document.
     *
     * The same run as `send()` — the mode's system prompt, tools and budget all
     * apply — with a schema the answer has to satisfy. What comes back is the
     * parsed document, and the thread keeps the text the model wrote, so a
     * later turn replaying this conversation reads what was actually said.
     *
     * A document that cannot be read, or that misses the schema, raises
     * `StructuredSchemaViolation` carrying the model's text. It is never
     * returned as an empty result: an empty document reads to the code that
     * receives it exactly like a considered answer of "nothing".
     *
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $additionalContent  media sent with the prompt, as for send()
     *
     * @throws StructuredSchemaViolation
     */
    public function sendStructured(string $prompt, Schema $schema, ?array $toolNames = null, array $additionalContent = [], ?RunContext $context = null): StructuredAgentResponse
    {
        $this->assertWritableResolution();
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        return $this->runtime->sendStructured($this, $prompt, $schema, $toolNames, $context, $additionalContent);
    }

    /**
     * The same turn, delivered as it happens.
     *
     * Yields Prism's stream events unchanged, so an application already
     * rendering thinking, tool calls and results keeps the payloads it renders
     * today; the turn is recorded durably when the stream ends.
     *
     * THE RECORDED TRANSCRIPT IS THE SAME AS `send()`'s, because the same code
     * writes both: Prism's StreamCollector assembles the messages while the
     * events pass through. There is no choice to make between incremental
     * delivery and a faithful record, and there should never have been one —
     * a transcript that differs only when streamed is a difference nothing
     * reports, surfacing much later as a model that remembers the conversation
     * differently than it happened.
     *
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $additionalContent  media sent with the prompt, as for send()
     * @return Generator<int, StreamEvent>
     */
    public function stream(string $prompt, ?array $toolNames = null, array $additionalContent = [], ?RunContext $context = null): Generator
    {
        $this->assertWritableResolution();
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        yield from $this->runtime->stream($this, $prompt, $toolNames, $additionalContent, $context);
    }

    /**
     * The same turn as {@see self::stream()}, delivered as tagged run steps.
     *
     * Every step names the run it belongs to (`runId`, `parentRunId`,
     * `rootRunId`, and `turnId` when the RunContext carries one) and its place
     * in that run (`seq`, from 1, with no gaps). Tool results carry how long the
     * tool took where it ran, and whether it was REFUSED — denied, not allowed,
     * gated — rather than failed. See {@see RunStep} for the shape.
     *
     * `stream()` is unchanged and yields core's events exactly as before; both
     * dispatch a {@see RunStepped} event for every step.
     *
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $additionalContent  media sent with the prompt, as for send()
     * @return Generator<int, RunStep>
     */
    public function streamSteps(string $prompt, ?array $toolNames = null, array $additionalContent = [], ?RunContext $context = null): Generator
    {
        $this->assertWritableResolution();
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        yield from $this->runtime->streamSteps($this, $prompt, $toolNames, $additionalContent, $context);
    }

    /**
     * Answer a pending tool approval and continue the run.
     *
     * The decision is RECORDED IN THE THREAD, not held anywhere else. That is
     * what makes it survive: the approval a person granted this morning is a
     * durable row, so the worker that resumes tonight — a different process,
     * possibly after a deploy — reads the same answer. Mastra can treat an
     * approval as an in-memory promise because Node holds one process; here it
     * has to be storage.
     *
     * Prism DENIES BY DEFAULT when it finds no response for a pending request,
     * so a lost or unanswered approval fails closed rather than executing.
     *
     * WHO MAY APPROVE IS THE APPLICATION'S DECISION, not this package's. The
     * session is already scoped to a participant, so nobody can answer another
     * participant's pending approval through it — but "this user may approve
     * THIS action" is a question only the host can answer, and passing a raw
     * request value straight in would let anyone who can reach the route
     * approve anything their own session is waiting on. Authorize before
     * calling.
     *
     * @param  ToolApprovalRequest|string  $approval  the request, or its approval id
     * @param  mixed  $approved  true, 1 or "1" approves; any other value denies
     */
    public function approve(ToolApprovalRequest|string $approval, mixed $approved = true, ?string $reason = null, ?RunContext $context = null): AgentResponse
    {
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        $id = $approval instanceof ToolApprovalRequest ? $approval->approvalId : $approval;

        return $this->decide([new ToolApprovalResponse($id, StoredAnswer::isYes($approved), $reason)], $context);
    }

    /**
     * Answer SEVERAL pending approvals, then continue the run once.
     *
     * A run can stop on more than one call that needs a person. Answering them
     * one at a time with approve() resumes after the first answer, and Prism
     * denies by default every call it has no answer for yet: the second call is
     * refused before anyone was asked about it. Answer them together here.
     *
     * The same authorization rule as approve(): decide who may answer before
     * calling.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     */
    public function decide(array $decisions, ?RunContext $context = null): AgentResponse
    {
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        if ($decisions === []) {
            throw new \InvalidArgumentException('decide() needs at least one decision.');
        }

        $this->recordDecisions($decisions);

        // Resumed with an EMPTY prompt: the conversation already contains the
        // request, the decisions, and everything before them. A new prompt here
        // would be a second instruction competing with the one the tool call
        // came from.
        return $this->runtime->send($this, '', context: $context);
    }

    /**
     * Answer pending approvals and continue the run AS IT HAPPENS.
     *
     * The same decisions as {@see self::decide()}, written to the thread by the
     * same code, WHEN THE STREAM STARTS: on its first iteration, once the
     * session lock is held and before any tool runs or any provider is called.
     * Recording at call time instead would write into a session another
     * request may be running, and would leave a lock held by a stream nobody
     * iterates. A stream that is never iterated records nothing; one dropped
     * after it started has recorded every decision. A later run starts only the
     * approved calls that have no stored result and no stored start.
     *
     * While another request holds the session, the denials are recorded and
     * SessionLocked is thrown: its run reads them right before it starts a
     * call. No approval is recorded, and `$denied` of the exception names the
     * denials that are. approve(), deny() and decide() record at the call.
     *
     * Yields one `decision_recorded` step per decision first, then the rest of
     * the run as {@see self::streamSteps()} does. `seq` continues the parked
     * run's sequence. The `actor` on a decision step is the RunContext's — the
     * application's own statement of who decided — never anything from the
     * model or the request.
     *
     * The same authorization rule as approve(): decide who may answer before
     * calling.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @return Generator<int, RunStep>
     */
    public function streamDecision(array $decisions, ?RunContext $context = null): Generator
    {
        $this->assertWritableResolution();
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        if ($decisions === []) {
            throw new \InvalidArgumentException('streamDecision() needs at least one decision.');
        }

        /** @var list<ToolApprovalResponse> $before the denials recorded while another request held the session */
        $before = [];

        return $this->runtime->streamDecisionSteps($this, $decisions, function () use ($decisions, &$before): array {
            // Inside the held lock: the run state read here is the one the
            // lock protects, and the decisions are durable before anything runs.
            $parked = $this->run();
            $parkedId = is_array($parked) && ($parked['status'] ?? null) !== 'running' && is_string($parked['id'] ?? null)
                ? $parked['id'] : null;
            $lastSeq = $parkedId !== null && is_int($parked['last_seq'] ?? null) ? $parked['last_seq'] : 0;

            return [$parkedId, $lastSeq, [...$before, ...$this->recordDecisions($decisions)]];
        }, $context, function () use ($decisions, &$before): array {
            $denials = array_values(array_filter($decisions, static fn (ToolApprovalResponse $decision): bool => ! $decision->approved));
            try {
                $before = $denials === [] ? [] : $this->recordDecisions($denials);
            } catch (ApprovalNotPending $refused) {
                // Refused again, with its reasons, once the session is free.
                return $refused->denied;
            }

            return array_values(array_unique(array_map(static fn (ToolApprovalResponse $decision): string => $decision->approvalId, $denials)));
        });
    }

    /**
     * Where decisions are made durable, for every path that takes them. They
     * are judged and written under the lock a call's started row takes.
     *
     * Every denial given in time is recorded. When a decision of the batch is
     * refused, no approval of it is, and ApprovalNotPending names each
     * decision that was not recorded.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @return list<ToolApprovalResponse> the decisions as recorded
     */
    protected function recordDecisions(array $decisions): array
    {
        $runId = $this->run()['id'] ?? null;
        [$recorded, $refused, $taken, $late] = $this->thread()->deciding(function () use ($decisions, $runId): array {
            $states = $this->thread()->approvalStates();
            $decisions = self::denialsByQuestion($decisions, $states);
            $refused = $this->refusedDecisions($decisions, $states);
            $taken = $refused === [] ? $decisions : array_values(array_filter(
                $decisions,
                static fn (ToolApprovalResponse $decision): bool => ! $decision->approved && ! isset($refused[$decision->approvalId]),
            ));
            $recorded = $this->deniedWhenCallIdsRepeat($this->standingDecisions($taken));
            if ($recorded !== []) {
                $this->thread()->recordDecisions(new ToolResultMessage(toolApprovalResponses: $recorded), $runId);
            }

            return [$recorded, $refused, $taken, array_filter($recorded, static fn (ToolApprovalResponse $decision): bool => ! $decision->approved
                && in_array('partly_started', array_column($states[$decision->approvalId] ?? [], 'state'), true))];
        });
        foreach ($late as $decision) {
            event(new DenialAfterCallStarted($this->key(), $decision->approvalId));
        }
        if ($refused !== []) {
            // Thrown after the denials are written, so it never undoes them.
            throw ApprovalNotPending::refused($refused, array_values(array_unique(array_map(static fn (ToolApprovalResponse $decision): string => $decision->approvalId, $taken))));
        }

        return $recorded;
    }

    /**
     * A denial whose id is empty, or holds only invisible characters, names
     * no question: it counts for every question of the newest step whose call
     * can still be stopped, and is recorded for each of them. A denial that
     * names one of them comes first, so its own reason is kept. Where no such
     * question is left it stays as it is, and is refused.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @param  array<string, non-empty-list<array{state: string, passed: bool, last: bool, several: bool, named: bool}>>  $states
     * @return list<ToolApprovalResponse>
     */
    private static function denialsByQuestion(array $decisions, array $states): array
    {
        $waiting = self::waiting($states);
        $named = $each = [];
        foreach ($decisions as $decision) {
            if ($waiting === [] || $decision->approved || ! EmptyCallId::is($decision->approvalId)) {
                $named[] = $decision;

                continue;
            }
            foreach ($waiting as $id) {
                $each[] = new ToolApprovalResponse((string) $id, false, $decision->reason);
            }
        }

        return [...$named, ...$each];
    }

    /**
     * The questions of the newest step whose call can still be stopped.
     *
     * @param  array<string, non-empty-list<array{state: string, passed: bool, last: bool, several: bool, named: bool}>>  $states
     * @return list<array-key>
     */
    private static function waiting(array $states): array
    {
        return array_keys(array_filter($states, static fn (array $asked): bool => $asked[count($asked) - 1]['last']
            && in_array($asked[count($asked) - 1]['state'], ['open', 'partly_started'], true)));
    }

    /**
     * The decisions that cannot be recorded, each with its reason (see
     * ApprovalNotPending::$notRecorded).
     *
     * A denial is refused only when every call its approval can mean has
     * started or has a result. An approval is refused when its call can no
     * longer run by it. A denial that is recorded already, and the same
     * approval sent again once its call started, are not refused: they
     * change nothing. Nor is a denial that names no question while a call
     * waits: it stops every call that does (see Thread::denied()).
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @param  array<string, non-empty-list<array{state: string, passed: bool, last: bool, several: bool, named: bool}>>  $states
     * @return array<string, string>
     */
    private function refusedDecisions(array $decisions, array $states): array
    {
        $standing = $this->thread()->recordedDecisions();
        $recovered = array_fill_keys($this->thread()->recoveredApprovalIds(), true);
        $closed = array_fill_keys($this->thread()->approvalsNoLongerPending(), true);
        // Of these an approval recorded before starts nothing: a new one is needed.
        $again = $this->thread()->approvalsToGiveAgain();
        $replaced = array_fill_keys($this->thread()->replacedApprovalIds(), true);
        $repeated = array_fill_keys($this->thread()->repeatedIdApprovalIds(), true);
        $denied = [];
        foreach ($decisions as $decision) {
            if (! $decision->approved) {
                $denied[$decision->approvalId] = true;
            }
        }
        $refused = [];
        foreach ($decisions as $decision) {
            $id = $decision->approvalId;
            if ($decision->approved && isset($denied[$id])) {
                // The denial stands, in any order.
                continue;
            }
            // An approval that names nothing approves nothing.
            $asked = $id === '' && $decision->approved ? [] : ($states[$id] ?? []);
            if ($asked === []) {
                if ($decision->approved || isset($recovered[$id]) || self::waiting($states) === []) {
                    $refused[$id] = isset($recovered[$id]) ? 'step_recovered' : 'not_waiting';
                }

                continue;
            }
            if (($standing[$id] ?? null) === false) {
                continue;
            }
            if (! $decision->approved) {
                if (array_intersect(array_column($asked, 'state'), ['open', 'partly_started']) === []) {
                    $refused[$id] = in_array('started', array_column($asked, 'state'), true) ? 'call_started' : 'call_answered';
                }

                continue;
            }
            $now = $asked[count($asked) - 1];
            $reason = match (true) {
                in_array($now['state'], ['started', 'answered'], true) && ($standing[$id] ?? false) && ! isset($again[$id]) => null,
                in_array($now['state'], ['started', 'answered', 'ended'], true) => 'call_answered',
                ! $now['last'], isset($replaced[$id]) => 'step_replaced',
                $now['passed'], isset($closed[$id]) => 'conversation_went_on',
                // Its id does not say which call an approval would run.
                isset($repeated[$id]) => 'not_waiting',
                $now['several'] => 'several_questions',
                // The question names no call of its step.
                ! $now['named'] => 'not_waiting',
                default => null,
            };
            if ($reason !== null) {
                $refused[$id] = $reason;
            }
        }
        // One recorded before still stands: this batch does not change it.
        $kept = $refused === [] ? [] : array_diff_key($standing, $again);
        foreach ($refused === [] ? [] : $decisions as $decision) {
            if ($decision->approved && ! isset($denied[$decision->approvalId]) && ! isset($kept[$decision->approvalId])) {
                $refused[$decision->approvalId] ??= 'batch_refused';
            }
        }

        return $refused;
    }

    /**
     * The decisions that change what stands. A denial is final: once
     * one is recorded for an approval, nothing more is recorded for it. An
     * approval is recorded only for an approval with no decision yet, and
     * not when this batch also denies it. The same decision sent again
     * records nothing, unless its call waits for it (see
     * Thread::approvalsToGiveAgain()).
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @return list<ToolApprovalResponse>
     */
    protected function standingDecisions(array $decisions): array
    {
        // An approval from before calls' starts were recorded is given again.
        $recorded = array_diff_key($this->thread()->recordedDecisions(), $this->thread()->approvalsToGiveAgain());
        $denied = [];
        foreach ($decisions as $decision) {
            if (! $decision->approved) {
                $denied[$decision->approvalId] = true;
            }
        }
        $kept = [];
        foreach ($decisions as $decision) {
            $id = $decision->approvalId;
            if (($recorded[$id] ?? null) === false || isset($kept[$id])) {
                continue;
            }
            if ($decision->approved && (isset($recorded[$id]) || isset($denied[$id]))) {
                continue;
            }
            $kept[$id] = $decision;
        }

        return array_values($kept);
    }

    /**
     * Each denial as it is stored: for a step whose call ids repeat, or one a
     * later tool-call step replaced, with the reason its calls are stored with.
     *
     * A decision reaches a call through the call id its request names, and a
     * provider can give two calls in one step the same id. An approval of
     * such a step is refused (see refusedDecisions()), wherever that step
     * sits in the thread, and is never stored as a denial.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @return list<ToolApprovalResponse>
     */
    protected function deniedWhenCallIdsRepeat(array $decisions): array
    {
        $repeated = array_fill_keys($this->thread()->repeatedIdApprovalIds(), true);
        $empty = array_fill_keys($this->thread()->emptyIdApprovalIds(), true);
        $reused = array_fill_keys($this->thread()->reusedIdApprovalIds(), true);
        // Of those, the steps the application recorded: it may have run their
        // calls itself, so the denial never says they were not run.
        $recorded = array_fill_keys($this->thread()->reusedIdApprovalIds(recordedByHost: true), true);
        $replaced = array_fill_keys($this->thread()->replacedApprovalIds(), true);
        // Whatever was refused before: no approval of such a step is written.
        $decisions = array_values(array_filter($decisions, static fn (ToolApprovalResponse $decision): bool => ! $decision->approved
            || (! isset($repeated[$decision->approvalId]) && ! isset($replaced[$decision->approvalId]))));
        // One that may have run is never recorded as not run.
        $mayHaveRun = $decisions === [] ? [] : array_fill_keys($this->thread()->approvalsThatMayHaveRun(), true);
        // Nor one of a step the application recorded whose tool takes no
        // approval in the current mode: the application may have run it.
        $hostMayHaveRun = $decisions === [] ? [] : array_fill_keys($this->thread()->hostApprovalIdsThatMayHaveRun(), true);

        return array_map(
            static fn (ToolApprovalResponse $decision): ToolApprovalResponse => match (true) {
                $decision->approved => $decision,
                isset($mayHaveRun[$decision->approvalId]) => new ToolApprovalResponse($decision->approvalId, false, $decision->reason ?: Thread::INTERRUPTED_RESULT),
                isset($hostMayHaveRun[$decision->approvalId]) && (isset($replaced[$decision->approvalId]) || isset($empty[$decision->approvalId]) || isset($reused[$decision->approvalId]) || isset($repeated[$decision->approvalId])) => new ToolApprovalResponse($decision->approvalId, false, $decision->reason ?: Thread::INTERRUPTED_RESULT),
                isset($replaced[$decision->approvalId]) => new ToolApprovalResponse($decision->approvalId, false, Thread::REPLACED_REASON),
                isset($empty[$decision->approvalId]) => new ToolApprovalResponse($decision->approvalId, false, self::EMPTY_CALL_ID_REASON),
                isset($reused[$decision->approvalId]) => new ToolApprovalResponse($decision->approvalId, false, isset($recorded[$decision->approvalId]) ? Thread::INTERRUPTED_RESULT : self::REUSED_CALL_ID_REASON),
                isset($repeated[$decision->approvalId]) => new ToolApprovalResponse($decision->approvalId, false, self::REPEATED_CALL_ID_REASON),
                default => $decision,
            },
            $decisions,
        );
    }

    /**
     * Reject a pending approval. The tool does not run.
     */
    public function deny(ToolApprovalRequest|string $approval, ?string $reason = null, ?RunContext $context = null): AgentResponse
    {
        return $this->approve($approval, false, $reason, $context);
    }

    /** @return array<string, mixed>|null */
    public function run(): ?array
    {
        $run = $this->state()['run'] ?? null;

        return is_array($run) ? $run : null;
    }

    public function beginRun(string $id, string $mode, string $provider, string $model): self
    {
        return $this->changing(function () use ($id, $mode, $provider, $model): self {
            // The lasting copy is behind when an earlier version switched the
            // session, and is brought up to it. One that was lost is put back.
            // It is never overwritten otherwise.
            $state = $this->storedState();
            $switched = is_string($state['mode'] ?? null) ? $state['mode'] : null;
            if ($switched !== null && (($state['mode_kept'] ?? null) !== $switched || $this->durable->get($this->key().':mode') === null)) {
                $this->durable->put($this->key().':mode', ['mode' => $switched]);
            }

            return $this->put([...($switched === null ? [] : ['mode_kept' => $switched]), 'run' => [
                'id' => $id, 'status' => 'running', 'mode' => $mode,
                'provider' => $provider, 'model' => $model, 'started_at' => now()->toIso8601String(),
            ]]);
        });
    }

    /**
     * @param  list<string>  $toolCalls  the NAMES of the tools this run invoked, in order
     */
    public function completeRun(string $id, string $finishReason, array $toolCalls = []): self
    {
        // NAMES ONLY, and that boundary is deliberate. "Which tools did this
        // run reach for" is what an operator needs to audit a guardrail, and a
        // tool name is not PII. ARGUMENTS are, and prism-opentelemetry already
        // carries them behind an opt-in capture gate with a length cap —
        // recording them a second time here, ungated, would quietly undo that
        // decision for everyone who installed both.
        return $this->finishRun($id, 'completed', [
            'finish_reason' => $finishReason,
            'tool_calls' => $toolCalls,
        ]);
    }

    public function failRun(string $id, string $failure): self
    {
        return $this->finishRun($id, 'failed', ['failure' => $failure]);
    }

    /**
     * The last run step `seq` this run emitted, so a resumed stream continues it.
     *
     * @internal
     */
    public function rememberStepSeq(string $id, int $seq): self
    {
        return $this->changing(function () use ($id, $seq): self {
            $run = $this->storedState()['run'] ?? null;

            return is_array($run) && ($run['id'] ?? null) === $id ? $this->put(['run' => [...$run, 'last_seq' => $seq]]) : $this;
        });
    }

    /**
     * Take this session's fenced lock and HOLD it until the returned release is
     * called — the same lock and fencing as {@see self::fencedLock()}, for a
     * streamed run, which cannot live inside a callback because a closure
     * cannot yield to whoever is iterating the stream.
     *
     * While held, every state write goes through `putIfOwned()` with this
     * lock's token, exactly as inside fencedLock(): a lease that lapses
     * mid-stream turns the next write into SessionLockLost, never a silent
     * unfenced write. The release restores the previous fence, drops cached
     * state and releases the lock; calling it again does nothing.
     *
     * @internal Called by the streaming runtime.
     *
     * @return Closure(): void
     */
    public function holdFencedLock(int $ttlSeconds = 10, int $waitSeconds = 5): Closure
    {
        $this->assertWritableResolution();
        if (! $this->ephemeral instanceof HeldSessionLocks) {
            throw new \LogicException('Streaming agent runs require the ephemeral store to implement HeldSessionLocks.');
        }
        $store = $this->ephemeral;
        $key = $this->key();
        $token = $store->acquireFencedLock($key, $ttlSeconds, $waitSeconds);

        // Re-read inside the lock, as fencedLock() does.
        $this->cachedState = null;
        $previous = $this->writeFence;
        $this->writeFence = fn (array $state): bool => $store->putIfOwned($key, $token, $state, $this->ttlSeconds);
        $released = false;
        $held = self::$held[$key] ?? null;
        self::$held[$key] = ['answering' => null];

        return function () use ($store, $key, $token, $previous, &$released, $held): void {
            if ($released) {
                return;
            }
            $released = true;
            $this->writeFence = $previous;
            $this->cachedState = null;
            if ($held === null) {
                unset(self::$held[$key]);
            } else {
                self::$held[$key] = $held;
            }
            $store->releaseFencedLock($key, $token);
        };
    }

    /**
     * Runtime acquisition with atomic state persistence; ordinary lock() remains
     * available to consumers of the original synchronous store contract.
     *
     * @template TReturn
     *
     * @param  Closure(self): TReturn  $callback
     * @return TReturn
     */
    public function fencedLock(Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        $this->assertWritableResolution();
        if (! $this->ephemeral instanceof FencedSessionStore) {
            throw new \LogicException('Agent runs require the ephemeral store to implement FencedSessionStore.');
        }
        $store = $this->ephemeral;

        return $store->withFencedLock($this->key(), function (Closure $owned, string $token) use ($callback, $store): mixed {
            $this->cachedState = null;
            $previous = $this->writeFence;
            $this->writeFence = fn (array $state): bool => $store->putIfOwned($this->key(), $token, $state, $this->ttlSeconds);
            $held = self::$held[$this->key()] ?? null;
            self::$held[$this->key()] = ['answering' => null];
            try {
                $owned();

                return $callback($this);
            } finally {
                $this->writeFence = $previous;
                $this->cachedState = null;
                if ($held === null) {
                    unset(self::$held[$this->key()]);
                } else {
                    self::$held[$this->key()] = $held;
                }
            }
        }, $ttlSeconds, $waitSeconds);
    }

    /**
     * The session locks this process holds, by session key, with the step
     * position the run holding each one is answering.
     *
     * @var array<string, array{answering: ?int, readUpTo?: ?int, run?: ?string, running?: array<string, true>}>
     */
    private static array $held = [];

    /** @internal Whether THIS process holds the session lock for `$key`. */
    public static function holdsLock(string $key): bool
    {
        return isset(self::$held[$key]);
    }

    /** @internal The step position the run holding `$key` is answering, if any. */
    public static function answering(string $key): ?int
    {
        return self::$held[$key]['answering'] ?? null;
    }

    /** @internal Record the step the run holding `$key` is answering. */
    public static function rememberAnswering(string $key, ?int $position): void
    {
        if (isset(self::$held[$key])) {
            self::$held[$key]['answering'] = $position;
        }
    }

    /** @internal The newest stored position when the run holding `$key` read the conversation. */
    public static function readUpTo(string $key): ?int
    {
        return self::$held[$key]['readUpTo'] ?? null;
    }

    /** @internal Record the newest stored position when the run `$runId` holding `$key` read the conversation. */
    public static function rememberReadUpTo(string $key, ?int $position, ?string $runId = null): void
    {
        if (isset(self::$held[$key])) {
            self::$held[$key]['readUpTo'] = $position;
            self::$held[$key]['run'] = $runId;
        }
    }

    /**
     * @internal The pairing keys (see Thread::pairingKey()) of the calls running in the run holding `$key`.
     *
     * @return array<string, true>
     */
    public static function runningCalls(string $key): array
    {
        return self::$held[$key]['running'] ?? [];
    }

    /**
     * @internal Record the calls running in the run holding `$key`.
     *
     * @param  array<string, true>  $calls
     */
    public static function rememberRunningCalls(string $key, array $calls): void
    {
        if (isset(self::$held[$key])) {
            self::$held[$key]['running'] = $calls;
        }
    }

    /**
     * Run `$call`, then forget the calls it was remembered to be running
     * (see rememberRunningCalls()): those remembered before it stay.
     *
     * @internal
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $call
     * @return TReturn
     */
    public static function whileRunning(Closure $call): mixed
    {
        $before = array_map(static fn (array $held): array => $held['running'] ?? [], self::$held);
        try {
            return $call();
        } finally {
            foreach ($before as $key => $running) {
                self::rememberRunningCalls($key, $running);
            }
        }
    }

    /** @internal The id of the run holding `$key` that read the conversation, if any. */
    public static function heldRun(string $key): ?string
    {
        return self::$held[$key]['run'] ?? null;
    }

    /**
     * Run something that must not happen twice.
     *
     * Two workers can hold the same session at the same moment: a queued job
     * finishing a run while the user sends another message is ordinary. A turn
     * takes this lock itself, so start none inside it.
     *
     * @template TReturn
     *
     * @param  Closure(self): TReturn  $callback
     * @return TReturn
     */
    public function lock(Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        $this->assertWritableResolution();

        return $this->ephemeral->withLock(
            $this->key(),
            function () use ($callback): mixed {
                // Re-read inside the lock. State written by whoever held it
                // before us is otherwise invisible to this instance, and acting
                // on a stale read is the thing the lock is meant to prevent.
                $this->cachedState = null;

                return $callback($this);
            },
            $ttlSeconds,
            $waitSeconds,
        );
    }

    /**
     * Drop the ephemeral half, and the mode. The conversation is untouched.
     * In place of the lasting copy of the mode stays a mark that it was
     * forgotten: another worker may still hold the mode in a state of its own.
     * The mark is written first. When that fails nothing has changed; when the
     * state cannot be dropped after it, the default mode counts all the same;
     * only the mode in a state an earlier version wrote counts until the next
     * forget().
     */
    public function forget(): self
    {
        $this->cachedState = null;
        $this->changing(function (): void {
            $this->durable->put($this->key().':mode', ['mode' => null, 'forgotten' => true]);
            $this->ephemeral->forget($this->ephemeralKey());
            // Pre-runtime releases stored ephemeral state at the unsuffixed key.
            // One that ends in ":mode" holds the mode of another session.
            if (! str_ends_with($this->key(), ':mode')) {
                $this->ephemeral->forget($this->key());
            }
        });

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return $this->cachedState ??= $this->storedState();
    }

    /** @return array<string, mixed> The state as it is stored now. */
    private function storedState(): array
    {
        return self::stateAt($this->ephemeral, $this->key());
    }

    /**
     * The short-lived state of the session at `$key`, in one read.
     *
     * The first releases stored it at the key without a suffix, and an entry
     * of theirs can still be there. Its mode is taken as older than any
     * lasting copy, the mark of forget() included, so it is read as one that
     * was kept: it counts only where there is no lasting copy at all.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public static function stateAt(SessionStore $ephemeral, string $key): array
    {
        $state = $ephemeral->get($key.':ephemeral');
        if ($state !== null || str_ends_with($key, ':mode')) {
            return $state ?? [];
        }
        $first = $ephemeral->get($key) ?? [];

        return is_string($first['mode'] ?? null) ? [...$first, 'mode_kept' => $first['mode']] : $first;
    }

    /**
     * @template T
     *
     * Ordinary store reads retain expired-entry cleanup; explicit logical writes refuse.
     *
     * @param  Closure(Session): T  $resolve
     * @return T
     */
    public function resolveReadOnly(string $mode, Closure $resolve): mixed
    {
        $view = clone $this;
        $view->cachedState = null;
        $view->resolutionOnly = true;
        $view->resolvedMode = $mode;
        try {
            return $resolve($view);
        } finally {
            $view->resolutionOnly = false;
            $view->cachedState = null;
        }
    }

    /** @internal Tool factories may defer resource access while resolving an offer. */
    public function isReadOnlyResolution(): bool
    {
        return $this->resolutionOnly;
    }

    private function assertWritableResolution(): void
    {
        if ($this->resolutionOnly) {
            throw new \LogicException('Harness tool resolution is read-only.');
        }
    }

    /**
     * Every change of the short-lived state and of the kept mode runs in here,
     * one at a time over all processes: a change read before another one and
     * stored after it would bring the old mode back. Taken inside the session's
     * lock when a run holds that one, never the other way round, and never twice:
     * nothing in `$change` may ask for a lock or call into the application.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $change
     * @return TReturn
     *
     * @throws SessionLocked when others hold the lock all that time; nothing is stored then
     */
    private function changing(Closure $change): mixed
    {
        $this->assertWritableResolution();

        return $this->durable->withLock($this->key().':mode', $change);
    }

    protected function write(string $key, mixed $value): self
    {
        return $this->changing(fn (): self => $this->put([$key => $value]));
    }

    /**
     * Stores these fields on top of the state as it is stored now, in one
     * write. Another request or a tool may have changed the other fields since this session
     * read them, so they are never written back from its own copy. Only inside
     * changing().
     *
     * @param  array<string, mixed>  $fields
     */
    private function put(array $fields): self
    {
        $state = [...$this->storedState(), ...$fields];

        if ($this->writeFence !== null) {
            if (! ($this->writeFence)($state)) {
                $this->cachedState = null;
                throw SessionLockLost::afterRejectedWrite($this->key());
            }
        } else {
            $this->ephemeral->put($this->ephemeralKey(), $state, $this->ttlSeconds);
        }
        $this->cachedState = $state;

        return $this;
    }

    /** @param array<string, mixed> $details */
    protected function finishRun(string $id, string $status, array $details): self
    {
        $run = $this->run();
        if (! is_array($run) || ($run['id'] ?? null) !== $id) {
            throw new \LogicException('Harness run state changed while the run was active.');
        }

        return $this->changing(function () use ($id, $status, $details): self {
            // What is stored of the run, not this session's copy: after
            // forget() that is nothing, and its mode is not brought back.
            $stored = $this->storedState()['run'] ?? null;
            if (is_array($stored) && ($stored['id'] ?? null) !== $id) {
                // A newer run's record stands. Inside a turn it is offered to
                // the store unchanged, which refuses it when the lock was lost.
                return $this->writeFence === null ? $this : $this->put(['run' => $stored]);
            }

            return $this->put(['run' => [
                ...(is_array($stored) ? $stored : ['id' => $id]), ...$details, 'status' => $status, 'finished_at' => now()->toIso8601String(),
            ]]);
        });
    }

    protected function ephemeralKey(): string
    {
        return $this->key().':ephemeral';
    }

    protected function durableKey(): string
    {
        return $this->key().':durable';
    }
}
