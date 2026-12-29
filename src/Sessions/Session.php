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
use Prism\Harness\Contracts\MergesOwnedState;
use Prism\Harness\Contracts\ReadsCurrentState;
use Prism\Harness\Contracts\RenewsFencedLock;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Enums\InjectOutcome;
use Prism\Harness\Events\DenialAfterCallStarted;
use Prism\Harness\Events\RunCancelled;
use Prism\Harness\Events\RunCancelRequested;
use Prism\Harness\Events\RunStepped;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\PlanRefused;
use Prism\Harness\Exceptions\PlansDisabled;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Flow\FlowToolset;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Participants\ParticipantRef;
use Prism\Harness\Plans\PlanHandle;
use Prism\Harness\Plans\PlanMachine;
use Prism\Harness\Plans\Plans;
use Prism\Harness\Runs\RunIndex;
use Prism\Harness\Runs\RunOwners;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\StructuredAgentResponse;
use Prism\Harness\Subagents\ChildBinding;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Support\BlankTurns;
use Prism\Harness\Support\DurableFence;
use Prism\Harness\Support\EmptyCallId;
use Prism\Harness\Support\HostValues;
use Prism\Harness\Support\InjectedInput;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\RunLeases;
use Prism\Harness\Support\StepDeadline;
use Prism\Harness\Support\StoredAnswer;
use Prism\Harness\Tasks\StoreTaskSource;
use Prism\Harness\Tools\PendingTools;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolOutput;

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

    /**
     * Under a fenced lock whose store can merge in its write step: applies a
     * change to the state as stored, returning it, or null when the lock is
     * no longer this holder's (G-472, W2a).
     *
     * @var (Closure(Closure(array<string, mixed>|null): array<string, mixed>): (array<string, mixed>|null))|null
     */
    private ?Closure $mergeFence = null;

    /**
     * The run lease of the fenced lock held here ({@see RunLeases}, G-472):
     * every row the runtime writes is checked against it inside the write's
     * own transaction. Null when no fenced lock is held here.
     *
     * @var array{key: string, token: string}|null
     */
    private ?array $lease = null;

    /** The TTL, in seconds, the held lease was taken with: what a renewal extends it by. */
    private int $leaseTtl = 0;

    private bool $resolutionOnly = false;

    private ?string $resolvedMode = null;

    /** @var array<array-key, mixed>|null the run the last {@see self::beginRun()} replaced */
    private ?array $runBefore = null;

    /**
     * The runner start this Session object is running, while its run lasts
     * (G-387): read by {@see self::ownsStart()}. Shared with the read-only
     * views cloned from it.
     */
    private ?StartView $startView = null;

    /** This object's step deadline (G-430); never stored. See {@see self::withStepDeadline()}. */
    private ?float $stepDeadline = null;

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
        return $this->resolvedMode ?? $this->modeOf($this->state());
    }

    /**
     * The mode a state of this session holds, as {@see self::mode()} reads it.
     *
     * @param  array<string, mixed>  $state
     */
    private function modeOf(array $state): ?string
    {
        return self::modeIn($state, $this->durable, $this->key(), fn (string $run): bool => $this->ownsStart($run) || $this->taskRowExists($run));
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
     * A mode a runner start wrote ({@see self::usingProvisionalMode()}) counts
     * once `$confirmed` says that start recorded its task; until then the mode
     * before it does. Without `$confirmed` it counts at once. A mark no runner
     * start could have written reads as no mode.
     *
     * @internal
     *
     * @param  array<string, mixed>  $state
     * @param  (Closure(string): bool)|null  $confirmed  whether the start with this run id recorded its task
     */
    public static function modeIn(array $state, SessionStore $durable, string $key, ?Closure $confirmed = null): ?string
    {
        $mode = is_string($state['mode'] ?? null) ? $state['mode'] : null;
        $mark = $state[self::MODE_MARK] ?? null;
        if (array_key_exists(self::MODE_MARK, $state) && ! self::isStartMark($mark)) {
            return null;
        }
        if ($mode !== null && ($state['mode_kept'] ?? null) !== $mode) {
            return $mode;
        }

        $kept = self::keptMode($durable, $key, $confirmed);
        // Forgotten, whatever the state still holds.
        if ($kept === false) {
            return null;
        }
        // An entry that is gone was lost: the state still has its mode, and
        // the mark of a start beside it.
        if ($kept === null && is_array($mark) && ($mark['mode'] ?? null) === $mode && $confirmed !== null && ! $confirmed($mark['run'])) {
            return $mark['prior'];
        }

        return is_array($kept) ? $kept['mode'] : $mode;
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

            // The host's own choice: no runner start's mark stands over it.
            return $this->apply(static function (array $state) use ($mode): array {
                unset($state[self::MODE_MARK]);

                return [...$state, 'mode' => $mode, 'mode_kept' => $mode];
            });
        });
    }

    /** The mark beside a mode a runner start wrote. */
    private const MODE_MARK = 'mode_provisional';

    /** The same mark in the lasting copy. */
    private const KEPT_MARK = 'start';

    /**
     * The mode a runner start writes: PROVISIONAL, read as the mode before it
     * until the start recorded its task ({@see self::modeIn()}). Both copies
     * of the mode carry the mark, so the mode lasts as any other does.
     *
     * @internal Written by the runtime when the subagent runner starts a child run.
     */
    public function usingProvisionalMode(string $mode, string $runId): self
    {
        return $this->changing(function () use ($mode, $runId): self {
            // The mode before it, as stored now: a mode another worker set
            // before this write is the one kept.
            $mark = ['run' => $runId, 'mode' => $mode, 'prior' => $this->resolvedMode ?? $this->modeOf($this->storedState())];
            $this->durable->put($this->key().':mode', ['mode' => $mode, self::KEPT_MARK => $mark]);

            return $this->put(['mode' => $mode, 'mode_kept' => $mode, self::MODE_MARK => $mark]);
        });
    }

    /**
     * Whether `$mark` is one {@see self::usingProvisionalMode()} could have written.
     *
     * @phpstan-assert-if-true array{run: string, mode: string, prior: ?string} $mark
     */
    private static function isStartMark(mixed $mark): bool
    {
        return is_array($mark) && is_string($mark['run'] ?? null) && self::isRunId($mark['run']) && is_string($mark['mode'] ?? null)
            && array_key_exists('prior', $mark) && ($mark['prior'] === null || is_string($mark['prior']));
    }

    /**
     * The lasting copy of the mode of the session at `$key`: null when there
     * is none, false when forget() left its mark there. One that cannot be
     * read is an error, never the default mode: that one could allow more.
     *
     * @param  (Closure(string): bool)|null  $confirmed
     * @return array{mode: ?string}|false|null
     */
    private static function keptMode(SessionStore $durable, string $key, ?Closure $confirmed): array|false|null
    {
        $kept = $durable->get($key.':mode');
        $mode = $kept['mode'] ?? null;
        $forgotten = $kept !== null && array_key_exists('mode', $kept) && $mode === null && ($kept['forgotten'] ?? null) === true;
        if ($kept !== null && ! is_string($mode) && ! $forgotten) {
            throw new \RuntimeException('The stored mode of the session cannot be read.');
        }

        $mark = $kept[self::KEPT_MARK] ?? null;
        if ($mark !== null && ! self::isStartMark($mark)) {
            throw new \RuntimeException('The stored mode of the session cannot be read.');
        }
        if (is_string($mode) && is_array($mark) && $confirmed !== null && ! $confirmed($mark['run'])) {
            return ['mode' => $mark['prior']];
        }

        return $forgotten ? false : (is_string($mode) ? ['mode' => $mode] : null);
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
     * The provider and model binding the subagent runner gave this session's
     * child runs, or null for a session that has never been a child (G-321 E).
     *
     * Kept in the DURABLE half, beside the thread and its pending approvals.
     * A child is resumed by a person answering one of those approvals, which
     * may happen long after the ephemeral half has expired; a binding stored
     * there would be gone by then and the child would run on the root rules.
     *
     * @internal Read by the runtime for a run the runner did not start.
     */
    public function childBinding(): ?ChildBinding
    {
        $saved = $this->savedChild();

        return $saved === null ? null : self::bindingOf($saved);
    }

    /**
     * The provider the next turn of the session at `$key` would send to: a
     * subagent's from the binding it was started with, any other session's
     * its own, then its mode's, then `$default`. The order the runtime takes.
     *
     * @internal Asked by the session's thread while no run holds the session.
     *
     * @param  Closure(string): bool  $confirmed  whether the start with this run id recorded its task
     */
    public static function providerAt(string $key, ModeRegistry $modes, SessionStore $ephemeral, SessionStore $durable, ?string $default, Closure $confirmed): ?string
    {
        $state = self::stateAt($ephemeral, $key);
        [$saved, $counts] = self::childAt($durable, $key, $confirmed);
        $child = $counts && $saved !== null ? self::bindingOf($saved) : null;
        $own = $child === null ? ($state['provider'] ?? null) : $child->provider;
        if (is_string($own) && $own !== '') {
            return $own;
        }
        try {
            $mode = $modes->resolve(self::modeIn($state, $durable, $key, $confirmed))->provider;
        } catch (\InvalidArgumentException|\RuntimeException) {
            // No turn can start in a mode that cannot be read.
            $mode = null;
        }

        return $mode ?? $child->parentModeProvider ?? $default;
    }

    /** @param  array<string, mixed>  $saved */
    private static function bindingOf(array $saved): ChildBinding
    {
        $field = static fn (string $key): ?string => is_string($saved[$key] ?? null) ? $saved[$key] : null;

        return new ChildBinding($field('provider'), $field('model'), $field('parent_mode_provider'), $field('parent_mode_model'));
    }

    /**
     * The nesting depth the subagent runner gave this session's child runs,
     * or 0 for a session that has never been a child.
     *
     * @internal Read by the runtime, so a resumed child cannot delegate past
     * {@see RunContext::MAX_DEPTH}.
     */
    public function childDepth(): int
    {
        $depth = $this->savedChild()['depth'] ?? null;

        return is_int($depth) && $depth > 0 ? $depth : 0;
    }

    /**
     * The shared plan budget the turn that started this child spent from, as
     * the session key the plan belongs to and the plan id; null when it spent
     * from none (G-366). A child resumed outside the runner spends from it.
     *
     * @internal Read by the plan budget for a run the runner did not start.
     *
     * @return array{session: string, plan: string}|null
     */
    public function childPlanLedger(): ?array
    {
        $ledger = $this->savedRefs()['plan_ledger'] ?? null;

        return is_array($ledger) && is_string($ledger['session'] ?? null) && is_string($ledger['plan'] ?? null)
            ? ['session' => $ledger['session'], 'plan' => $ledger['plan']] : null;
    }

    /**
     * The plan steps the turn that started this child worked on; none when it
     * worked on none.
     *
     * @internal Read by the plans for a run the runner did not start.
     *
     * @return list<array{session: string, plan: string, step: string}>
     */
    public function childPlanSteps(): array
    {
        return Thread::planSteps($this->savedRefs()['plan_steps'] ?? null);
    }

    /**
     * The run tree this child was last started in, as the root session key
     * and root run id; null for a session never started in a tree of this
     * runtime. A child resumed outside the runner continues that tree's
     * budget rather than starting a fresh one.
     *
     * @internal Read by RunTrees for a run the runner did not start.
     *
     * @return array{session: string, run: string}|null
     */
    public function childTree(): ?array
    {
        $tree = $this->savedRefs()['tree'] ?? null;

        return is_array($tree) && is_string($tree['session'] ?? null) && is_string($tree['run'] ?? null)
            ? ['session' => $tree['session'], 'run' => $tree['run']] : null;
    }

    /**
     * The step ceiling the subagent runner gave this session's child run when
     * it last started it (G-387): min(its declared max_steps, what the parent
     * had left, max_steps_ceiling). Re-applied on every turn the runner did
     * not start, so a child resumed by its host keeps the ceiling it was
     * given. It is the delegation's LIFETIME budget: every turn the runner
     * did not start, resumes and new messages alike, spends from it until
     * the runner starts the child again (see {@see self::childDelegation()}).
     * Null for a session never started as a child, or saved before the
     * ceiling was kept (a linked child with none fails closed).
     *
     * @internal Read by the runtime for a run the runner did not start.
     */
    public function childStepCeiling(): ?int
    {
        $saved = $this->savedChild();
        if ($saved === null || ! array_key_exists('step_ceiling', $saved)) {
            return null;
        }
        $ceiling = $saved['step_ceiling'];

        // A value this runtime could not have written fails closed: no steps.
        return is_int($ceiling) && $ceiling >= 0 && $ceiling <= 9007199254740991 ? $ceiling : 0;
    }

    /**
     * The delegation the runner last started this child under (G-387): the
     * id of the durable count of the steps the child has used since, kept
     * beside the ceiling. Null for a session never started as a child.
     *
     * @internal
     */
    public function childDelegation(): ?string
    {
        $delegation = $this->savedChild()['delegation'] ?? null;

        return is_string($delegation) && $delegation !== '' ? $delegation : null;
    }

    /**
     * Whether this session is, or was, a subagent child: its thread is linked
     * beneath a parent, or it saved a child record (a binding, a run tree or
     * a plan ledger). Only a session that never was runs on its own mode.
     *
     * @internal
     */
    public function isLinkedChild(): bool
    {
        // The runner's address for a child, whatever was or was not saved
        // with it (an earlier release saved less).
        return str_contains($this->scope(), '::sub::')
            || $this->savedChild() !== null
            // Read, never created: this is a read the tool-resolution view allows.
            || Thread::existingAt($this->address())?->parent_thread_id !== null;
    }

    /**
     * @internal Written by the runtime when the subagent runner starts a child run.
     *
     * @param  array{session: string, plan: string}|null  $planLedger
     * @param  array{session: string, run: string}|null  $tree
     * @param  array{tree: array{session: string, run: string}|null, plan_ledger: array{session: string, plan: string}|null, plan_steps?: list<array{session: string, plan: string, step: string}>}|null  $confirmedRefs  the refs a provisional record reads as until it is confirmed
     * @param  list<array{session: string, plan: string, step: string}>  $planSteps
     */
    public function rememberChildBinding(ChildBinding $binding, int $depth, ?array $planLedger = null, ?array $tree = null, ?int $stepCeiling = null, ?string $delegation = null, ?string $provisional = null, ?array $confirmedRefs = null, array $planSteps = []): self
    {
        $this->assertWritableResolution();
        $child = [
            'provider' => $binding->provider,
            'model' => $binding->model,
            'parent_mode_provider' => $binding->parentModeProvider,
            'parent_mode_model' => $binding->parentModeModel,
            'depth' => $depth,
        ];
        if ($planLedger !== null) {
            $child['plan_ledger'] = $planLedger;
        }
        if ($tree !== null) {
            $child['tree'] = $tree;
        }
        if ($planSteps !== []) {
            $child['plan_steps'] = $planSteps;
        }
        if ($stepCeiling !== null) {
            $child['step_ceiling'] = max(0, $stepCeiling);
        }
        if ($delegation !== null) {
            $child['delegation'] = $delegation;
        }
        if ($provisional !== null) {
            // The runner start that wrote it (G-387): read as absent until
            // that run's task row exists ({@see self::savedChild()}).
            $child['provisional'] = $provisional;
            // The run tree and plan ledger the child was last CONFIRMED in
            // (G-387): what the refs read as until this start's task row
            // exists, so an unconfirmed start never detaches the child from
            // the tree and plan budget that bound it.
            $child['confirmed_refs'] = [
                'tree' => $confirmedRefs['tree'] ?? null,
                'plan_ledger' => $confirmedRefs['plan_ledger'] ?? null,
            ];
            if (($confirmedRefs['plan_steps'] ?? []) !== []) {
                $child['confirmed_refs']['plan_steps'] = $confirmedRefs['plan_steps'];
            }
        }
        // Under a key of its own (G-381): the session's durable record holds
        // host state, such as capabilities, that another process may change
        // while a child starts, and must never be rewritten from a stale read.
        $this->fencedDurable($this->childKey(), fn () => $this->durable->put($this->childKey(), ['child_binding' => $child]));

        return $this;
    }

    /**
     * The child record exactly as stored (binding, depth, refs, ceiling and
     * delegation id), or null when there is none: what a runner start's
     * commit restores when the start fails before its task row (G-387).
     *
     * @internal
     *
     * @return array<string, mixed>|null
     */
    public function childRecord(): ?array
    {
        return $this->durable->get($this->childKey());
    }

    /**
     * Put the child record back as {@see self::childRecord()} read it.
     *
     * @internal
     *
     * @param  array<string, mixed>|null  $record
     */
    public function restoreChildRecord(?array $record): void
    {
        $this->assertWritableResolution();
        $this->fencedDurable($this->childKey(), function () use ($record): void {
            if ($record === null) {
                $this->durable->forget($this->childKey());
            } else {
                $this->durable->put($this->childKey(), $record);
            }
        });
    }

    /**
     * The session's mode slot as stored: whether it is set, and its value,
     * then the same for the mark a runner start keeps beside it and for the
     * mode as it was last kept, and the lasting copy itself.
     *
     * @internal
     *
     * @return array{0: bool, 1: mixed, 2: bool, 3: mixed, 4: bool, 5: mixed, 6: array<string, mixed>|null}
     */
    public function modeSlot(): array
    {
        $state = $this->state();

        return [array_key_exists('mode', $state), $state['mode'] ?? null,
            array_key_exists(self::MODE_MARK, $state), $state[self::MODE_MARK] ?? null,
            array_key_exists('mode_kept', $state), $state['mode_kept'] ?? null,
            $this->durable->get($this->key().':mode')];
    }

    /**
     * Put the mode slot back as {@see self::modeSlot()} read it, absent
     * included, and only while the slot is still the one the runner start
     * `$runId` wrote with `$mode`: checked against each copy as it is stored
     * now, so a mode another worker set meanwhile is kept.
     *
     * @internal
     *
     * @param  array{0: bool, 1: mixed, 2: bool, 3: mixed, 4: bool, 5: mixed, 6: array<string, mixed>|null}  $slot
     */
    public function restoreModeSlot(array $slot, string $mode, string $runId): void
    {
        $this->changing(function () use ($slot, $mode, $runId): void {
            $key = $this->key().':mode';
            $kept = $this->durable->get($key);
            if (($kept['mode'] ?? null) === $mode && is_array($kept[self::KEPT_MARK] ?? null) && ($kept[self::KEPT_MARK]['run'] ?? null) === $runId) {
                $slot[6] === null ? $this->durable->forget($key) : $this->durable->put($key, $slot[6]);
            }
            $this->apply(static function (array $state) use ($slot, $mode, $runId): array {
                $mark = $state[self::MODE_MARK] ?? null;
                if (($state['mode'] ?? null) !== $mode || ! is_array($mark) || ($mark['run'] ?? null) !== $runId) {
                    return $state;
                }
                foreach (['mode', self::MODE_MARK, 'mode_kept'] as $at => $field) {
                    unset($state[$field]);
                    if ($slot[$at * 2] === true) {
                        $state[$field] = $slot[$at * 2 + 1];
                    }
                }

                return $state;
            });
        });
    }

    /**
     * The child record every reader goes through: the binding, depth, refs,
     * ceiling and delegation id. A record a runner start wrote is
     * PROVISIONAL (G-387): it names that start's run id, and it is the
     * child's record only once that run's task row (the user row recorded
     * with its run id) exists in the child's thread. Until then it reads as
     * ABSENT, so a start that failed before its task row needs no second
     * write to be undone: a linked child with no record is refused, no
     * saved ceiling allows nothing, and an approval on it is unanswerable.
     * The row is the authority; nothing is written to confirm it.
     *
     * A record with no mark (written before marks were kept) is the record.
     * A mark that is not a run id this runtime could have written fails
     * closed: the record reads as absent.
     *
     * The runner's own run reads none of this before its task row: its
     * binding is its context's, and its delegation id is handed to it.
     *
     * @return array<string, mixed>|null
     */
    private function savedChild(): ?array
    {
        [$saved, $confirmed] = $this->storedChild();

        return $confirmed ? $saved : null;
    }

    /**
     * The run tree and plan ledger the child reads as: those of its record
     * once confirmed; for a record not yet confirmed, the refs it was last
     * CONFIRMED with, kept beside it (G-387). Only ever narrowing: a start
     * that never recorded its task row cannot detach the child from the tree
     * and plan budget that bound it, nor move it into a fresh one. A garbage
     * mark reads as no record, and no refs.
     *
     * @return array<string, mixed>|null
     */
    private function savedRefs(): ?array
    {
        [$saved, $confirmed] = $this->storedChild();
        if ($saved === null || $confirmed) {
            return $saved;
        }
        $refs = $saved['confirmed_refs'] ?? null;

        return is_string($saved['provisional'] ?? null) && self::isRunId($saved['provisional']) && is_array($refs) ? $refs : null;
    }

    /**
     * The child record as stored, and whether it is confirmed.
     *
     * @return array{0: array<string, mixed>|null, 1: bool}
     */
    private function storedChild(): array
    {
        return self::childAt($this->durable, $this->key(), fn (string $run): bool => $this->ownsStart($run) || $this->taskRowExists($run));
    }

    /**
     * @param  Closure(string): bool  $confirmed
     * @return array{0: ?array<string, mixed>, 1: bool}
     */
    private static function childAt(SessionStore $durable, string $key, Closure $confirmed): array
    {
        $saved = $durable->get($key.':child')['child_binding'] ?? null;
        // A binding saved before it had a key of its own.
        $saved ??= ($durable->get($key.':durable') ?? [])['child_binding'] ?? null;
        if (! is_array($saved)) {
            return [null, false];
        }
        if (array_key_exists('provisional', $saved)) {
            $run = $saved['provisional'];
            if (! is_string($run) || ! self::isRunId($run) || ! $confirmed($run)) {
                return [$saved, false];
            }
        }

        return [$saved, true];
    }

    /**
     * Whether the run recorded its task row in this session's thread: the
     * user row recorded with its run id (G-387). Read, never written; a
     * session with no thread has none.
     *
     * @internal
     */
    public function taskRowExists(string $runId): bool
    {
        return Thread::existingAt($this->address())?->storedMessages()
            ->where('type', MessageMapper::TYPE_USER)->where('run_id', $runId)->exists() ?? false;
    }

    /**
     * The start's own run reads its own state (G-387). From commit (b) until
     * its run ends, the Session object the run uses (and every read-only
     * view of it) reads the records and the mode that start wrote as
     * confirmed: a host tool provider, a tool body, a memory hook or the
     * plan service asking this Session for its mode, binding, refs, depth or
     * ceiling during the start's run gets the start's values, never the
     * child's previous ones. Every other Session object, in this process or
     * another, keeps the provisional rule: absent until the task row exists.
     * In memory only; nothing is written to set or clear it.
     *
     * Only a view the RUNTIME entered confirms anything: it keeps the views
     * it entered, and a view host code makes by calling this itself is not
     * one of them, so it confirms nothing, even for a run the slot still
     * says is running (a crash residue).
     *
     * @internal Set by the runtime once a runner start's commit (b) succeeds.
     */
    public function enterStart(string $runId): StartView
    {
        $this->leaveStart();

        return $this->startView = new StartView($runId);
    }

    /**
     * End the start's own view (G-387), for this Session object and every
     * view cloned from it.
     *
     * @internal Called by the runtime when the start's run ends, failed or not.
     */
    public function leaveStart(): void
    {
        if ($this->startView !== null) {
            $this->startView->run = null;
            $this->startView = null;
        }
    }

    /**
     * Whether this Session object is running the runner start that wrote
     * `$runId`'s records (G-387): its view is one the runtime entered and
     * names that run, AND the run slot
     * holds that run, still running. A view set on a session whose start is
     * not running (one that failed, or that a host named by hand) confirms
     * nothing, so it can never make a dead approval answerable.
     */
    private function ownsStart(string $runId): bool
    {
        $view = $this->startView;
        $run = $view?->run;
        if ($view === null || $run === null || $run !== $runId || ! ($this->runtime ?? app(AgentRuntime::class))->enteredStart($view)) {
            return false;
        }
        $stored = $this->storedRun();

        return $stored !== null && ($stored['id'] ?? null) === $runId && ($stored['status'] ?? null) === 'running';
    }

    private static function isRunId(string $id): bool
    {
        return preg_match('/\Arun_[0-9a-f]{24}\z/D', $id) === 1;
    }

    private function childKey(): string
    {
        return $this->key().':child';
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

    /**
     * The blank end_turn continuations this session's runs asked for, if they
     * asked (G-391.3). Null: the mode's own limit.
     */
    public function blankContinuations(): ?int
    {
        $limit = $this->state()['blank_continuations'] ?? null;

        return is_int($limit) && $limit >= 0 && $limit <= BlankTurns::MAX ? $limit : null;
    }

    /**
     * Ask for fewer blank end_turn continuations than the mode allows (G-391.3).
     * A LOWER bound only: a run that asks for more than its mode allows is
     * refused when it starts, never given the larger number.
     *
     * @throws \InvalidArgumentException outside 0..BlankTurns::MAX
     */
    public function usingBlankContinuations(int $limit): self
    {
        if ($limit < 0 || $limit > BlankTurns::MAX) {
            throw new \InvalidArgumentException(sprintf('blank_continuations must be a whole number from 0 to %d.', BlankTurns::MAX));
        }

        return $this->write('blank_continuations', $limit);
    }

    /**
     * Hold every model step of the calls made through THIS object to
     * $seconds (G-430): from 0.001 to 86400, or null to clear it. It outranks
     * the mode's and the app's `step_deadline`, and never the run's remaining
     * `max_seconds`, which still cuts it.
     *
     * Not written to the session's state: another worker, another Session
     * object for the same conversation, and a subagent's child never see it.
     * A value outside the bounds, zero included, is refused here, before
     * anything is sent.
     */
    public function withStepDeadline(int|float|null $seconds): self
    {
        $this->stepDeadline = StepDeadline::requested($seconds);

        return $this;
    }

    /** The step deadline set on this object, if one was. */
    public function stepDeadline(): ?float
    {
        return $this->stepDeadline;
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

        // The thread asks this session's offer which tools a step it parks
        // can be served by (G-493).
        $runtime = $this->runtime ?? app(AgentRuntime::class);

        return Thread::forAddress($this->address)->withOfferProbe(fn (string $name): bool => $runtime->offersNow($this, $name));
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
        // Never while a turn waits on a tool that outlasts it (G-391.6 A, F8):
        // its held step belongs to this thread. Settle it first (complete,
        // expirePendingTools() past the deadline, or cancel()).
        if (($this->pendingToolRecord()['held'] ?? []) !== []) {
            throw RunNotPermitted::awaitingTool();
        }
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
     * This session's task list as the run holding its lock writes it: every
     * write fenced by the run's lease ({@see DurableFence}).
     *
     * @internal
     */
    public function runTasks(): StoreTaskSource
    {
        $this->assertWritableResolution();

        return new StoreTaskSource(
            store: $this->durable instanceof IndexedSessionStore ? $this->durable->forTasks() : $this->durable,
            list: $this->key(),
            leaseSeconds: $this->taskLeaseSeconds,
            runLease: $this->lease,
        );
    }

    /**
     * This session's agent plan (G-360).
     *
     * Plans are optional and off unless the host turns on
     * `prism-harness.plans.enabled` AND the session's mode sets `plans`.
     *
     * @throws PlansDisabled
     */
    public function plan(): PlanHandle
    {
        $this->assertWritableResolution();

        return app(Plans::class)->handle($this);
    }

    /**
     * Where this session's plan is stored: the durable store, always. A
     * half-finished plan that vanished on a deploy would read as finished.
     *
     * @internal
     */
    public function planStore(): SessionStore
    {
        return $this->durable;
    }

    /**
     * Hold the plan driver's lock, so one advance runs at a time per session.
     * A second advance gets SessionLocked and does nothing.
     *
     * @internal
     *
     * @return Closure(): void
     */
    public function holdPlanLock(int $ttlSeconds): Closure
    {
        $this->assertWritableResolution();
        if (! $this->ephemeral instanceof HeldSessionLocks) {
            throw new \LogicException('Plans require the ephemeral store to implement HeldSessionLocks.');
        }
        $store = $this->ephemeral;
        $key = $this->key().':plan-advance';
        $token = $store->acquireFencedLock($key, $ttlSeconds, 0);
        $released = false;

        return function () use ($store, $key, $token, &$released): void {
            if (! $released) {
                $released = true;
                $store->releaseFencedLock($key, $token);
            }
        };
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
     * Complete a tool that outlasted its turn (G-391.6 A), with the
     * capability its `start` was handed and the job's output.
     *
     * `unknown` for a malformed, forged, guessed or another session's
     * capability; `already_done` for one used before; `expired` when the
     * call's deadline had passed (its result is then the deadline error);
     * `ok` otherwise. Once every pending call of the step is settled the step
     * is recorded and the turn resumes as a new run (an empty-prompt send);
     * a resume that fails is reported, its own events say how it ended, and
     * the result stays recorded. Waits for the session lock as a send does:
     * a completion that arrives while the run is still in its step may meet
     * `SessionLocked`, and is then sent again.
     *
     * WHO completed the call (G-489) is the actor `$context` names, and only
     * that: the host authenticates whoever calls this and says so here. With
     * none, the completion is the host's (`PendingTools::HOST_ACTOR`), never
     * the actor of the turn that went pending, and never anything the output,
     * the job or the stored record asserts. The resumed turn runs as that
     * actor (no actor when none was named).
     */
    public function completeTool(#[\SensitiveParameter] string $capability, ToolOutput|string $output, ?RunContext $context = null): CompleteOutcome
    {
        $this->assertWritableResolution();
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        return $this->runtime->completeTool($this, $capability, $output, self::completingActor($context));
    }

    /**
     * Settle every pending call whose deadline has passed with the deadline
     * error (G-391.6 A), and resume the turn once none is left. How many it
     * settled. The calls it settles are attributed as `completeTool()`'s are
     * (G-489): to the actor `$context` names, else the host.
     */
    public function expirePendingTools(?RunContext $context = null): int
    {
        $this->assertWritableResolution();
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        return $this->runtime->expirePendingTools($this, self::completingActor($context));
    }

    /**
     * The actor a completing call names (G-489): the host's, from its run
     * context, and only as a non-empty string. Null when it named none.
     */
    private static function completingActor(?RunContext $context): ?string
    {
        // Only a metadata context names one, as for send(): a run context
        // handed back carries the actor of the turn that went pending.
        $actor = $context?->metadataOnly === true ? $context->actor : null;

        return is_string($actor) && $actor !== '' && $actor !== PendingTools::HOST_ACTOR ? $actor : null;
    }

    /**
     * The calls this session's turn is waiting on (G-391.6 A). Never a
     * capability and never its hash.
     *
     * @return list<array{toolCallId: ?string, toolName: string, deadlineAt: int, handle: ?string, status: string}>
     */
    public function pendingTools(): array
    {
        return PendingTools::view($this->pendingToolRecord());
    }

    /**
     * The durable pending-tool record (G-391.6 A), or null.
     *
     * @internal
     *
     * @return array<string, mixed>|null
     */
    public function pendingToolRecord(): ?array
    {
        $record = $this->durable->get($this->pendingToolsKey());

        return is_array($record) && $record !== [] ? $record : null;
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>|null  $record
     */
    public function putPendingToolRecord(?array $record): void
    {
        $this->assertWritableResolution();
        $this->fencedDurable($this->pendingToolsKey(), function () use ($record): void {
            if ($record === null) {
                $this->durable->forget($this->pendingToolsKey());
            } else {
                $this->durable->put($this->pendingToolsKey(), $record);
            }
        });
    }

    private function pendingToolsKey(): string
    {
        return $this->key().':pending-tools';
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

        // A request is read as the plain value it is stored as; one whose
        // serialised form differs is refused before anything happens.
        $id = $approval instanceof ToolApprovalRequest ? HostValues::request($approval)->approvalId : $approval;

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
     * The decisions are recorded at the call. Throws SessionLocked after that
     * while another request holds the session: the next turn acts on them.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     *
     * @throws ApprovalNotPending
     * @throws SessionLocked
     */
    public function decide(array $decisions, ?RunContext $context = null): AgentResponse
    {
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        if ($decisions === []) {
            throw new \InvalidArgumentException('decide() needs at least one decision.');
        }
        // Each decision as the plain value it is stored as, before any check,
        // event or write: what is checked and announced is what is stored.
        $decisions = HostValues::decisions($decisions);

        $this->recordDecisions($decisions, $context);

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
        $decisions = HostValues::decisions($decisions);

        /** @var list<ToolApprovalResponse> $before the denials recorded while another request held the session */
        $before = [];

        return $this->runtime->streamDecisionSteps($this, $decisions, function () use ($decisions, &$before, $context): array {
            // Inside the held lock: the run state read here is the one the
            // lock protects, and the decisions are durable before anything runs.
            $parked = $this->run();
            $parkedId = is_array($parked) && ($parked['status'] ?? null) !== 'running' && is_string($parked['id'] ?? null)
                ? $parked['id'] : null;
            $lastSeq = $parkedId !== null && is_int($parked['last_seq'] ?? null) ? $parked['last_seq'] : 0;

            return [$parkedId, $lastSeq, [...$before, ...$this->recordDecisions($decisions, $context)]];
        }, $context, function () use ($decisions, &$before, $context): array {
            $denials = array_values(array_filter($decisions, static fn (ToolApprovalResponse $decision): bool => ! $decision->approved));
            try {
                $before = $denials === [] ? [] : $this->recordDecisions($denials, $context);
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
     * decision that was not recorded. The same holds when the turn that would
     * act on the approvals could not begin (see assertDecidable()).
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @return list<ToolApprovalResponse> the decisions as recorded
     */
    protected function recordDecisions(array $decisions, ?RunContext $context = null): array
    {
        // A subclass may call this directly: the same plain values.
        $decisions = HostValues::decisions($decisions);
        $runId = $this->run()['id'] ?? null;
        // Reads what each decided tool declares, before the lock is taken: a
        // tool's factory is the application's code.
        $announce = $this->runtime?->recordToolDecisions($this, $decisions);
        [$recorded, $refused, $taken, $late, $stopped] = $this->thread()->deciding(function () use ($decisions, $runId, $context): array {
            $states = $this->thread()->approvalStates();
            $decisions = self::denialsByQuestion($decisions, $states);
            $refused = $this->refusedDecisions($decisions, $states);
            $taken = $refused === [] ? $decisions : array_values(array_filter(
                $decisions,
                static fn (ToolApprovalResponse $decision): bool => ! $decision->approved && ! isset($refused[$decision->approvalId]),
            ));
            $stopped = null;
            try {
                $this->assertDecidable($taken, $context);
            } catch (RunNotPermitted|PlanRefused $stopped) {
                $taken = array_values(array_filter($taken, static fn (ToolApprovalResponse $decision): bool => ! $decision->approved));
                $this->assertDecidable($taken, $context);
            }
            $recorded = $this->deniedWhenCallIdsRepeat($this->standingDecisions($taken));
            if ($recorded !== []) {
                // Under the run lease held here, if any: a resumer whose lease
                // lapsed after the checks above writes no decision.
                $this->thread()->recordDecisions(new ToolResultMessage(toolApprovalResponses: $recorded), $runId, $this->runLease());
            }

            return [$recorded, $refused, $taken, array_filter($recorded, static fn (ToolApprovalResponse $decision): bool => ! $decision->approved
                && in_array('partly_started', array_column($states[$decision->approvalId] ?? [], 'state'), true)), $stopped];
        });
        if ($recorded !== []) {
            // Announced only once written.
            if ($announce !== null) {
                $announce($recorded);
            }
            // A plan held on one of these approvals reads the decision from
            // the thread, before the run resumes.
            app(Plans::class)->decided($this);
        }
        foreach ($late as $decision) {
            event(new DenialAfterCallStarted($this->key(), $decision->approvalId));
        }
        if ($refused !== []) {
            // Thrown after the denials are written, so it never undoes them.
            throw ApprovalNotPending::refused($refused, array_values(array_unique(array_map(static fn (ToolApprovalResponse $decision): string => $decision->approvalId, $taken))));
        }
        if ($stopped !== null) {
            throw $stopped;
        }

        return $recorded;
    }

    /**
     * Refuse decisions the turn that acts on them could not begin with: a
     * lost child binding, a cancelled or spent context, or a shared plan
     * budget that is not this turn's. Recorded, they would be used up by a
     * turn that is then refused.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     *
     * @throws RunNotPermitted
     * @throws PlanRefused
     */
    private function assertDecidable(array $decisions, ?RunContext $context): void
    {
        if ($decisions === []) {
            return;
        }
        $this->runtime?->assertDecisionsActionable($this, $context,
            array_filter($decisions, static fn (ToolApprovalResponse $decision): bool => $decision->approved) === []);
        app(Plans::class)->assertDecisionsFunded($this, array_map(
            static fn (ToolApprovalResponse $decision): string => $decision->approvalId, $decisions), $context);
        app(RunTrees::class)->assertDecisionsFunded($this, $context);
    }

    /**
     * A denial whose id is empty, or holds only invisible characters, names
     * no question: it counts for every question of the newest step whose call
     * can still be stopped, and is recorded for each of them. A denial that
     * names one of them comes first, so its own reason is kept. Where no such
     * question is left it stays as it is, and is refused.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @param  array<string, non-empty-list<array{state: string, passed: bool, last: bool, several: bool, named: bool, copied: bool}>>  $states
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
     * @param  array<string, non-empty-list<array{state: string, passed: bool, last: bool, several: bool, named: bool, copied: bool}>>  $states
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
     * @param  array<string, non-empty-list<array{state: string, passed: bool, last: bool, several: bool, named: bool, copied: bool}>>  $states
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
            // Settled, never pending: a cancelled run never resumes.
            if ($this->approvalStop($id) !== null) {
                $refused[$id] = 'run_cancelled';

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
                // An earlier row holds the call: no answer starts it again.
                $now['copied'] => 'not_waiting',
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

    /**
     * This session's latest run, or null when it has none.
     *
     * A run parked on an approval when a person cancelled it reads `status`
     * `cancelled` (G-285): the cancel is durable even though the parked run
     * had no process to write it.
     *
     * @return array<string, mixed>|null
     */
    public function run(): ?array
    {
        $run = $this->currentRun($this->storedRun());
        if ($run === null) {
            return null;
        }
        $run = $this->withCancel($run);
        if (is_string($run['id'] ?? null) && $this->heldCancelRequestedFor($run['id'])) {
            $run['held_cancelled'] = true;
        }

        return $run;
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function withCancel(array $run): array
    {
        $status = $run['status'] ?? null;
        if ($status !== 'running' && $status !== 'cancelled' && is_string($run['id'] ?? null) && $this->cancelRequestedFor($run['id'])) {
            // Why it ended, as for a run a cancel stopped while running.
            $run['status'] = 'cancelled';
            $run['failure'] = 'cancelled';
        }

        return $run;
    }

    /**
     * The run slot exactly as stored.
     *
     * @return array<string, mixed>|null
     */
    private function storedRun(): ?array
    {
        $run = $this->state()['run'] ?? null;

        return is_array($run) ? $run : null;
    }

    /**
     * The run a reader of this session's current run sees (G-387). A runner
     * start's run is PROVISIONAL until its task row exists: one that ended
     * without it never happened, and the run it replaced (the run the child
     * is parked on, say) is still the current one, so it can be cancelled
     * and its approvals stamped and answered as before. While it is still
     * running it is the current run. Nothing is written to settle this.
     *
     * @param  array<string, mixed>|null  $run
     * @return array<string, mixed>|null
     */
    private function currentRun(?array $run): ?array
    {
        if ($run === null || ($run['provisional'] ?? null) !== true || ($run['status'] ?? null) === 'running') {
            return $run;
        }
        $id = $run['id'] ?? null;
        if (is_string($id) && $this->taskRowExists($id)) {
            return $run;
        }
        $prior = $run['prior'] ?? null;

        return is_array($prior) ? $prior : null;
    }

    /**
     * How many run ids a session remembers, so cancel() can tell one of its
     * own earlier runs (`not-running`) from an id it never issued (`refused`).
     */
    private const RUN_HISTORY = 20;

    /** How many approvals ended by a cancel a session remembers beside those of the step that waits. */
    private const CANCELLED_APPROVALS = 200;

    /**
     * @param  array{tree: array{session: string, run: string}|'host'|'none', depth: int}|null  $tree  the run tree the run belongs to, as it began (G-381)
     */
    public function beginRun(string $id, string $mode, string $provider, string $model, ?string $parentRunId = null, ?string $rootRunId = null, ?string $turnId = null, ?array $tree = null, bool $provisional = false, ?int $leaseSeconds = null): self
    {
        // No run starts on a schema without the trust column (G-387 round
        // 17): before it writes, reads or runs anything.
        if (! ThreadMessage::hasTrustColumn($this->thread()->getConnectionName())) {
            throw RunNotPermitted::notMigrated();
        }
        // The run tree the run belongs to, kept DURABLY by run id: a cancel
        // marks it and a cancel check reads it, from any process and after
        // the ephemeral half has expired, for as long as the run id is one
        // this session remembers.
        $membership = ['tree' => $tree['tree'] ?? 'none', 'depth' => $tree['depth'] ?? 0];
        $this->rememberRunTree($id, $membership);
        // Who owns the run, and until when (G-391.5): read by the run reaper,
        // written only here, under the session's fenced lock.
        $owners = app(RunOwners::class);
        $owner = $owners->owner($leaseSeconds ?? (int) config('prism-harness.agent.lock_ttl', 300));

        $run = [
            'run' => [
                'id' => $id, 'status' => 'running', 'mode' => $mode, 'owner' => $owner->toArray(),
                'provider' => $provider, 'model' => $model, 'started_at' => now()->toIso8601String(),
                // The run's tags, so a cancel from another process carries them.
                'parent_run_id' => $parentRunId, 'root_run_id' => $rootRunId, 'turn_id' => $turnId,
                // The run tree it belongs to, as it began (G-381).
                'tree' => $membership['tree'], 'depth' => $membership['depth'],
                // A runner start (G-387): the current run only once its task
                // row exists; the run it replaces is kept beside it.
                ...($provisional ? ['provisional' => true] : []),
            ],
        ];
        $this->changing(function () use ($id, $run, $provisional): void {
            // The lasting copy is behind when an earlier version switched the
            // session, and is brought up to it. One that was lost is put back.
            // It is never overwritten otherwise.
            $state = $this->storedState();
            $this->runBefore = $this->priorRun($state);
            $switched = is_string($state['mode'] ?? null) ? $state['mode'] : null;
            if ($switched !== null && (($state['mode_kept'] ?? null) !== $switched || $this->durable->get($this->key().':mode') === null)) {
                $mark = $state[self::MODE_MARK] ?? null;
                $this->durable->put($this->key().':mode', ['mode' => $switched,
                    // A mode of a start that has not recorded its task stays one.
                    ...(self::isStartMark($mark) && $mark['mode'] === $switched ? [self::KEPT_MARK => $mark] : [])]);
            }
            if ($provisional) {
                $run['run']['prior'] = $this->priorRun($state);
            }
            $history = is_array($state['run_history'] ?? null) ? array_values(array_filter($state['run_history'], 'is_string')) : [];
            $this->put([...($switched === null ? [] : ['mode_kept' => $switched]), ...$run,
                'run_history' => array_slice(array_values(array_unique([...$history, $id])), -self::RUN_HISTORY)]);
        });
        // A candidate for the reaper, only on an installation that reaps.
        if ($owners->enabled()) {
            RunIndex::add($this->runIndexStore(), $this->key(), $id, $this->threadIdForIndex(), $this->agent());
        }

        return $this;
    }

    /**
     * The mode the run `$runId` began in, where it is the run this session's
     * current one replaced; null when that is not known.
     *
     * @internal Read by a run that carries out what an earlier one asked.
     */
    public function modeOfRunBefore(string $runId): ?string
    {
        $mode = ($this->runBefore['id'] ?? null) === $runId ? ($this->runBefore['mode'] ?? null) : null;

        return is_string($mode) ? $mode : null;
    }

    /**
     * Where this session's runs are indexed for the reaper (G-391.5): its OWN
     * durable store, beside the state its runs live in, so a reaper over the
     * same stores reaches every run, whichever stores the session was built
     * on. Never through the address wrapper: the index belongs to no address.
     */
    private function runIndexStore(): SessionStore
    {
        return $this->durable instanceof IndexedSessionStore ? $this->durable->inner() : $this->durable;
    }

    /** The thread's id, for the reaper's parked check; null when it cannot be read. */
    private function threadIdForIndex(): ?int
    {
        try {
            $id = $this->thread()->getKey();

            return is_int($id) ? $id : (is_numeric($id) ? (int) $id : null);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The status of this run in the run slot as stored, or null when the
     * slot holds another run (G-387).
     *
     * @internal
     */
    public function runStatus(string $id): ?string
    {
        $run = $this->storedRun();
        $status = $run !== null && ($run['id'] ?? null) === $id ? ($run['status'] ?? null) : null;

        return is_string($status) ? $status : null;
    }

    /**
     * The current run a runner start replaces, as a reader sees it, without
     * the run it replaced in turn.
     *
     * @param  array<string, mixed>  $state  the state as stored
     * @return array<string, mixed>|null
     */
    private function priorRun(array $state): ?array
    {
        $prior = $this->currentRun(is_array($state['run'] ?? null) ? $state['run'] : null);
        if ($prior !== null) {
            unset($prior['prior'], $prior['provisional']);
        }

        return $prior;
    }

    /**
     * Ask this session's run to stop (G-285), from any process.
     *
     * The flag is DURABLE: written to the session's durable store, so a queue
     * worker running the run sees it at its next check even when the request
     * calling this is a different process. The run checks it between model
     * steps and before each tool call, and stops at the first check after the
     * flag is set. A tool call already executing is NOT interrupted: it
     * finishes, its result is recorded, and the next step or tool is refused.
     * The run then ends `cancelled`, with {@see RunCancelled}, and never
     * resumes. Cancelling a run stops the whole run tree it belongs to: its
     * subagents, and the workflow it is a node of.
     *
     * A run parked on an approval is cancelled at once: every approval it is
     * waiting on reads as settled-cancelled ({@see self::approvalStatus()}),
     * and deciding one is refused.
     *
     * So is a run that ended while the thread still waits: the one that asked,
     * and the session's last run, which may have ended before it carried the
     * answers out. No later run starts those calls.
     *
     * A run that ENDED (failed or completed) while its step was held on
     * tools that outlast their turn (G-391.6) keeps its status: only its held
     * tools are cancelled, and the approvals the same step asked for, which
     * read as cancelled once the step is stored. Cancelling an ended run's
     * held tools takes the session lock: while another request holds it,
     * cancel() throws {@see SessionLocked} having written nothing; call it
     * again.
     *
     * The run id must be this session's run. An id this session never issued
     * is `refused`, whatever session it belongs to.
     *
     * WHO MAY CANCEL IS THE APPLICATION'S DECISION, as with approve(): the
     * session is scoped to a participant, but "this user may stop THIS run"
     * is a question only the host can answer. Authorize before calling.
     */
    public function cancel(string $runId): CancelOutcome
    {
        $this->assertWritableResolution();
        if (! $this->runtime instanceof AgentRuntime || $this->heldLocks() === null) {
            return CancelOutcome::Unsupported;
        }
        if (preg_match('/\Arun_[0-9a-f]{24}\z/D', $runId) !== 1) {
            return CancelOutcome::Refused;
        }

        /** @var list<RunCancelRequested|RunCancelled> $events */
        $events = [];
        $awaiting = false;
        $endedHolding = false;
        $outcome = $this->underCancelLock(function () use ($runId, &$events, &$awaiting, &$endedHolding): CancelOutcome {
            // Read fresh: the run is written by whichever process executes it.
            $this->cachedState = null;
            $state = $this->state();
            $stored = is_array($state['run'] ?? null) ? $state['run'] : null;
            $run = $this->currentRun($stored);
            // A runner start still running before its task row (G-387): the
            // run it replaced is still the one a person may be parked on.
            $prior = $stored !== null && $run === $stored && ($stored['provisional'] ?? null) === true ? ($stored['prior'] ?? null) : null;
            if (is_array($prior) && ($prior['id'] ?? null) === $runId && ! $this->taskRowExists((string) ($stored['id'] ?? ''))) {
                $run = $prior;
            }
            if ($run === null && Thread::existingAt($this->address()) !== null) {
                // The state is gone, and the thread still names the run that
                // waits for a person: a yes to it is not carried out either.
                $waiting = $this->waitingRuns();
                $run = $waiting === [] ? null : ['id' => in_array($runId, $waiting, true) ? $runId : $waiting[0]];
            }
            if ($run === null) {
                return CancelOutcome::NoTurn;
            }
            $last = ($run['id'] ?? null) === $runId;
            if (! $last && ($run['status'] ?? null) !== 'running' && $this->stepWaitsFor($runId, false)) {
                // An earlier run asked what the thread still waits on, and the
                // run after it ended without carrying the answers out.
                $run = ['id' => $runId];
            }
            if (($run['id'] ?? null) !== $runId) {
                $history = is_array($state['run_history'] ?? null) ? $state['run_history'] : [];

                return in_array($runId, $history, true) ? CancelOutcome::NotRunning : CancelOutcome::Refused;
            }
            $tag = static fn (string $key): ?string => is_string($run[$key] ?? null) ? $run[$key] : null;
            $requested = $this->cancelRequestedFor($runId);
            $status = $run['status'] ?? null;
            if ($status === 'running') {
                // Twice is harmless: the run stops once, and only the first
                // cancel announces it. Each is recorded: a person can have
                // answered a question since an earlier one, and that one can
                // have been made on another run of the tree.
                // A runner start that has not recorded its task carries the
                // answers out that were stored before it: those are ended. A
                // question nobody answered is not its own, and stays.
                $starting = ($run['provisional'] ?? null) === true && ! $this->taskRowExists($runId);
                $this->recordCancel($runId, ! $starting, $starting ? $this->thread()->decidedApprovalIdsAwaitingResult() : []);
                $this->cancelTreeOf($runId);
                if (! $requested) {
                    $events[] = new RunCancelRequested($this->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'),
                        $this->agent(), $tag('turn_id'), 'running');
                }

                return CancelOutcome::Ok;
            }
            if ($status === 'awaiting_tool' && ! $requested) {
                // Waiting on tools that outlast its turn (G-391.6 A): no
                // process runs it, so it is settled here. Its pending calls
                // end with a fixed text, and it never resumes.
                $this->recordCancel($runId);
                $this->cancelTreeOf($runId);
                $awaiting = true;
                $events[] = new RunCancelRequested($this->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'),
                    $this->agent(), $tag('turn_id'), 'awaiting_tool');
                // Its one RunCancelled is announced here (G-501): the claim
                // stops the settle that ends it from announcing a second.
                if ($this->claimCancelAnnouncement($runId)) {
                    $events[] = new RunCancelled($this->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'),
                        $this->agent(), $tag('turn_id'));
                }

                return CancelOutcome::Ok;
            }
            $pending = $this->pendingToolRecord();
            if (! $requested && in_array($status, ['failed', 'completed'], true) && $pending !== null
                && ($pending['run_id'] ?? null) === $runId && ($pending['held'] ?? []) !== []) {
                // A run that ENDED after its step was held (G-391.6 review
                // rounds 2 to 4): decided again under the SESSION lock (see
                // cancelEndedHolding()), where no completion or new turn can
                // interleave. Nothing is written here.
                $endedHolding = true;

                return CancelOutcome::NotRunning;
            }
            if ($requested || ! $this->stepWaitsFor($runId, $last)) {
                return CancelOutcome::NotRunning;
            }
            // Parked on a person: no process is running it, so it is settled
            // here. Its approvals now read as cancelled and cannot be decided.
            $this->recordCancel($runId);
            $this->cancelTreeOf($runId);
            $events[] = new RunCancelRequested($this->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'),
                $this->agent(), $tag('turn_id'), 'parked');
            // A run that ended cancelled on its own ledger has announced that.
            if ($status !== 'cancelled') {
                $events[] = new RunCancelled($this->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'),
                    $this->agent(), $tag('turn_id'));
            }

            return CancelOutcome::Ok;
        });
        if ($endedHolding) {
            // Session lock first, then the cancel lock: the order every run's
            // end already takes. A busy session throws SessionLocked; nothing
            // was written, so cancel again.
            return $this->runtime->cancelHeldTools($this, $runId);
        }
        if ($awaiting) {
            // The request is announced first, the cancellation last, and
            // both whatever a listener of the settled calls does (G-489
            // delta review). The calls settle under the session lock; when
            // another request holds it, the flag is durable: the next
            // completion, expiry or request settles them as cancelled first.
            $requestedEvent = array_shift($events);
            try {
                if ($requestedEvent !== null) {
                    event($requestedEvent);
                }
            } finally {
                try {
                    $this->runtime->settleCancelledTools($this, $runId);
                } catch (SessionLocked) {
                } finally {
                    foreach ($events as $event) {
                        event($event);
                    }
                }
            }

            return $outcome;
        }
        foreach ($events as $event) {
            event($event);
        }

        return $outcome;
    }

    /**
     * Give this session's running run a person's message, delivered at its
     * next step boundary (G-391.4), from any process.
     *
     * The message is written to a DURABLE, ordered inbox under the same lock
     * a cancel takes, so a queue worker running the run sees it at its next
     * boundary: after the step's tool results, before the next provider
     * request. It is recorded in the thread as the PERSON'S words, never as
     * a row the harness wrote, before the request that carries it is sent.
     * A message the turn ends before delivering is not lost: the next turn
     * opens with it (or, with `injection.on_turn_end` = `continue`, the run
     * takes one more step for it).
     *
     * CONTENT, NEVER CONTROL. A message changes nothing but what the model
     * reads: the run's mode, tool offer, approvals, tool policy and budgets
     * stay those it started with. "Stop" typed here is text; stopping is
     * {@see self::cancel()}. A run parked on an approval is `not-running`:
     * the decision API is the only way past an approval, never chat.
     *
     * A HOST API, NEVER A TOOL. No tool, subagent or model output can reach
     * it, so no prompt-injected model can forge "the person said".
     *
     * WHO MAY INJECT IS THE APPLICATION'S DECISION, as with cancel(): the
     * principal that may prompt this session. Authorize before calling.
     */
    public function inject(string $runId, UserMessage|string $message): InjectOutcome
    {
        $this->assertWritableResolution();
        if (! $this->runtime instanceof AgentRuntime || $this->heldLocks() === null) {
            return InjectOutcome::Unsupported;
        }
        if (preg_match('/\Arun_[0-9a-f]{24}\z/D', $runId) !== 1) {
            return InjectOutcome::Refused;
        }
        $text = InjectedInput::textOf($message, InjectedInput::maxBytes());
        if ($text === null) {
            return InjectOutcome::Refused;
        }

        return $this->underCancelLock(function () use ($runId, $text): InjectOutcome {
            // Read fresh: the run is written by whichever process executes it.
            $this->cachedState = null;
            $state = $this->state();
            $run = $this->currentRun(is_array($state['run'] ?? null) ? $state['run'] : null);
            if ($run === null || ($run['id'] ?? null) !== $runId) {
                // An id this session never issued is refused, whoever's it is.
                $history = is_array($state['run_history'] ?? null) ? $state['run_history'] : [];

                return in_array($runId, $history, true) ? InjectOutcome::NotRunning : InjectOutcome::Refused;
            }
            if (($run['status'] ?? null) !== 'running' || $this->cancelRequestedFor($runId) || $this->parkedOn($runId)) {
                return InjectOutcome::NotRunning;
            }
            $entries = $this->injectionEntries();
            if (count($entries) >= InjectedInput::maxPending()) {
                return InjectOutcome::Full;
            }
            $entries[] = [
                'id' => 'inj_'.bin2hex(random_bytes(12)),
                'run_id' => $runId,
                'text' => $text,
                'injected_at' => now()->toIso8601String(),
            ];
            $this->durable->put($this->injectKey(), ['entries' => $entries]);

            return InjectOutcome::Queued;
        });
    }

    /**
     * The undelivered injected messages, oldest first (G-391.4).
     *
     * @internal Read by the runtime at a step boundary and when a run ends.
     *
     * @return list<array{id: string, run_id: string, text: string, injected_at: string}>
     */
    public function pendingInjections(): array
    {
        return $this->injectionEntries();
    }

    /**
     * Deliver the inbox EFFECTIVELY ONCE (G-391.4), under the cancel lock:
     * entries a delivery already recorded in the thread (a worker died
     * before clearing them) are removed, never delivered again; the rest are
     * handed to `$deliver`, which records them, and removed once it returns
     * true. False: not now (they stay queued).
     *
     * @internal Called by the runtime at a step boundary.
     *
     * @param  Closure(list<array{id: string, run_id: string, text: string, injected_at: string}>): bool  $deliver
     * @return list<array{id: string, run_id: string, text: string, injected_at: string}> what was delivered now
     */
    public function deliverInjections(Closure $deliver): array
    {
        return $this->underCancelLock(function () use ($deliver): array {
            $entries = $this->injectionEntries();
            if ($entries === []) {
                return [];
            }
            $recorded = InjectedInput::alreadyRecorded($entries, $this->thread()->injectedRows(array_column($entries, 'id')));
            $fresh = array_values(array_filter($entries, static fn (array $entry): bool => ! in_array($entry['id'], $recorded, true)));
            $delivered = $fresh !== [] && $deliver($fresh);
            $this->removeInjections([...$recorded, ...($delivered ? array_column($fresh, 'id') : [])]);

            return $delivered ? $fresh : [];
        });
    }

    /** @param list<string> $ids */
    private function removeInjections(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $kept = array_values(array_filter($this->injectionEntries(),
            static fn (array $entry): bool => ! in_array($entry['id'], $ids, true)));
        if ($kept === []) {
            $this->durable->forget($this->injectKey());

            return;
        }
        $this->durable->put($this->injectKey(), ['entries' => $kept]);
    }

    /** @return list<array{id: string, run_id: string, text: string, injected_at: string}> */
    private function injectionEntries(): array
    {
        $record = $this->durable->get($this->injectKey());
        $entries = [];
        foreach (is_array($record['entries'] ?? null) ? $record['entries'] : [] as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null) && is_string($entry['run_id'] ?? null)
                && is_string($entry['text'] ?? null) && is_string($entry['injected_at'] ?? null)) {
                $entries[] = ['id' => $entry['id'], 'run_id' => $entry['run_id'], 'text' => $entry['text'], 'injected_at' => $entry['injected_at']];
            }
        }

        return $entries;
    }

    private function injectKey(): string
    {
        return $this->key().':inject';
    }

    /**
     * Where an approval stands (G-285): `pending`, `approved`, `denied`,
     * `cancelled` (its run, or the run that carried the answers out, was
     * cancelled before the call started, or the plan it was asked for was
     * cancelled or replaced, so it never runs), `superseded`
     * (never decided, and a later turn ended it; or decided, and a subagent
     * runner start ended the call before any resume acted on it, so it never
     * ran), `interrupted` (approved, and its call was started but never got
     * a result: it may have run, and it is never run again; G-387 round 15),
     * or `unknown` (no step of this thread asks for it). An approval in a
     * cancelled run never reads `pending`. A denial stored after the approved
     * call had started, or had its result, did not stop it: the approval
     * never reads `denied` for that.
     */
    public function approvalStatus(string $approvalId): string
    {
        // Read, never created: a read the tool-resolution view allows.
        $thread = Thread::existingAt($this->address());
        if ($thread === null || ($thread->approvalRunId($approvalId) === null && ! $thread->askedByApplication($approvalId))) {
            return 'unknown';
        }
        $decided = $thread->reportedDecisions();
        if (array_key_exists($approvalId, $decided)) {
            // Stopped before it started, and the call has the outcome that
            // says so, also where a runner start gave it.
            if ($decided[$approvalId] && $thread->endedByCancel($approvalId)) {
                return 'cancelled';
            }
            // A runner start ended the call, and it never ran (G-387): the
            // decision was never acted on, so the call reads as ended.
            if ($thread->endedByStart($approvalId) || $thread->supersededByLaterStep($approvalId)) {
                return 'superseded';
            }
            // Started, and no result of its own (G-387 round 15): it was
            // interrupted and may have run. Never re-run; never "not run".
            if ($decided[$approvalId] && $thread->interrupted($approvalId)) {
                return 'interrupted';
            }
            // Replaced, under an earlier version, with no outcome written:
            // it never runs (round 15).
            if ($thread->replacedWithoutOutcome($approvalId)) {
                return 'superseded';
            }

            // Approved, never started, in a run a person then cancelled: it
            // never ran and now never will, so it is not `approved`.
            if ($decided[$approvalId] && in_array($approvalId, $thread->approvedIdsAwaitingRun(), true)
                && $this->approvalStop($approvalId, $thread) !== null) {
                return 'cancelled';
            }

            return $decided[$approvalId] ? 'approved' : 'denied';
        }
        if ($this->approvalStop($approvalId, $thread) !== null || $thread->endedByCancel($approvalId)) {
            return 'cancelled';
        }

        return in_array($approvalId, $thread->pendingApprovalIds(), true) ? 'pending' : 'superseded';
    }

    /**
     * Whether a person cancelled this run (G-285), read from the durable store.
     *
     * @internal Read by the runtime's cancel checks.
     *
     * @param  bool  $now  as committed now, also inside an older transaction, and locked until that ends ({@see ReadsCurrentState})
     */
    public function cancelRequestedFor(string $runId, bool $now = false): bool
    {
        $record = $this->durableEntry($this->cancelKey(), $now);
        $runs = is_array($record['runs'] ?? null) ? $record['runs'] : [];

        // A run of a run tree a person cancelled is cancelled with it,
        // whichever session the cancel was made on: the tree the run began
        // in, and nothing else (G-381).
        return array_key_exists($runId, $runs) || app(RunTrees::class)->treeCancelled($this, $this->runTree($runId), $now);
    }

    /**
     * An entry of the durable store; with `$now` as committed now, where the
     * store can read it so.
     *
     * @internal
     *
     * @return array<string, mixed>|null
     */
    public function durableEntry(string $key, bool $now): ?array
    {
        return $now && $this->durable instanceof ReadsCurrentState ? $this->durable->current($key) : $this->durable->get($key);
    }

    /**
     * What the call of this approval reads when it never starts, whatever turn
     * comes next: a person stopped what it was asked for
     * ({@see self::approvalCancelled()}), or the plan it was asked for was
     * cancelled or replaced. Null when nothing stopped it.
     *
     * @internal Asked before an approved call starts, and when a turn begins.
     *
     * @param  bool  $now  as {@see self::cancelRequestedFor()} takes it
     */
    public function approvalStop(string $approvalId, ?Thread $thread = null, bool $now = false): ?string
    {
        $thread ??= $this->thread();
        if ($this->approvalCancelled($approvalId, $thread, $now)) {
            return Thread::CANCELLED_RESULT;
        }
        foreach ($thread->approvalPlans($approvalId) as $step) {
            $stop = $this->planStop($step, $now);
            if ($stop !== null) {
                return $stop;
            }
        }

        return null;
    }

    /**
     * What a call reads that was asked for a step of a plan which was
     * cancelled, or which another plan replaced; null for any other. A plan
     * that was completed stops nothing: nobody said no.
     *
     * @internal
     *
     * @param  array{session: string, plan: string, step: string}  $step
     */
    public function planStop(array $step, bool $now): ?string
    {
        $plan = $this->planOf($step, $now);
        if (PlanMachine::isLive($plan) || ($plan['status'] ?? null) === 'done') {
            return null;
        }

        return ($plan['status'] ?? null) === 'cancelled' ? Thread::PLAN_CANCELLED_RESULT : Thread::PLAN_ENDED_RESULT;
    }

    /**
     * The plan of this step as it is stored, that of a subagent child's parent
     * too; null when it is gone or another plan stands there.
     *
     * @internal
     *
     * @param  array{session: string, plan: string, step: string}  $step
     * @return array<string, mixed>|null
     */
    public function planOf(array $step, bool $now): ?array
    {
        $plan = $this->durableEntry(Plans::key($step['session']), $now)['plan'] ?? null;

        return is_array($plan) && ($plan['id'] ?? null) === $step['plan'] ? $plan : null;
    }

    /**
     * Whether a person's Stop ended what this approval was asked for: the
     * run that asked was cancelled, or a run that carried out the answers to
     * its step. The call then never starts, whatever turn comes next. A
     * cancel on the ledger of a run context is not one. Nor is the end of a
     * plan: {@see self::approvalStop()} asks both.
     *
     * @internal
     *
     * @param  bool  $now  as {@see self::cancelRequestedFor()} takes it
     */
    public function approvalCancelled(string $approvalId, ?Thread $thread = null, bool $now = false): bool
    {
        $thread ??= $this->thread();
        $asker = $thread->approvalRunId($approvalId);
        if ($asker !== null && $this->cancelRequestedFor($asker, $now)) {
            return true;
        }
        $approvals = $this->durableEntry($this->cancelKey(), $now)['approvals'] ?? null;
        if (is_array($approvals) && array_key_exists($approvalId, $approvals)) {
            return true;
        }
        foreach ($thread->runsCarryingOut($approvalId) as $runId) {
            if ($this->cancelRequestedFor($runId, $now)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The durable run tree of the parked run an empty-prompt turn resumes
     * (G-381): the run its paused approvals were issued in, read from the
     * thread, so it holds after the ephemeral half has expired. Null for a
     * new prompt, or a run in no durable tree.
     *
     * @internal Read by RunTrees when a root turn begins.
     *
     * @return array{session: string, run: string}|null
     */
    public function resumedRunTree(string $prompt): ?array
    {
        if ($prompt !== '') {
            return null;
        }
        $thread = $this->thread();
        foreach ($thread->pausedApprovalIds() as $approvalId) {
            $runId = $thread->approvalRunId($approvalId);
            $tree = $runId === null ? null : $this->runTree($runId);
            if ($tree !== null) {
                return $tree;
            }
        }

        return null;
    }

    /**
     * The durable run tree a run of this session began in (G-381), or null
     * for a run in the host's tree, in none, or not remembered.
     *
     * @return array{session: string, run: string}|null
     */
    private function runTree(string $runId): ?array
    {
        $runs = $this->durable->get($this->runTreesKey())['runs'] ?? null;
        $tree = is_array($runs) && is_array($runs[$runId] ?? null) ? ($runs[$runId]['tree'] ?? null) : null;

        return is_array($tree) && is_string($tree['session'] ?? null) && is_string($tree['run'] ?? null)
            ? ['session' => $tree['session'], 'run' => $tree['run']] : null;
    }

    /**
     * Whether an empty-prompt turn would continue a cancelled run (G-285):
     * one parked on approvals of a cancelled run, or a current run a person
     * cancelled while it ran. Such a turn is refused: a cancelled
     * run never resumes.
     *
     * @internal
     */
    public function resumesCancelledRun(string $prompt): bool
    {
        if ($prompt !== '') {
            return false;
        }
        $thread = $this->thread();
        foreach ($thread->pausedApprovalIds() as $approvalId) {
            if ($this->approvalStop($approvalId, $thread) !== null) {
                return true;
            }
        }
        // ONE rule for every cancelled run (G-285 ruling): an empty prompt
        // continues the current run, and a run a person cancelled, parked or
        // stopped while running, is never continued. Refused before anything
        // begins; a new message is a new turn and runs.
        $current = $this->run()['id'] ?? null;

        return is_string($current) && $this->cancelRequestedFor($current);
    }

    /**
     * End a run as cancelled (G-285).
     *
     * @internal Called by the runtime when a cancel stopped the run.
     */
    public function cancelRun(string $id): self
    {
        return $this->finishRun($id, 'cancelled', ['failure' => 'cancelled']);
    }

    /**
     * Whether this run ended cancelled (G-285).
     *
     * @internal
     */
    public function runWasCancelled(string $id): bool
    {
        // The run as stored: a provisional run that ended is still this run.
        $stored = $this->storedRun();
        $run = $stored === null ? null : $this->withCancel($stored);

        return is_array($run) && ($run['id'] ?? null) === $id && ($run['status'] ?? null) === 'cancelled';
    }

    /**
     * Whether this run's thread rows end on approvals it is still parked on:
     * ones nobody has decided yet, or decided ones no resume has acted on
     * (the call has no outcome). Both are a run waiting on a person: a cancel
     * settles it, or the next empty-prompt turn would run an approved call
     * of a run the person stopped.
     */
    private function parkedOn(string $runId): bool
    {
        return in_array($runId, $this->waitingRuns(), true);
    }

    /**
     * Whether the thread still waits on a question run `$runId` asked, or on
     * an answer nothing carried out yet, and no cancel ended it. `$last`: the
     * session's last run, stopped for the whole step, whoever asked. A
     * question the application stored counts for it only once it is answered.
     */
    private function stepWaitsFor(string $runId, bool $last): bool
    {
        $thread = $this->thread();
        $decided = $thread->decidedApprovalIdsAwaitingResult();
        foreach ([...$thread->pendingApprovalIds(), ...$decided] as $approvalId) {
            $asker = $thread->approvalRunId($approvalId);
            if (($asker === $runId || ($last && ($asker !== null || in_array($approvalId, $decided, true)))) && ! $this->approvalCancelled($approvalId, $thread)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the runs that asked what the thread still waits on, as their own rows name them */
    private function waitingRuns(): array
    {
        $thread = $this->thread();
        $runs = array_map($thread->approvalRunId(...), [...$thread->pendingApprovalIds(), ...$thread->decidedApprovalIdsAwaitingResult()]);

        return array_values(array_unique(array_filter($runs, is_string(...))));
    }

    /**
     * Mark the run tree a cancelled run belongs to, so the other runs of it
     * parked in other sessions, or running in other processes, stop too: the
     * tree it began in (G-381). A run in the host's tree, or in none, marks
     * nothing; only its own flag is set.
     */
    private function cancelTreeOf(string $runId): void
    {
        $tree = $this->runTree($runId);
        if ($tree !== null) {
            app(RunTrees::class)->cancelTree($this, $tree);
        }
    }

    /**
     * Keep a run's tree under its own durable key (G-381), so it never
     * rewrites the session's other durable state, written under the session
     * lock the run begins in. The newest runs are kept, by an explicit
     * sequence rather than the store's key order, and a run whose approvals
     * the thread is still parked on is never dropped, nor one that began to
     * carry their answers out: a resume that keeps failing must not forget
     * the tree it resumes, nor that a person stopped it.
     *
     * @param  array{tree: mixed, depth: mixed}  $membership
     */
    private function rememberRunTree(string $id, array $membership): void
    {
        $this->assertWritableResolution();
        $stored = $this->durable->get($this->runTreesKey()) ?? [];
        $runs = is_array($stored['runs'] ?? null) ? $stored['runs'] : [];
        $seq = is_int($stored['seq'] ?? null) ? $stored['seq'] + 1 : 1;
        $runs[$id] = [...$membership, 'seq' => $seq];
        $parked = $this->runsOfWaitingStep();
        $order = [];
        foreach ($runs as $runId => $entry) {
            $order[(string) $runId] = is_array($entry) && is_int($entry['seq'] ?? null) ? $entry['seq'] : 0;
        }
        arsort($order, SORT_NUMERIC);
        $kept = [];
        foreach ($order as $runId => $unused) {
            if (count($kept) < self::RUN_HISTORY || isset($parked[$runId])) {
                $kept[$runId] = $runs[$runId];
            }
        }
        $this->fencedDurable($this->runTreesKey(), fn () => $this->durable->put($this->runTreesKey(), ['seq' => $seq, 'runs' => $kept]));
    }

    /**
     * The runs whose Stop ends what the step that waits now asked for (see
     * approvalCancelled()): those that asked, and those that began to carry
     * the answers out while a call of it is open.
     *
     * @return array<string, true>
     */
    private function runsOfWaitingStep(): array
    {
        $thread = $this->thread();
        $runs = [];
        foreach ($thread->pausedApprovalIds() as $approvalId) {
            foreach (array_filter([$thread->approvalRunId($approvalId), ...$thread->runsCarryingOut($approvalId)]) as $runId) {
                $runs[$runId] = true;
            }
        }

        return $runs;
    }

    private function runTreesKey(): string
    {
        return $this->key().':run-trees';
    }

    /**
     * Flag the run as cancelled and, in the same write, the approvals whose
     * calls it would have started: a run that carries answers out has an id
     * of its own, and the run that asked is not flagged. A question the
     * application stored counts only once it is answered: one it stores while
     * the run goes on is a new question.
     *
     * @param  ?string  $runId  null flags no run, only approvals
     * @param  bool  $answersStep  whether the approvals of the step that waits now are flagged
     * @param  list<string>  $besides  approvals flagged besides those
     */
    private function recordCancel(?string $runId, bool $answersStep = true, array $besides = []): void
    {
        $record = $this->durable->get($this->cancelKey()) ?? [];
        $runs = is_array($record['runs'] ?? null) ? $record['runs'] : [];
        $approvals = is_array($record['approvals'] ?? null) ? $record['approvals'] : [];
        $now = now()->toIso8601String();
        $thread = $this->thread();
        foreach ($answersStep ? [...$thread->decidedApprovalIdsAwaitingResult(), ...$thread->pendingApprovalIds()] : [] as $approvalId) {
            if ($thread->approvalRunId($approvalId) !== null || ($thread->approvalDecisions()[$approvalId] ?? null) !== null) {
                $approvals[$approvalId] = $now;
            }
        }
        foreach ($besides as $approvalId) {
            $approvals[$approvalId] = $now;
        }
        if ($runId !== null) {
            $runs[$runId] = $now;
        }
        // A held step waits too: it is stored once its tools settle.
        $waiting = array_fill_keys([...$thread->pausedApprovalIds(), ...PendingTools::openApprovals($this->pendingToolRecord())], true);
        // Bounded: the newest flags are the ones a run or an approval can
        // still ask about, and those of the step that still waits, however old.
        $this->durable->put($this->cancelKey(), [
            'runs' => array_slice($runs, -self::RUN_HISTORY, preserve_keys: true) + array_intersect_key($runs, $this->runsOfWaitingStep()),
            'approvals' => array_slice($approvals, -self::CANCELLED_APPROVALS, preserve_keys: true) + array_intersect_key($approvals, $waiting),
        ]);
    }

    /**
     * Run a cancel decision, or a run's end, under this session's cancel lock,
     * so a cancel racing a run's last step cannot both return `ok` and leave
     * the run `completed`: whichever takes the lock second sees the other.
     *
     * Its own key, never the session lock, which the running run holds. The
     * order is always session lock, then cancel lock, so they cannot deadlock.
     *
     * NOT re-entrant: work run under it must not call anything that takes it
     * again. A section that also ends a run calls writeRunEnd(), which
     * expects the lock already held, never finishRun() (G-501).
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function underCancelLock(Closure $work): mixed
    {
        $store = $this->heldLocks();
        if ($store === null) {
            return $work();
        }
        $key = $this->key().':cancel-lock';
        $token = $store->acquireFencedLock($key, 10, 10);
        try {
            return $work();
        } finally {
            $store->releaseFencedLock($key, $token);
        }
    }

    /** The ephemeral store, when it can hold a lock outside a callback; null when it cannot. */
    private function heldLocks(): ?HeldSessionLocks
    {
        $store = $this->ephemeral;
        if (! $store instanceof HeldSessionLocks
            || ($store instanceof IndexedSessionStore && ! $store->supportsHeldLocks())) {
            return null;
        }

        return $store;
    }

    private function cancelKey(): string
    {
        return $this->key().':cancel';
    }

    /**
     * End a run that waited on tools that outlast its turn (G-391.6) and
     * that a cancel reached (G-501): its own, or its run tree's.
     *
     * Under the cancel lock, the STORED status moves from `awaiting_tool`
     * to `cancelled` here at most once, and the run's one RunCancelled is
     * claimed with it. Whoever settles it (a completion, an expiry, a new
     * request) and however they race, exactly one of them is told to
     * announce it, and none is when its own cancel already did.
     *
     * @internal Called by the runtime when it settles a waiting run's tools.
     * When it returns non-null the caller runs afterCancelledAwaiting()
     * next, and announces RunCancelled (when told to) whatever that throws.
     *
     * @return bool|null null when nothing was ended; otherwise whether the caller announces RunCancelled
     */
    public function closeCancelledAwaiting(string $runId): ?bool
    {
        // One acquisition: the status check, the end and the claim are one
        // section, and the run's end is written by writeRunEnd(), which
        // expects the lock held, so the lock is never taken twice.
        return $this->underCancelLock(function () use ($runId): ?bool {
            if ($this->runStatus($runId) !== 'awaiting_tool' || ! $this->cancelRequestedFor($runId)) {
                return null;
            }
            $this->runToFinish($runId);
            $this->writeRunEnd($runId, 'cancelled', ['failure' => 'cancelled']);

            return $this->claimCancelAnnouncement($runId);
        });
    }

    /**
     * What follows the end closeCancelledAwaiting() wrote, outside the
     * cancel lock: the plan's reconcile, the run tree's settle and the
     * reaper's index. Kept apart so a failure here never costs the run the
     * announcement its claim already took.
     *
     * @internal Called by the runtime right after closeCancelledAwaiting().
     */
    public function afterCancelledAwaiting(string $runId): void
    {
        // Only after an end that was written: the stored run is that run, cancelled.
        if ($this->runStatus($runId) !== 'cancelled') {
            return;
        }
        $this->afterRunEnd($runId);
    }

    /**
     * Claim a cancelled run's one RunCancelled (G-501): true the first time
     * for a run, false ever after. Durable, beside the cancel flags under
     * a key of its own, and bounded like them. Called under the cancel lock.
     */
    private function claimCancelAnnouncement(string $runId): bool
    {
        $key = $this->key().':cancel-announced';
        $record = $this->durable->get($key) ?? [];
        $runs = is_array($record['runs'] ?? null) ? $record['runs'] : [];
        if (array_key_exists($runId, $runs)) {
            return false;
        }
        $runs[$runId] = now()->toIso8601String();
        $this->durable->put($key, ['runs' => array_slice($runs, -self::RUN_HISTORY, preserve_keys: true)]);

        return true;
    }

    /**
     * @param  list<string>  $toolCalls  the NAMES of the tools this run invoked, in order
     */
    public function completeRun(string $id, string $finishReason, array $toolCalls = [], ?string $deadlineFailure = null): self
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
            ...($deadlineFailure === null ? [] : ['deadline_failure' => $deadlineFailure]),
        ]);
    }

    /**
     * The run parked on tools that outlast its turn (G-391.6 A): status
     * `awaiting_tool`. Not `running`, so no reaper takes it for a dead run.
     *
     * @param  list<string>  $toolCalls
     */
    public function awaitTool(string $id, array $toolCalls = []): self
    {
        return $this->finishRun($id, 'awaiting_tool', ['finish_reason' => 'tool-calls', 'tool_calls' => $toolCalls]);
    }

    /** @param  ?string  $deadlineFailure  G-430: the CLASS label of a transport failure a step deadline replaced, never its message */
    public function failRun(string $id, string $failure, ?string $deadlineFailure = null): self
    {
        return $this->finishRun($id, 'failed', [
            'failure' => $failure,
            ...($deadlineFailure === null ? [] : ['deadline_failure' => $deadlineFailure]),
        ]);
    }

    /**
     * Whether the held tools of run `$runId`, which had already ended, were
     * cancelled (G-391.6): the run itself was not, and keeps its status. Its
     * own durable key, beside the run cancel flags: never a write of the
     * session's state (review round 4).
     *
     * @internal
     */
    public function heldCancelRequestedFor(string $runId): bool
    {
        $record = $this->durable->get($this->heldCancelKey());

        return is_array($record['runs'] ?? null) && array_key_exists($runId, $record['runs']);
    }

    /**
     * Under the session lock (the runtime holds it): whether run `$runId`
     * ended while its step is still held and its tools were not already
     * cancelled; if so, its held cancel is recorded, under the cancel lock,
     * with the approvals the step asks for, and its tags are returned for
     * the event. Null: nothing to cancel, and
     * nothing was written (a completion or a new turn came first).
     *
     * @internal
     *
     * @return array{parent_run_id: ?string, root_run_id: ?string, turn_id: ?string}|null
     */
    public function cancelEndedHolding(string $runId): ?array
    {
        return $this->underCancelLock(function () use ($runId): ?array {
            $this->cachedState = null;
            $run = $this->storedRun();
            $pending = $this->pendingToolRecord();
            if (! is_array($run) || ($run['id'] ?? null) !== $runId || ! in_array($run['status'] ?? null, ['failed', 'completed'], true)
                || $this->cancelRequestedFor($runId) || $this->heldCancelRequestedFor($runId)
                || $pending === null || ($pending['run_id'] ?? null) !== $runId || ($pending['held'] ?? []) === []) {
                return null;
            }
            $record = $this->durable->get($this->heldCancelKey()) ?? [];
            $runs = is_array($record['runs'] ?? null) ? $record['runs'] : [];
            $runs[$runId] = now()->toIso8601String();
            // The approvals first: with a store that cannot write both at
            // once, a process that dies in between leaves approvals no yes
            // carries out, and a cancel that can be asked for again.
            $asked = PendingTools::openApprovals($pending);
            $this->fencedDurable($this->heldCancelKey(), function () use ($runs, $asked): void {
                $this->recordCancel(null, besides: $asked);
                $this->durable->put($this->heldCancelKey(), ['runs' => array_slice($runs, -self::RUN_HISTORY, preserve_keys: true)]);
            });
            $tag = static fn (string $key): ?string => is_string($run[$key] ?? null) ? $run[$key] : null;

            return ['parent_run_id' => $tag('parent_run_id'), 'root_run_id' => $tag('root_run_id'), 'turn_id' => $tag('turn_id')];
        });
    }

    private function heldCancelKey(): string
    {
        return $this->key().':held-cancel';
    }

    /**
     * Mark the run as one that may resume on its own once its pending tools
     * settle (G-391.6 review round 3, kept by G-489 without an actor): a
     * resume runs only when its record and its run row both say so.
     *
     * @internal
     */
    public function markResumable(string $id): self
    {
        return $this->changing(function () use ($id): self {
            $run = $this->storedState()['run'] ?? null;

            return is_array($run) && ($run['id'] ?? null) === $id ? $this->put(['run' => [...$run, 'resumable' => true]]) : $this;
        });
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
        // Taken BEFORE the store's lock, so the run lease never outlasts it.
        $until = RunLeases::nowMs() + $ttlSeconds * 1000;
        $token = $store->acquireFencedLock($key, $ttlSeconds, $waitSeconds);
        try {
            RunLeases::take($key, $token, $until);
        } catch (\Throwable $failed) {
            $store->releaseFencedLock($key, $token);

            throw $failed;
        }

        // Re-read inside the lock, as fencedLock() does.
        $this->cachedState = null;
        $previous = $this->writeFence;
        $previousMerge = $this->mergeFence;
        $previousLease = $this->lease;
        $previousTtl = $this->leaseTtl;
        $this->writeFence = fn (array $state): bool => $store->putIfOwned($key, $token, $state, $this->ttlSeconds);
        $this->mergeFence = $store instanceof MergesOwnedState
            ? fn (Closure $change): ?array => $store->mergeIfOwned($key, $token, $change, $this->ttlSeconds) : null;
        $this->lease = ['key' => $key, 'token' => $token];
        $this->leaseTtl = $ttlSeconds;
        $released = false;
        self::$held[$key][$token] = ['answering' => null];

        return function () use ($store, $key, $token, $previous, $previousMerge, $previousLease, $previousTtl, &$released): void {
            if ($released) {
                return;
            }
            $released = true;
            $this->writeFence = $previous;
            $this->mergeFence = $previousMerge;
            $this->lease = $previousLease;
            $this->leaseTtl = $previousTtl;
            $this->cachedState = null;
            self::forgetHeld($key, $token);
            try {
                RunLeases::release($key, $token);
            } finally {
                $store->releaseFencedLock($key, $token);
            }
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
        // Taken BEFORE the store's lock, so the run lease never outlasts it.
        $until = RunLeases::nowMs() + $ttlSeconds * 1000;

        return $store->withFencedLock($this->key(), function (Closure $owned, string $token) use ($callback, $store, $until, $ttlSeconds): mixed {
            $key = $this->key();
            RunLeases::take($key, $token, $until);
            $this->cachedState = null;
            $previous = $this->writeFence;
            $previousMerge = $this->mergeFence;
            $previousLease = $this->lease;
            $previousTtl = $this->leaseTtl;
            $this->writeFence = fn (array $state): bool => $store->putIfOwned($key, $token, $state, $this->ttlSeconds);
            $this->mergeFence = $store instanceof MergesOwnedState
                ? fn (Closure $change): ?array => $store->mergeIfOwned($key, $token, $change, $this->ttlSeconds) : null;
            $this->lease = ['key' => $key, 'token' => $token];
            $this->leaseTtl = $ttlSeconds;
            self::$held[$key][$token] = ['answering' => null];
            try {
                $owned();

                return $callback($this);
            } finally {
                $this->writeFence = $previous;
                $this->mergeFence = $previousMerge;
                $this->lease = $previousLease;
                $this->leaseTtl = $previousTtl;
                $this->cachedState = null;
                self::forgetHeld($key, $token);
                RunLeases::release($key, $token);
            }
        }, $ttlSeconds, $waitSeconds);
    }

    /**
     * The run lease of the fenced lock held here, or null when none is held
     * (G-472, W2b): the runtime hands it to each of its thread writes, which
     * check it inside their own transaction ({@see RunLeases::assertHeld()}).
     * Reading it writes nothing, and the session state is never written back
     * to check a lease (W2a).
     *
     * @internal Called by the runtime before each of its own thread writes.
     *
     * @return array{key: string, token: string}|null
     */
    public function runLease(): ?array
    {
        return $this->lease;
    }

    /**
     * Extend the held run lease, and the store's lock with it, by the TTL it
     * was taken with: at each model step and tool call of a run, so a turn of
     * many steps outlasts one TTL while a single call longer than it loses
     * the session. Only while this lease still holds, unexpired; otherwise
     * SessionLockLost, with nothing extended. A store that cannot extend its
     * lock renews neither: the lease is still checked, and the run keeps the
     * TTL it began with.
     *
     * @internal Called by the runtime at a run's step and call boundaries.
     *
     * @throws SessionLockLost
     */
    public function renewRunLease(): void
    {
        $lease = $this->lease;
        if ($lease === null || $this->leaseTtl < 1) {
            return;
        }
        $store = $this->ephemeral;
        if (! $store instanceof RenewsFencedLock || ($store instanceof IndexedSessionStore && ! $store->supportsLockRenewal())) {
            // Checked, never extended: the run keeps lock_ttl from its start,
            // and the first step or call past it fails closed.
            if (! RunLeases::held($lease)) {
                throw SessionLockLost::afterRejectedWrite($lease['key']);
            }

            return;
        }
        RunLeases::renew($lease, $this->leaseTtl);
        if (! $store->renewFencedLock($lease['key'], $lease['token'], $this->leaseTtl)) {
            throw SessionLockLost::afterRejectedWrite($lease['key']);
        }
        // And the run record's owner lease (G-391.5), which the reaper reads:
        // a run that keeps renewing never looks expired to it. Written through
        // the lock's own fence, so a run that lost the session writes nothing;
        // only a running run's lease moves, and only later.
        $owners = app(RunOwners::class);
        if ($owners->enabled()) {
            $until = $owners->leaseUntil($this->leaseTtl);
            $this->changing(fn (): self => $this->apply(static function (array $state) use ($until): array {
                $run = $state['run'] ?? null;
                $owner = is_array($run) && ($run['status'] ?? null) === 'running' ? ($run['owner'] ?? null) : null;
                if (! is_array($owner) || ! is_int($owner['lease_until'] ?? null) || $owner['lease_until'] >= $until) {
                    return $state;
                }
                $state['run']['owner']['lease_until'] = $until;

                return $state;
            }));
        }
    }

    /**
     * A durable write made on the run's behalf, fenced by its lease as the
     * thread rows are ({@see DurableFence}). Outside a run: the host's own.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    private function fencedDurable(string $storeKey, Closure $write): mixed
    {
        return app(DurableFence::class)->write($this->lease, $storeKey, $write);
    }

    /**
     * The session locks this process holds, by session key and lock token,
     * with the step position the run holding each one is answering. One
     * process can hold two for a session, when the lease of the first lapsed:
     * each ends alone, in any order, and the newest one held is read.
     *
     * @var array<string, non-empty-array<string, array{answering: ?int, readUpTo?: ?int, run?: ?string, provider?: string, running?: array<string, true>}>>
     */
    private static array $held = [];

    /** The lock with `$token` is no longer held; any other for `$key` stays. */
    private static function forgetHeld(string $key, string $token): void
    {
        $left = self::$held[$key] ?? [];
        unset($left[$token]);
        if ($left === []) {
            unset(self::$held[$key]);
        } else {
            self::$held[$key] = $left;
        }
    }

    /**
     * What is known of the newest lock held for `$key`; empty when none is.
     *
     * @return array{answering?: ?int, readUpTo?: ?int, run?: ?string, provider?: string, running?: array<string, true>}
     */
    private static function held(string $key): array
    {
        $locks = self::$held[$key] ?? [];

        return $locks === [] ? [] : $locks[array_key_last($locks)];
    }

    /** @internal Whether THIS process holds the session lock for `$key`. */
    public static function holdsLock(string $key): bool
    {
        return isset(self::$held[$key]);
    }

    /** @internal The step position the run holding `$key` is answering, if any. */
    public static function answering(string $key): ?int
    {
        return self::held($key)['answering'] ?? null;
    }

    /** @internal The provider the run holding `$key` sends to, once it is known. */
    public static function sendingTo(string $key): ?string
    {
        return self::held($key)['provider'] ?? null;
    }

    /** @internal Record the provider the run holding `$key` sends to: its mode or its start can name another than the session. */
    public static function rememberProvider(string $key, string $provider): void
    {
        if (isset(self::$held[$key])) {
            self::$held[$key][array_key_last(self::$held[$key])]['provider'] = $provider;
        }
    }

    /** @internal Record the step the run holding `$key` is answering. */
    public static function rememberAnswering(string $key, ?int $position): void
    {
        if (isset(self::$held[$key])) {
            self::$held[$key][array_key_last(self::$held[$key])]['answering'] = $position;
        }
    }

    /** @internal The newest stored position when the run holding `$key` read the conversation. */
    public static function readUpTo(string $key): ?int
    {
        return self::held($key)['readUpTo'] ?? null;
    }

    /** @internal Record the newest stored position when the run `$runId` holding `$key` read the conversation. */
    public static function rememberReadUpTo(string $key, ?int $position, ?string $runId = null): void
    {
        if (isset(self::$held[$key])) {
            self::$held[$key][array_key_last(self::$held[$key])]['readUpTo'] = $position;
            self::$held[$key][array_key_last(self::$held[$key])]['run'] = $runId;
        }
    }

    /**
     * @internal The pairing keys (see Thread::pairingKey()) of the calls running in the run holding `$key`.
     *
     * @return array<string, true>
     */
    public static function runningCalls(string $key): array
    {
        return self::held($key)['running'] ?? [];
    }

    /**
     * @internal Record the calls running in the run holding `$key`.
     *
     * @param  array<string, true>  $calls
     */
    public static function rememberRunningCalls(string $key, array $calls): void
    {
        if (isset(self::$held[$key])) {
            self::$held[$key][array_key_last(self::$held[$key])]['running'] = $calls;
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
        $before = array_map(static fn (array $locks): array => $locks[array_key_last($locks)]['running'] ?? [], self::$held);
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
        return self::held($key)['run'] ?? null;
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
     *
     * The record of a run that still works, or waits for a tool, stays without
     * its mode and model until the run ends: {@see self::cancel()} finds the
     * run by it. The next forget() after that drops it.
     */
    public function forget(): self
    {
        $this->cachedState = null;
        $this->changing(function (): void {
            $this->durable->put($this->key().':mode', ['mode' => null, 'forgotten' => true]);
            $kept = $this->runToKeep($this->storedState());
            if ($kept === []) {
                $this->ephemeral->forget($this->ephemeralKey());
            } else {
                $this->ephemeral->put($this->ephemeralKey(), $kept, $this->ttlSeconds);
            }
            // Pre-runtime releases stored ephemeral state at the unsuffixed key.
            // One that ends in ":mode" holds the mode of another session.
            if (! str_ends_with($this->key(), ':mode')) {
                $this->ephemeral->forget($this->key());
            }
        });

        return $this;
    }

    /**
     * What forget() keeps of `$state`: the run that has not ended, and the ids
     * of the runs before it. A run that waits for a person is found by the
     * thread, so nothing of it is kept.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function runToKeep(array $state): array
    {
        $run = is_array($state['run'] ?? null) ? $state['run'] : [];
        $current = $this->currentRun($run === [] ? null : $run) ?? [];
        $pending = $this->pendingToolRecord();
        if (! in_array($current['status'] ?? null, ['running', 'awaiting_tool'], true)
            && ($pending === null || ($pending['run_id'] ?? null) !== ($current['id'] ?? '') || ($pending['held'] ?? []) === [])) {
            return [];
        }
        $forgotten = ['mode' => true, 'provider' => true, 'model' => true];
        if (is_array($run['prior'] ?? null)) {
            $run['prior'] = array_diff_key($run['prior'], $forgotten);
        }

        return ['run' => array_diff_key($run, $forgotten), ...array_intersect_key($state, ['run_history' => true])];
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
        return $this->apply(static fn (array $state): array => [...$state, ...$fields]);
    }

    /**
     * Apply `$change` to the short-lived state AS STORED and write it, in one
     * store write: under a fenced lock in the store's own write step where the
     * store can ({@see MergesOwnedState}), else to a fresh read. A field
     * another worker wrote since this run read the state is kept. Only inside
     * changing().
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $change  pure: it may be applied more than once
     */
    private function apply(Closure $change): self
    {
        if ($this->mergeFence === null) {
            return $this->putState($change($this->storedState()));
        }
        $state = ($this->mergeFence)(fn (?array $current): array => $change($current ?? $this->storedState()));
        if ($state === null) {
            $this->cachedState = null;
            throw SessionLockLost::afterRejectedWrite($this->key());
        }
        $this->cachedState = $state;

        return $this;
    }

    /** @param array<string, mixed> $state the whole ephemeral state, written in one store write */
    private function putState(array $state): self
    {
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
        $this->runToFinish($id);
        // Under the cancel lock (G-285): a cancel that set the flag before
        // this point ends the run cancelled, even when its last step had
        // already finished, so a cancel that returned `ok` is never followed
        // by a run that reads `completed`.
        $this->underCancelLock(fn () => $this->writeRunEnd($id, $status, $details));

        return $this->afterRunEnd($id);
    }

    /**
     * The run as stored, the one being finished: a runner start's
     * provisional run is still this run.
     *
     * @return array<string, mixed>
     */
    private function runToFinish(string $id): array
    {
        $stored = $this->storedRun();
        $run = $stored === null ? null : $this->withCancel($stored);
        if (! is_array($run) || ($run['id'] ?? null) !== $id) {
            throw new \LogicException('Harness run state changed while the run was active.');
        }

        return $run;
    }

    /**
     * Write a run's end. The CALLER holds the cancel lock: finishRun() takes
     * it for this alone, closeCancelledAwaiting() for this and its claim
     * together, so neither takes it twice.
     *
     * @param  array<string, mixed>  $details
     */
    private function writeRunEnd(string $id, string $status, array $details): void
    {
        if ($status !== 'cancelled' && $this->cancelRequestedFor($id)) {
            $details = ['failure' => 'cancelled', 'ended_as' => $status];
            $status = 'cancelled';
        }
        $finishedAt = now()->toIso8601String();
        // Built from the run AS STORED at the write, never from a copy read
        // earlier: a field written meanwhile is kept. After forget() nothing
        // is stored of it, and its mode is not brought back.
        $this->changing(fn (): self => $this->apply(function (array $state) use ($id, $details, $status, $finishedAt): array {
            $stored = is_array($state['run'] ?? null) ? $state['run'] : ['id' => $id];
            // A newer run's record stands. Inside a turn it is offered to the
            // store unchanged, which refuses it when the lock was lost.
            if (($stored['id'] ?? null) === $id) {
                $state['run'] = [...$this->withCancel($stored), ...$details, 'status' => $status, 'finished_at' => $finishedAt];
            }

            return $state;
        }));
    }

    /** What follows a run's end, outside the cancel lock. */
    private function afterRunEnd(string $id): self
    {
        // No longer a candidate for the reaper (G-391.5).
        if (app(RunOwners::class)->enabled()) {
            RunIndex::remove($this->runIndexStore(), $this->key(), $id);
        }

        // G-360: when the run is over, the plan reads the thread it left:
        // the approvals the run staged, and the ones a new message ended.
        app(Plans::class)->afterTurn($this);
        // A root run that holds part of a run tree's budget settles it.
        app(RunTrees::class)->finished($this, $id);

        return $this;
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
