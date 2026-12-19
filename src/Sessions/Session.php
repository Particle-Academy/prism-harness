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
use Prism\Harness\Contracts\RenewsFencedLock;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Enums\InjectOutcome;
use Prism\Harness\Events\RunCancelled;
use Prism\Harness\Events\RunCancelRequested;
use Prism\Harness\Events\RunStepped;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\PlansDisabled;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Flow\FlowToolset;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\Participants\ParticipantRef;
use Prism\Harness\Plans\PlanHandle;
use Prism\Harness\Plans\Plans;
use Prism\Harness\Runs\RunIndex;
use Prism\Harness\Runs\RunOwners;
use Prism\Harness\Runs\RunReaper;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\StructuredAgentResponse;
use Prism\Harness\Subagents\ChildBinding;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Support\BlankTurns;
use Prism\Harness\Support\ClassLabel;
use Prism\Harness\Support\DecisionRecording;
use Prism\Harness\Support\DurableFence;
use Prism\Harness\Support\HostValues;
use Prism\Harness\Support\InjectedInput;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\RunLeases;
use Prism\Harness\Support\StepDeadline;
use Prism\Harness\Support\ThreadReads;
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
 *  - mode and model are **ephemeral**. Lose them and the next request falls
 *    back to a default, which is a shrug.
 *  - the thread is **durable**, and lives in the database as Eloquent rows.
 */
class Session
{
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

    /** Set while decide() records: the decision is written by the run start that follows. */
    private bool $decisionsWaitForStart = false;

    /**
     * A person's decision, checked and not yet written, waiting for the run
     * start in the same held lock: the lease it was checked under, the slot
     * as read when the run it replaces was accounted for, and its write.
     *
     * @var array{token: string, read: list<mixed>|null, write: Closure(array<string, mixed>): void}|null
     */
    private ?array $decisionWrite = null;

    private bool $resolutionOnly = false;

    private ?string $resolvedMode = null;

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

    public function mode(): ?string
    {
        if ($this->resolvedMode !== null) {
            return $this->resolvedMode;
        }

        return $this->modeIn($this->state());
    }

    /**
     * The mode a state holds, read as {@see self::mode()} reads it.
     *
     * @param  array<string, mixed>  $state
     */
    private function modeIn(array $state): ?string
    {
        $mode = $state['mode'] ?? null;
        if (array_key_exists(self::MODE_MARK, $state)) {
            // Written by a runner start (G-387): its mode only once that
            // start's task row exists; until then the mode before it. A mark
            // this runtime could not have written reads as no mode.
            $mark = $state[self::MODE_MARK];
            $run = is_array($mark) ? ($mark['run'] ?? null) : null;
            if (! is_string($run) || ! self::isRunId($run)) {
                return null;
            }
            if (! $this->ownsStart($run) && ! $this->taskRowExists($run)) {
                $mode = $mark['prior'] ?? null;
            }
        }

        return is_string($mode) ? $mode : null;
    }

    public function usingMode(string $mode): self
    {
        // The host's own choice: no runner start's mark stands over it.
        return $this->changeState(static function (array $state) use ($mode): array {
            unset($state[self::MODE_MARK]);
            $state['mode'] = $mode;

            return $state;
        });
    }

    /** The mark beside a mode a runner start wrote (G-387). */
    private const MODE_MARK = 'mode_provisional';

    /**
     * The reason a decision for a step whose call ids repeat is recorded as.
     */
    public const REPEATED_CALL_ID_REASON = 'Tool call was not run because another call in this step has the same id';

    /**
     * The outcome of a call a person approved on a paused step with no offer
     * record the harness can verify, in a batch that denies another call of
     * it: such a step can only be denied, so the approval is recorded as a
     * denial, by policy, and the call never runs.
     */
    public const UNVERIFIABLE_OFFER_REASON = 'Tool call was not run because its step has no offer record the harness can verify';

    /**
     * The mode a runner start's commit (b) writes (G-387): PROVISIONAL like
     * the rest of (b), read as the mode before it until the start's task row
     * exists ({@see self::mode()}).
     *
     * @internal Written by the runtime when the subagent runner starts a child run.
     */
    public function usingProvisionalMode(string $mode, string $runId): self
    {
        $this->assertWritableResolution();

        // The mode before it, read from the state the write applies to: a
        // mode another worker set before this write is the one kept.
        return $this->changeState(function (array $state) use ($mode, $runId): array {
            $prior = $this->resolvedMode ?? $this->modeIn($state);
            $state['mode'] = $mode;
            $state[self::MODE_MARK] = ['run' => $runId, 'prior' => $prior];

            return $state;
        });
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
        if ($saved === null) {
            return null;
        }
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
     * @param  array{tree: array{session: string, run: string}|null, plan_ledger: array{session: string, plan: string}|null}|null  $confirmedRefs  the refs a provisional record reads as until it is confirmed
     */
    public function rememberChildBinding(ChildBinding $binding, int $depth, ?array $planLedger = null, ?array $tree = null, ?int $stepCeiling = null, ?string $delegation = null, ?string $provisional = null, ?array $confirmedRefs = null): self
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
     * then the same for the mark a runner start keeps beside it.
     *
     * @internal
     *
     * @return array{0: bool, 1: mixed, 2: bool, 3: mixed}
     */
    public function modeSlot(): array
    {
        $state = $this->state();

        return [array_key_exists('mode', $state), $state['mode'] ?? null,
            array_key_exists(self::MODE_MARK, $state), $state[self::MODE_MARK] ?? null];
    }

    /**
     * Put the mode slot back as {@see self::modeSlot()} read it, absent
     * included, in one write, and only while the slot is still the one the
     * runner start `$runId` wrote with `$mode`: checked against the state the
     * write applies to, so a mode another worker set meanwhile is kept.
     *
     * @internal
     *
     * @param  array{0: bool, 1: mixed, 2: bool, 3: mixed}  $slot
     */
    public function restoreModeSlot(array $slot, string $mode, string $runId): void
    {
        $this->changeState(static function (array $state) use ($slot, $mode, $runId): array {
            $mark = $state[self::MODE_MARK] ?? null;
            if (($state['mode'] ?? null) !== $mode || ! is_array($mark) || ($mark['run'] ?? null) !== $runId) {
                return $state;
            }
            unset($state['mode'], $state[self::MODE_MARK]);
            if ($slot[0]) {
                $state['mode'] = $slot[1];
            }
            if ($slot[2]) {
                $state[self::MODE_MARK] = $slot[3];
            }

            return $state;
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
        $saved = $this->durable->get($this->childKey())['child_binding'] ?? null;
        // A binding saved before it had a key of its own.
        $saved ??= ($this->durable->get($this->durableKey()) ?? [])['child_binding'] ?? null;
        if (! is_array($saved)) {
            return [null, false];
        }
        if (array_key_exists('provisional', $saved)) {
            $run = $saved['provisional'];
            if (! is_string($run) || ! self::isRunId($run) || (! $this->ownsStart($run) && ! $this->taskRowExists($run))) {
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
        $durable = $this->durable->get($this->durableKey()) ?? [];
        $capabilities = is_array($durable['capabilities'] ?? null) ? $durable['capabilities'] : [];
        $capabilities[$name] = $state;
        $durable['capabilities'] = $capabilities;
        $this->durable->put($this->durableKey(), $durable);

        return $this;
    }

    public function forgetCapability(string $name): self
    {
        $this->assertWritableResolution();
        $durable = $this->durable->get($this->durableKey()) ?? [];
        $capabilities = is_array($durable['capabilities'] ?? null) ? $durable['capabilities'] : [];
        unset($capabilities[$name]);
        $durable['capabilities'] = $capabilities;
        $this->durable->put($this->durableKey(), $durable);

        return $this;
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
     */
    public function approve(ToolApprovalRequest|string $approval, bool $approved = true, ?string $reason = null, ?RunContext $context = null): AgentResponse
    {
        if (! $this->runtime instanceof AgentRuntime) {
            throw new \LogicException('This Harness session has no agent runtime.');
        }

        // A request is read as the plain value it is stored as; one whose
        // serialised form differs is refused before anything happens.
        $id = $approval instanceof ToolApprovalRequest ? HostValues::request($approval)->approvalId : $approval;

        return $this->decide([new ToolApprovalResponse($id, $approved, $reason)], $context);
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
     * Every decision must name an approval this session is waiting on. An id
     * the run never issued, or one already answered, throws
     * ApprovalNotPending before any provider call or write (G-354).
     *
     * Throws SessionLocked, having recorded nothing, while another request
     * holds the session; the same decision can then be sent again.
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

        // Checked and written INSIDE the session's fenced lock, which the
        // resumed run then keeps: a session another request holds refuses with
        // SessionLocked having written nothing, and two racing decisions for
        // one approval cannot both pass the pending check.
        //
        // Resumed with an EMPTY prompt: the conversation already contains the
        // request, the decisions, and everything before them. A new prompt here
        // would be a second instruction competing with the one the tool call
        // came from.
        return $this->runtime->resumeDecided($this, function () use ($decisions, $context): void {
            $this->recordDecisionsAtStart($decisions, $context);
        }, $context);
    }

    /**
     * Answer pending approvals and continue the run AS IT HAPPENS (G-284).
     *
     * The same decisions as {@see self::decide()}, written to the thread by the
     * same code, WHEN THE STREAM STARTS: on its first iteration, once the
     * session lock is held and before any tool runs or any provider is called.
     * Recording at call time instead would write into a session another
     * request may be running, and would leave a lock held by a stream nobody
     * iterates. A stream that is never iterated records nothing; one dropped
     * after it started has recorded every decision, and streaming the same
     * decision again is refused, since that approval is no longer pending.
     *
     * Throws ApprovalNotPending, having recorded and sent nothing, for an id
     * the run never issued or one already answered (G-354).
     *
     * Throws SessionLocked, having recorded nothing, while another request
     * holds the session.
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

        return $this->runtime->streamDecisionSteps($this, $decisions, function () use ($decisions, $context): array {
            // Inside the held lock: the run state read here is the one the
            // lock protects, and the decisions are durable before anything runs.
            $parked = $this->run();
            $parkedId = is_array($parked) && ($parked['status'] ?? null) !== 'running' && is_string($parked['id'] ?? null)
                ? $parked['id'] : null;
            $lastSeq = $parkedId !== null && is_int($parked['last_seq'] ?? null) ? $parked['last_seq'] : 0;

            $recorded = $this->recordDecisions($decisions, $context);

            return [$parkedId, $lastSeq, $recorded];
        }, $context);
    }

    /**
     * Check `$decisions` now and write them with the run start that follows,
     * in the same held lock: the slot is read, and replaced, before the
     * decision is written, and a start refused before its slot is replaced
     * writes no decision at all.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @return list<ToolApprovalResponse> the decisions as they will be recorded
     */
    private function recordDecisionsAtStart(array $decisions, ?RunContext $context): array
    {
        $this->decisionsWaitForStart = true;
        try {
            return $this->recordDecisions($decisions, $context);
        } finally {
            $this->decisionsWaitForStart = false;
        }
    }

    /**
     * Where decisions are made durable, for every path that takes them.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @return list<ToolApprovalResponse> the decisions as recorded
     */
    protected function recordDecisions(array $decisions, ?RunContext $context = null): array
    {
        // A subclass may call this directly: the same plain values.
        $decisions = HostValues::decisions($decisions);
        // The paused step every judgement below is made on, read first: the
        // write stores the decisions only while it is still the paused step.
        $judged = $this->thread()->pausedStepIdentity();
        // BEFORE anything is written or emitted, and so before any provider
        // call: a decision answers a question the run asked (G-354).
        $this->assertDecisionsPending($decisions);
        $decisions = $this->deniedWhenCallIdsRepeat($decisions);
        $decisions = $this->deniedWhenOfferUnverifiable($decisions, $policyDenied);
        // A decision the resuming turn could not act on at all (a lost child
        // binding, a cancelled or spent context) is refused here, with
        // nothing recorded, rather than consumed by a resume that refuses.
        $this->runtime?->assertDecisionsActionable($this, $context,
            array_filter($decisions, static fn (ToolApprovalResponse $decision): bool => $decision->approved) === []);
        // A decision a spent shared plan budget could not run is refused
        // here, with nothing recorded, rather than consumed by a resume that
        // is then refused (G-366).
        app(Plans::class)->assertDecisionsFunded($this, array_map(
            static fn (ToolApprovalResponse $decision): string => $decision->approvalId, $decisions), $context);
        app(RunTrees::class)->assertDecisionsFunded($this, $context);
        // The run the resume replaces is accounted for first, as beginRun()
        // does: when it cannot be, the decision is refused with nothing recorded.
        $read = $this->confirmReplacedRunEnded(null);

        // Announced only once written (G-472): see AgentRuntime::recordToolDecisions().
        $announce = $this->runtime?->recordToolDecisions($this, $decisions, $policyDenied);
        $row = [new ToolResultMessage(toolApprovalResponses: $decisions)];
        $runId = $this->run()['id'] ?? null;
        $lease = $this->runLease();
        $write = function (?array $begun) use ($row, $runId, $lease, $announce, $judged): void {
            // Under the run lease the resumer holds (when there is one), and
            // bound to the step judged above: both checked inside the write's
            // transaction, under the thread row lock, so a resumer whose lease
            // lapsed after the pending check, or a paused step that is no
            // longer the one judged, writes no decision and announces none.
            // Written by a run start, it is written only while the slot still
            // holds the run that start wrote, checked in the same transaction.
            $thread = $this->thread();
            $record = fn () => $thread->recordUnderLease($row, $runId, $lease, $judged, $begun === null ? null : function () use ($begun): void {
                $this->cachedState = null;
                if (self::slotVersion($this->storedRun()) !== self::slotVersion($begun)) {
                    throw RunNotPermitted::priorRunUnconfirmed();
                }
            });
            // Stored as the harness's own decision row: only decisions
            // recorded here authorize a call to run, on every step.
            /** @var Closure(): mixed $during */
            $during = Closure::bind(static fn (): mixed => DecisionRecording::during(Thread::decisionKey($thread), $record), null, DecisionRecording::class);
            $during();
            if ($announce !== null) {
                $announce();
            }

            // A plan held on one of these approvals reads the decision from the
            // thread, before the run resumes.
            app(Plans::class)->decided($this);
        };
        if ($this->decisionsWaitForStart && $lease !== null) {
            // Written by the run start that follows in this held lock, once
            // it has replaced the slot it read: a start refused before that
            // leaves nothing recorded.
            $this->decisionWrite = ['token' => $lease['token'], 'read' => self::slotVersion($read), 'write' => $write];

            return $decisions;
        }
        $write(null);

        return $decisions;
    }

    /**
     * The decision waiting for this run start, cleared as it is taken: only
     * one checked under the lease held now.
     *
     * @return array{token: string, read: list<mixed>|null, write: Closure(array<string, mixed>): void}|null
     */
    private function takeDecisionWrite(): ?array
    {
        $waiting = $this->decisionWrite;
        $this->decisionWrite = null;
        if ($waiting === null || $this->lease === null || $waiting['token'] !== $this->lease['token']) {
            return null;
        }

        return $waiting;
    }

    /**
     * Every decision for a step whose call ids repeat, as a denial.
     *
     * A decision reaches a call through the call id its request names, and a
     * provider can give two calls in one step the same id. Such a step is
     * denied whatever was decided, so no gated call in it runs and the
     * recorded decisions say so.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @return list<ToolApprovalResponse>
     */
    protected function deniedWhenCallIdsRepeat(array $decisions): array
    {
        if (! $this->thread()->pausedStepRepeatsCallIds()) {
            return $decisions;
        }

        return array_map(
            static fn (ToolApprovalResponse $decision): ToolApprovalResponse => new ToolApprovalResponse($decision->approvalId, false, self::REPEATED_CALL_ID_REASON),
            $decisions,
        );
    }

    /**
     * A paused step with no offer record the harness can verify (a host
     * step, or one an earlier version parked) can only be denied. In a
     * batch with a denial in it, each approval is recorded as denied, so the
     * step can never be resumed into an approval, and so is every approval
     * recorded earlier whose call never started; the resume then answers
     * every open call of the step, in one write, and runs none
     * ({@see AgentRuntime}). A batch with no denial is returned unchanged;
     * the runtime refuses it (offer_probe_required) before anything is
     * recorded.
     *
     * A step whose offer record changed since it parked is handled the same
     * way, but only for a batch of denials: each approval recorded earlier
     * whose call never started is denied in the same write. A batch with an
     * approval in it is returned unchanged, and the runtime refuses the whole
     * batch before anything is recorded.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @param  list<string>|null  $policy
     *
     * @param-out list<string> $policy the approval ids recorded as denied here, not by their person
     *
     * @return list<ToolApprovalResponse>
     */
    protected function deniedWhenOfferUnverifiable(array $decisions, ?array &$policy = null): array
    {
        $policy = [];
        $denies = array_filter($decisions, static fn (ToolApprovalResponse $decision): bool => ! $decision->approved) !== [];
        if (! $denies) {
            return $decisions;
        }
        $scope = $this->thread()->approvalToolScope();
        if ($scope === null) {
            return $decisions;
        }
        if ($scope['trusted'] && (! $this->pausedOfferChanged()
            || array_filter($decisions, static fn (ToolApprovalResponse $decision): bool => $decision->approved) !== [])) {
            return $decisions;
        }
        foreach ($decisions as $decision) {
            if ($decision->approved) {
                $policy[] = $decision->approvalId;
            }
        }
        $decisions = array_map(static fn (ToolApprovalResponse $decision): ToolApprovalResponse => $decision->approved
            ? new ToolApprovalResponse($decision->approvalId, false, self::UNVERIFIABLE_OFFER_REASON) : $decision, $decisions);
        // An approval recorded earlier (by an earlier version) whose call
        // never started is denied in the same write, so the step is closed
        // whole and its resume is never refused after this write.
        $named = array_fill_keys(array_map(static fn (ToolApprovalResponse $decision): string => $decision->approvalId, $decisions), true);
        foreach ($this->thread()->approvedIdsAwaitingRun() as $approvalId) {
            if (! isset($named[$approvalId])) {
                $policy[] = $approvalId;
                $decisions[] = new ToolApprovalResponse($approvalId, false, self::UNVERIFIABLE_OFFER_REASON);
            }
        }

        return $decisions;
    }

    /**
     * Refuse every decision unless each names an approval this session is
     * waiting on, once (G-354).
     *
     * An id the run never issued, or one already answered, is not an answer to
     * anything. Accepted, it closed a pending call as unanswered, so a bogus
     * decision cancelled the person's real one; with nothing pending, it
     * started a model turn with no new user message, in which an ungated tool
     * could run. The whole batch is refused, with nothing recorded, when any
     * one of its decisions does not name a pending approval.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     *
     * @throws ApprovalNotPending
     */
    protected function assertDecisionsPending(array $decisions): void
    {
        $thread = $this->thread();
        $pending = array_fill_keys($thread->pendingApprovalIds(), true);
        // A DENIAL may still revoke an approval no run has acted on yet (G-401,
        // decided: DENIAL WINS): its call has no outcome and was never
        // started. A later APPROVAL never stands over any decision.
        $revocable = array_fill_keys($thread->approvedIdsAwaitingRun(), true);
        foreach ($decisions as $decision) {
            if (! isset($pending[$decision->approvalId]) && ! (! $decision->approved && isset($revocable[$decision->approvalId]))) {
                throw ApprovalNotPending::forId($decision->approvalId);
            }
            // Settled-cancelled, never pending: a cancelled run never resumes (G-285).
            $runId = $thread->approvalRunId($decision->approvalId);
            if ($runId !== null && $this->cancelRequestedFor($runId)) {
                throw ApprovalNotPending::cancelled($decision->approvalId);
            }
            // Answered once: the same id again in this batch is a repeat.
            unset($pending[$decision->approvalId]);
        }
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

    /**
     * @param  array{tree: array{session: string, run: string}|'host'|'none', depth: int}|null  $tree  the run tree the run belongs to, as it began (G-381)
     */
    public function beginRun(string $id, string $mode, string $provider, string $model, ?string $parentRunId = null, ?string $rootRunId = null, ?string $turnId = null, ?array $tree = null, bool $provisional = false, ?int $leaseSeconds = null): self
    {
        // A decision this start writes is taken first: whatever refuses the
        // start below leaves it unwritten.
        $decided = $this->takeDecisionWrite();
        // No run starts on a schema without the trust column (G-387 round
        // 17): before it writes, reads or runs anything.
        if (! ThreadMessage::hasTrustColumn($this->thread()->getConnectionName())) {
            throw RunNotPermitted::notMigrated();
        }
        // A run id a step the runtime wrote already names is never begun
        // again, so its record never comes back without the marks
        // that keep that step's approvals from running twice. The one
        // exception is a stream resume continuing the stopped run the slot
        // holds, under that run's own id, when it did not fail.
        if ($this->thread()->namesRun($id) && ! $this->continuesStoppedSlotRun($id)) {
            throw RunNotPermitted::runIdTaken();
        }
        $history = is_array($this->state()['run_history'] ?? null) ? array_values(array_filter($this->state()['run_history'], 'is_string')) : [];
        $history = array_slice(array_values(array_unique([...$history, $id])), -self::RUN_HISTORY);
        // The run tree the run belongs to, kept DURABLY by run id: a cancel
        // marks it and a cancel check reads it, from any process and after
        // the ephemeral half has expired, for as long as the run id is one
        // this session remembers.
        $membership = ['tree' => $tree['tree'] ?? 'none', 'depth' => $tree['depth'] ?? 0];
        // The run this one continues: the run the slot held, when that
        // run had stopped. Read when an approval's run has no record left.
        $prior = $this->storedRun();
        $continues = is_array($prior) && ($prior['status'] ?? null) !== 'running' && is_string($prior['id'] ?? null)
            && $prior['id'] !== $id ? $prior['id'] : null;
        // The run the slot holds is accounted for before the slot is
        // replaced: one that ended failed, or one that never ended and holds
        // no live lease, is marked failed in its durable record, and the
        // mark is read back. Otherwise this run does not start.
        $read = $this->confirmReplacedRunEnded($id);
        // A decision is written only by a start that replaces the slot the
        // decision was checked against.
        if ($decided !== null && self::slotVersion($read) !== $decided['read']) {
            throw RunNotPermitted::priorRunUnconfirmed();
        }
        $priorHistory = $this->state()['run_history'] ?? null;
        $this->rememberRunTree($id, $membership, $continues);
        // Who owns the run, and until when (G-391.5): read by the run reaper,
        // written only here, under the session's fenced lock.
        $owners = app(RunOwners::class);
        $owner = $owners->owner($leaseSeconds ?? (int) config('prism-harness.agent.lock_ttl', 300));

        $values = [
            'run' => [
                'id' => $id, 'status' => 'running', 'mode' => $mode, 'owner' => $owner->toArray(),
                'provider' => $provider, 'model' => $model, 'started_at' => now()->toIso8601String(),
                // The run's tags, so a cancel from another process carries them.
                'parent_run_id' => $parentRunId, 'root_run_id' => $rootRunId, 'turn_id' => $turnId,
                // The run tree it belongs to, as it began (G-381).
                'tree' => $membership['tree'], 'depth' => $membership['depth'],
                // A runner start (G-387): the current run only once its task
                // row exists; the run it replaces is kept beside it.
                ...($provisional ? ['provisional' => true, 'prior' => $this->priorRun()] : []),
            ],
            'run_history' => $history,
        ];
        // The slot is replaced only while it still holds the run it was read
        // holding when the run it replaces was accounted for: checked on the
        // state as stored, in the write itself. Otherwise this run does not
        // start, and the slot is left as it is.
        $this->changeState(static function (array $state) use ($values, $read): array {
            $stored = is_array($state['run'] ?? null) ? $state['run'] : null;
            if (self::slotVersion($stored) !== self::slotVersion($read)) {
                throw RunNotPermitted::priorRunUnconfirmed();
            }
            foreach ($values as $key => $value) {
                $state[$key] = $value;
            }

            return $state;
        });
        // The decision this start resumes, written only now that the slot
        // holds this run, and only while it still does. When it cannot be
        // written, the slot is put back as it was read and this run does
        // not start.
        if ($decided !== null) {
            try {
                ($decided['write'])($values['run']);
            } catch (\Throwable $failure) {
                $this->restoreReplacedSlot($values['run'], $read, $priorHistory);

                throw $failure;
            }
        }
        // A candidate for the reaper, only on an installation that reaps.
        if ($owners->enabled()) {
            RunIndex::add($this->runIndexStore(), $this->key(), $id, $this->threadIdForIndex(), $this->agent());
        }

        return $this;
    }

    /**
     * Put the slot back as it was read, while it still holds run `$begun` as
     * written: a run start whose decision could not be written. A slot
     * another writer has replaced since is left as it is.
     *
     * @param  array<string, mixed>  $begun
     * @param  array<string, mixed>|null  $read
     */
    private function restoreReplacedSlot(array $begun, ?array $read, mixed $history): void
    {
        try {
            $this->changeState(static function (array $state) use ($begun, $read, $history): array {
                $stored = is_array($state['run'] ?? null) ? $state['run'] : null;
                if (self::slotVersion($stored) !== self::slotVersion($begun)) {
                    return $state;
                }
                if ($read === null) {
                    unset($state['run']);
                } else {
                    $state['run'] = $read;
                }
                if ($history === null) {
                    unset($state['run_history']);
                } else {
                    $state['run_history'] = $history;
                }

                return $state;
            });
        } catch (\Throwable $failure) {
            report(new \RuntimeException('A run start whose decision was not written could not put the slot back: '.ClassLabel::of($failure).'.'));
        }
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
     * Confirm the run the slot holds, about to be replaced by run `$id`
     * (null: by a run not yet named), can never act again: when it ended
     * failed, or never ended and holds no live lease (this session's fenced
     * lock is held, and the slot is proved still to hold it running), its
     * durable record carries the failed mark, written here when missing and
     * then read back from the store. A run parked on a person whose end was
     * recorded is not touched: its decision still runs it.
     *
     * @return array<string, mixed>|null the slot as read, which a replace of it must still find
     *
     * @throws RunNotPermitted when the mark cannot be confirmed: nothing is begun or recorded
     */
    private function confirmReplacedRunEnded(?string $id): ?array
    {
        $prior = $this->storedRun();
        $priorId = is_array($prior) && is_string($prior['id'] ?? null) ? $prior['id'] : null;
        if ($priorId === null || $priorId === $id) {
            return $prior;
        }
        // Never one parked on a person: a parked run's end is recorded
        // (`completed` on its tool calls), so a slot still `running` is
        // never read as parked, whatever the thread waits on.
        $status = $prior['status'] ?? null;
        $ended = $status === 'failed'
            || ($status === 'running' && $this->runLease() !== null && $this->slotStillRunning($priorId));
        if (! $ended) {
            return $prior;
        }
        if (! $this->durablyMarkedFailed($priorId)) {
            try {
                $this->rememberRunFailed($priorId);
            } catch (SessionLockLost $lost) {
                throw $lost;
            } catch (\Throwable $failure) {
                throw RunNotPermitted::priorRunUnconfirmed($failure);
            }
        }
        if (! $this->durablyMarkedFailed($priorId)) {
            throw RunNotPermitted::priorRunUnconfirmed();
        }

        return $prior;
    }

    /**
     * What identifies the slot's run as stored, compared before the slot is
     * replaced: its id, status, and when it started and finished.
     *
     * @param  array<string, mixed>|null  $run
     * @return list<mixed>|null
     */
    private static function slotVersion(?array $run): ?array
    {
        return $run === null ? null
            : [$run['id'] ?? null, $run['status'] ?? null, $run['started_at'] ?? null, $run['finished_at'] ?? null];
    }

    /** Whether run `$id`'s durable record, read from the store, carries the failed mark. */
    private function durablyMarkedFailed(string $id): bool
    {
        try {
            $stored = $this->durable->get($this->runTreesKey()) ?? [];
        } catch (\Throwable $failure) {
            throw RunNotPermitted::priorRunUnconfirmed($failure);
        }
        $entry = is_array($stored['runs'] ?? null) ? ($stored['runs'][$id] ?? null) : null;

        return is_array($entry) && ($entry['ended'] ?? null) === 'failed';
    }

    /**
     * Whether beginning run `$id` continues the stopped run the slot holds,
     * under that run's own id, as a stream resume does: the slot's
     * run, stopped without failing, and not marked failed in its durable
     * record. Not narrowed to the writer of the paused step: a stream resume
     * of a later step the run did not write continues the slot's run too.
     */
    private function continuesStoppedSlotRun(string $id): bool
    {
        $slot = $this->storedRun();
        if (! is_array($slot) || ($slot['id'] ?? null) !== $id || in_array($slot['status'] ?? null, ['running', 'failed'], true)) {
            return false;
        }

        return ! $this->runEndedFailed($id);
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
     * @return array<string, mixed>|null
     */
    private function priorRun(): ?array
    {
        $prior = $this->currentRun($this->storedRun());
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
     * A run that ENDED (failed or completed) while its step was held on
     * tools that outlast their turn (G-391.6) keeps its status: only its held
     * tools are cancelled. Cancelling an ended run's held tools takes the
     * session lock: while another request holds it, cancel() throws
     * {@see SessionLocked} having written nothing; call it again.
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
            if ($run === null) {
                return CancelOutcome::NoTurn;
            }
            if (($run['id'] ?? null) !== $runId) {
                $history = is_array($state['run_history'] ?? null) ? $state['run_history'] : [];

                return in_array($runId, $history, true) ? CancelOutcome::NotRunning : CancelOutcome::Refused;
            }
            $tag = static fn (string $key): ?string => is_string($run[$key] ?? null) ? $run[$key] : null;
            $requested = $this->cancelRequestedFor($runId);
            $status = $run['status'] ?? null;
            if ($status === 'running') {
                // Twice is harmless: the flag is already set, and the run
                // stops once. Only the first cancel announces it.
                if (! $requested) {
                    $this->recordCancel($runId);
                    $this->cancelTreeOf($runId);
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
            if ($requested || $status === 'cancelled' || ! $this->parkedOn($runId)) {
                return CancelOutcome::NotRunning;
            }
            // Parked on a person: no process is running it, so it is settled
            // here. Its approvals now read as cancelled and cannot be decided.
            $this->recordCancel($runId);
            $this->cancelTreeOf($runId);
            $events[] = new RunCancelRequested($this->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'),
                $this->agent(), $tag('turn_id'), 'parked');
            $events[] = new RunCancelled($this->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'),
                $this->agent(), $tag('turn_id'));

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
     * `cancelled` (its run was cancelled before anyone decided), `superseded`
     * (never decided, and a later turn ended it; or decided, and a subagent
     * runner start ended the call before any resume acted on it, so it never
     * ran), `interrupted` (approved, and its call was started but never got
     * a result: it may have run, and it is never run again; G-387 round 15),
     * or `unknown` (this thread never issued it). An approval in a
     * cancelled run never reads `pending`.
     */
    public function approvalStatus(string $approvalId): string
    {
        // Read, never created: a read the tool-resolution view allows.
        $thread = Thread::existingAt($this->address());
        $runId = $thread?->approvalRunId($approvalId);
        if ($thread === null || $runId === null) {
            return 'unknown';
        }
        $decided = $thread->approvalDecisions();
        if (array_key_exists($approvalId, $decided)) {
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
            // never ran and now never will (G-285), so it is not `approved`.
            if ($decided[$approvalId] && $this->cancelRequestedFor($runId)
                && in_array($approvalId, $thread->approvedIdsAwaitingRun(), true)) {
                return 'cancelled';
            }

            return $decided[$approvalId] ? 'approved' : 'denied';
        }
        if ($this->cancelRequestedFor($runId)) {
            return 'cancelled';
        }

        return in_array($approvalId, $thread->pendingApprovalIds(), true) ? 'pending' : 'superseded';
    }

    /**
     * Whether a person cancelled this run (G-285), read from the durable store.
     *
     * @internal Read by the runtime's cancel checks.
     */
    public function cancelRequestedFor(string $runId): bool
    {
        $record = $this->durable->get($this->cancelKey());
        $runs = is_array($record['runs'] ?? null) ? $record['runs'] : [];

        // A run of a run tree a person cancelled is cancelled with it,
        // whichever session the cancel was made on: the tree the run began
        // in, and nothing else (G-381).
        return array_key_exists($runId, $runs) || app(RunTrees::class)->treeCancelled($this, $this->runTree($runId));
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
            $runId = $thread->approvalRunId($approvalId);
            if ($runId !== null && $this->cancelRequestedFor($runId)) {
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
        $thread = $this->thread();
        foreach ([...$thread->pendingApprovalIds(), ...$thread->decidedApprovalIdsAwaitingResult()] as $approvalId) {
            if ($thread->approvalRunId($approvalId) === $runId) {
                return true;
            }
        }

        return false;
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
     * the thread is still parked on is never dropped: a resume that keeps
     * failing must not forget the tree it resumes.
     *
     * An existing entry is MERGED, never replaced: a run id begun
     * again keeps its `ended` and `resolves` marks.
     *
     * @param  array{tree: mixed, depth: mixed}  $membership
     */
    private function rememberRunTree(string $id, array $membership, ?string $continues = null): void
    {
        $this->assertWritableResolution();
        $parked = [];
        $thread = $this->thread();
        foreach ($thread->pausedApprovalIds() as $approvalId) {
            $runId = $thread->approvalRunId($approvalId);
            if ($runId !== null) {
                $parked[$runId] = true;
            }
        }
        // Read and written under the record's own lock, as every write of it
        // is ({@see self::mergeRunRecord()}): a failed mark written by a
        // worker that lost the session meanwhile is merged with this entry,
        // never written over it.
        $this->durable->withLock($this->runTreesKey(), function () use ($id, $membership, $continues, $parked): void {
            $this->writeRunTree($id, $membership, $continues, $parked);
        });
    }

    /**
     * @param  array{tree: mixed, depth: mixed}  $membership
     * @param  array<string, true>  $parked  the runs the thread is parked on
     */
    private function writeRunTree(string $id, array $membership, ?string $continues, array $parked): void
    {
        $stored = $this->durable->get($this->runTreesKey()) ?? [];
        $runs = is_array($stored['runs'] ?? null) ? $stored['runs'] : [];
        $seq = is_int($stored['seq'] ?? null) ? $stored['seq'] + 1 : 1;
        $runs[$id] = [...(is_array($runs[$id] ?? null) ? $runs[$id] : []), ...$membership, 'seq' => $seq,
            ...($continues !== null ? ['continues' => $continues] : [])];
        $order = [];
        foreach ($runs as $runId => $entry) {
            $order[(string) $runId] = is_array($entry) && is_int($entry['seq'] ?? null) ? $entry['seq'] : 0;
        }
        arsort($order, SORT_NUMERIC);
        // One run that ended failed while resolving approvals the thread is
        // still parked on is never dropped either, the newest, ONE per
        // parked run however many there are: its failed mark is what keeps
        // those approvals from running on a later resume.
        $pinned = [];
        foreach ($order as $runId => $unused) {
            $entry = $runs[$runId];
            $resolves = is_array($entry) && ($entry['ended'] ?? null) === 'failed' && is_string($entry['resolves'] ?? null)
                ? $entry['resolves'] : null;
            if ($resolves !== null && isset($parked[$resolves]) && ! in_array($resolves, $pinned, true)) {
                $pinned[$runId] = $resolves;
            }
        }
        $kept = [];
        foreach ($order as $runId => $unused) {
            if (count($kept) < self::RUN_HISTORY || isset($parked[$runId]) || isset($pinned[$runId])) {
                $kept[$runId] = $runs[$runId];
            }
        }
        $this->fencedDurable($this->runTreesKey(), fn () => $this->durable->put($this->runTreesKey(), ['seq' => $seq, 'runs' => $kept]));
    }

    private function runTreesKey(): string
    {
        return $this->key().':run-trees';
    }

    private function recordCancel(string $runId): void
    {
        $record = $this->durable->get($this->cancelKey()) ?? [];
        $runs = is_array($record['runs'] ?? null) ? $record['runs'] : [];
        $runs[$runId] = now()->toIso8601String();
        // Bounded: the newest flags are the ones a run or an approval can still ask about.
        $runs = array_slice($runs, -self::RUN_HISTORY, preserve_keys: true);
        $this->durable->put($this->cancelKey(), ['runs' => $runs]);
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
        // Marked failed DURABLY before the slot says so ({@see self::finishRun()}).
        return $this->finishRun($id, 'failed', [
            'failure' => $failure,
            ...($deadlineFailure === null ? [] : ['deadline_failure' => $deadlineFailure]),
        ]);
    }

    /**
     * Whether this session's run `$id` ended failed, read from the
     * durable run record, or from the run slot while it still holds that run.
     *
     * @internal Read by the runtime before an approved call runs.
     */
    public function runEndedFailed(string $id): bool
    {
        if ($this->runStatus($id) === 'failed') {
            return true;
        }
        $stored = $this->durable->get($this->runTreesKey()) ?? [];
        $entry = is_array($stored['runs'] ?? null) ? ($stored['runs'][$id] ?? null) : null;

        return is_array($entry) && ($entry['ended'] ?? null) === 'failed';
    }

    /**
     * Whether the approvals asked in run `$askedRunId` were decided into a
     * run that has since ended failed: the asking run itself, or a
     * run that took up resolving them ({@see self::rememberResolving()}).
     *
     * @internal Read by the runtime before an approved call runs.
     */
    public function approvalsEndedFailed(string $askedRunId): bool
    {
        if ($this->runEndedFailed($askedRunId)) {
            return true;
        }
        $stored = $this->durable->get($this->runTreesKey()) ?? [];
        foreach (is_array($stored['runs'] ?? null) ? $stored['runs'] : [] as $entry) {
            if (is_array($entry) && ($entry['resolves'] ?? null) === $askedRunId && ($entry['ended'] ?? null) === 'failed') {
                return true;
            }
        }

        return false;
    }

    /**
     * Record DURABLY, before it runs any of them, that run `$runId` is
     * resolving the approvals asked in run `$askedRunId`: if it then
     * ends failed, those approvals end with it.
     *
     * @internal Written by the runtime before an approved call runs.
     */
    public function rememberResolving(string $runId, string $askedRunId): void
    {
        $this->updateRunRecord($runId, ['resolves' => $askedRunId]);
        $this->updateRunRecord($askedRunId, ['resolved_by' => $runId]);
    }

    /**
     * Whether the approvals asked in run `$askedRunId` cannot be accounted
     * for by run `$runId`, about to run one, so it must not: the
     * asking run has no record left and is not the run `$runId` continues,
     * or another run already took them up (and, the step still being open,
     * did not finish them).
     *
     * @internal Read by the runtime before an approved call runs.
     *
     * @param  array{mark: ?string, stamped: bool}|null  $step  the step's park mark ({@see Thread::stepParkMark()})
     */
    public function approvalsUnaccounted(string $askedRunId, string $runId, ?array $step = null): bool
    {
        $stored = $this->durable->get($this->runTreesKey()) ?? [];
        $runs = is_array($stored['runs'] ?? null) ? $stored['runs'] : [];
        $asked = $runs[$askedRunId] ?? null;
        // A step this build parked carries a mark the asking run's record
        // must carry too; one it stamped but left unmarked is never legacy.
        if ($step !== null && $step['stamped']) {
            if ($step['mark'] === null || ! is_array($asked) || ($asked['park_mark'] ?? null) !== $step['mark']) {
                return true;
            }
        }
        if (! is_array($asked)) {
            $current = $runs[$runId] ?? null;

            return ! is_array($current) || ($current['continues'] ?? null) !== $askedRunId;
        }
        $by = $asked['resolved_by'] ?? null;

        return is_string($by) && $by !== $runId;
    }

    /**
     * Record DURABLY the mark of the step run `$runId` parked on,
     * the same mark the step row carries, and the digest of the offer record
     * it parked with ({@see Thread::offerDigest()}), both as the parking
     * write made them: taken from {@see Thread::takeParkedIn()}, never from
     * a caller. Nothing else writes either value.
     *
     * Written only while `$runId` is the run in the slot, still running,
     * into the record its begin wrote: never a record that is gone, so a
     * lost record is never recreated with a step's mark.
     *
     * @internal Called by the runtime after each write it makes in a run.
     */
    public function rememberParkMark(string $runId): void
    {
        $parked = Thread::takeParkedIn($runId);
        if ($parked === null || $this->runStatus($runId) !== 'running') {
            return;
        }
        ['mark' => $mark, 'offer' => $offer] = $parked;
        $stored = $this->durable->get($this->runTreesKey()) ?? [];
        $entry = is_array($stored['runs'] ?? null) ? ($stored['runs'][$runId] ?? null) : null;
        if (is_array($entry) && (($entry['park_mark'] ?? null) !== $mark || ($entry['park_offer'] ?? null) !== $offer)) {
            $this->updateRunRecord($runId, ['park_mark' => $mark, 'park_offer' => $offer]);
        }
    }

    /**
     * Whether the paused step's offer record changed since its run parked:
     * the parking run's record carries the step's mark, and a different
     * offer digest (or none). A record that is gone, or carries another
     * mark, is left to the per-call check ({@see self::approvalsUnaccounted()}).
     *
     * @internal Read by the runtime before a resume offers any tool.
     *
     * @param  array{run_id: string, mark: string, offer: string}|null  $park  {@see Thread::pausedPark()}
     */
    public function parkOfferChanged(?array $park): bool
    {
        if ($park === null) {
            return false;
        }
        $stored = $this->durable->get($this->runTreesKey()) ?? [];
        $entry = is_array($stored['runs'] ?? null) ? ($stored['runs'][$park['run_id']] ?? null) : null;
        if (! is_array($entry) || ($entry['park_mark'] ?? null) !== $park['mark']) {
            return false;
        }

        return ! is_string($entry['park_offer'] ?? null) || ! hash_equals($entry['park_offer'], $park['offer']);
    }

    /**
     * Whether the paused step is open and its offer record changed since its
     * run parked ({@see self::parkOfferChanged()}). Such a step is treated as
     * one with no offer record the harness can verify: it can only be
     * denied, and a resume of it runs none of its calls.
     *
     * @internal Read by the runtime and by the decision path.
     */
    public function pausedOfferChanged(): bool
    {
        $thread = $this->thread();

        return $thread->supersedes() && $this->parkOfferChanged($thread->pausedPark());
    }

    /**
     * The failed mark of run `$id`, written on a run's behalf: fenced by the
     * run lease ({@see self::fencedDurable()}), so a worker that lost its
     * lease writes it only by the one rule that allows it
     * ({@see self::markLapsedRunFailed()}).
     */
    private function rememberRunFailed(string $id): void
    {
        $this->updateRunRecord($id, ['ended' => 'failed']);
    }

    /**
     * Mark run `$id` ended failed when its run lease has lapsed but is still
     * its own (no other holder took it), the slot still holds it running,
     * and the session lock is proved this worker's by an owned write of the
     * state as stored, made immediately before the mark. Anything less
     * writes nothing: the reaper, or the next run to take the slot
     * ({@see self::beginRun()}), marks it then. The mark itself is merged
     * under the run record's own lock ({@see self::mergeRunRecord()}), so
     * another owner that takes the session between the probe and the mark
     * keeps its own entry: what that window still allows is only this
     * run's own failed mark landing after the session changed hands, for a
     * run that could no longer end as anything but failed.
     *
     * @internal Called by the runtime when a write of a failing run was
     *           refused for a lapsed lease, as {@see self::finishRun()} does.
     */
    public function markLapsedRunFailed(string $id): void
    {
        $lease = $this->runLease();
        if ($lease === null || RunLeases::held($lease) || RunLeases::current($lease['key']) !== $lease['token']
            || ! $this->slotStillRunning($id)) {
            return;
        }
        // Never through the lease fence, which refuses a lapsed lease by
        // design: the session lock, just proved this worker's, is what
        // covers this one mark.
        self::recordRunEndedFailed($this->durable, $this->key(), $id);
    }

    /**
     * Whether run `$id` is still parked on a person, untouched
     * ({@see self::untouchedPark()}): the reaper never ends such a run.
     * Decided approvals waiting for a result count as parked here: a resume
     * records its decisions before it begins its run. A run whose park was
     * recorded but whose end was not is no parked run to the next run start
     * ({@see self::confirmReplacedRunEnded()}): its calls are answered not run.
     */
    private function parkedUntouched(string $id): bool
    {
        return self::untouchedPark($this->thread(), $this->durable, $this->key(), $id, true);
    }

    /**
     * Whether run `$runId` of session `$sessionKey` is parked on a person and
     * untouched: it asked an approval nobody has decided (or, with
     * `$decidedWaits`, one decided whose call has no outcome yet), it took up
     * no other run's approvals (no `resolves` in its record), and NOT ONE of
     * its decided approvals has been acted on. A decided approval whose call
     * has an outcome (a result, or a started row with none: interrupted, it
     * may have run) is one the run acted on, however many of its approvals
     * are still pending: such a run is never read as parked, so once it is
     * no longer live it is ended, and marked, failed, and nothing decided
     * into it runs on a later turn.
     *
     * @internal Read by the run reaper ({@see RunReaper})
     *           and by this session, so both read a parked run by one rule.
     */
    public static function untouchedPark(Thread $thread, SessionStore $durable, string $sessionKey, string $runId, bool $decidedWaits): bool
    {
        $stored = $durable->get($sessionKey.':run-trees') ?? [];
        $entry = is_array($stored['runs'] ?? null) ? ($stored['runs'][$runId] ?? null) : null;
        if (is_array($entry) && is_string($entry['resolves'] ?? null)) {
            return false;
        }
        // Only a decided call of the paused step with no outcome at all.
        $awaiting = $thread->decidedApprovalIdsAwaitingResult();
        foreach (array_keys($thread->approvalDecisions()) as $approvalId) {
            if ($thread->approvalRunId($approvalId) === $runId && ! in_array($approvalId, $awaiting, true)) {
                return false;
            }
        }
        foreach ([...$thread->pendingApprovalIds(), ...($decidedWaits ? $awaiting : [])] as $approvalId) {
            if ($thread->approvalRunId($approvalId) === $runId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the run slot, as stored, still holds run `$id` running, proved
     * by an owned write of that state unchanged: false when the session lock
     * is no longer this worker's, or when no fenced lock is held at all.
     */
    private function slotStillRunning(string $id): bool
    {
        if ($this->mergeFence === null && $this->writeFence === null) {
            return false;
        }
        $holds = false;
        try {
            $this->changeState(static function (array $state) use ($id, &$holds): array {
                $run = is_array($state['run'] ?? null) ? $state['run'] : [];
                $holds = ($run['id'] ?? null) === $id && ($run['status'] ?? null) === 'running';

                return $state;
            });
        } catch (SessionLockLost) {
            return false;
        }

        return $holds;
    }

    /**
     * Mark run `$runId` of session `$sessionKey` ended failed in the durable
     * run record, as {@see self::failRun()} does: the mark merged into that
     * run's entry alone, every other entry kept exactly as stored. An
     * approval decided into the run then never runs on a later resume
     * ({@see self::approvalsEndedFailed()}), however the run slot moves on.
     *
     * The caller must hold the session's lock and be ending the run failed:
     * the mark is written BEFORE the slot says so, never after.
     *
     * @internal Written by the run reaper before its write ending the run.
     */
    public static function recordRunEndedFailed(SessionStore $durable, string $sessionKey, string $runId): void
    {
        self::mergeRunRecord($durable, $sessionKey.':run-trees', $runId, ['ended' => 'failed']);
    }

    /**
     * A write of run `$id`'s record made on a run's behalf: under the
     * record's own lock, and fenced by the run lease as every other durable
     * write of a run is ({@see DurableFence}).
     *
     * @param  array<string, string>  $fields
     */
    private function updateRunRecord(string $id, array $fields): void
    {
        self::mergeRunRecord($this->durable, $this->runTreesKey(), $id, $fields,
            function (string $key, Closure $put): void {
                $this->fencedDurable($key, $put);
            });
    }

    /**
     * Merge `$fields` into run `$id`'s entry of the run record at `$key`,
     * read and written under the record's own lock in the durable store, as
     * every write of the record is ({@see self::rememberRunTree()}). The
     * session lock lives in the ephemeral store, so it cannot fence this
     * write: a mark written just after another worker took the session is
     * still merged with that worker's own entry, never written over it.
     *
     * With `$fence`, the write itself is made through it, inside the
     * record's lock, as {@see self::writeRunTree()} is.
     *
     * @param  array<string, string>  $fields
     * @param  (Closure(string, Closure(): void): void)|null  $fence
     */
    private static function mergeRunRecord(SessionStore $durable, string $key, string $id, array $fields, ?Closure $fence = null): void
    {
        $durable->withLock($key, static function () use ($durable, $key, $id, $fields, $fence): void {
            $stored = $durable->get($key) ?? [];
            $runs = is_array($stored['runs'] ?? null) ? $stored['runs'] : [];
            $seq = is_int($stored['seq'] ?? null) ? $stored['seq'] : 0;
            $entry = is_array($runs[$id] ?? null) ? $runs[$id] : ['tree' => 'none', 'depth' => 0, 'seq' => $seq];
            $runs[$id] = [...$entry, ...$fields];
            $put = static function () use ($durable, $key, $seq, $runs): void {
                $durable->put($key, ['seq' => $seq, 'runs' => $runs]);
            };
            if ($fence === null) {
                $put();
            } else {
                $fence($key, $put);
            }
        });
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
     * and its tags are returned for the event. Null: nothing to cancel, and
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
            $this->fencedDurable($this->heldCancelKey(), fn () => $this->durable->put($this->heldCancelKey(), ['runs' => array_slice($runs, -self::RUN_HISTORY, preserve_keys: true)]));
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
        $run = $this->storedRun();
        if (! is_array($run) || ($run['id'] ?? null) !== $id) {
            return $this;
        }

        return $this->write('run', [...$run, 'resumable' => true]);
    }

    /**
     * The last run step `seq` this run emitted, so a resumed stream continues it.
     *
     * @internal
     */
    public function rememberStepSeq(string $id, int $seq): self
    {
        $run = $this->storedRun();
        if (! is_array($run) || ($run['id'] ?? null) !== $id) {
            return $this;
        }

        return $this->write('run', [...$run, 'last_seq' => $seq]);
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
        // Read once while held, as fencedLock() does (G-387 round 16).
        $leave = ThreadReads::enter();

        return function () use ($store, $key, $token, $previous, $previousMerge, $previousLease, $previousTtl, &$released, $leave): void {
            if ($released) {
                return;
            }
            $released = true;
            $leave();
            $this->writeFence = $previous;
            $this->mergeFence = $previousMerge;
            $this->lease = $previousLease;
            $this->leaseTtl = $previousTtl;
            $this->cachedState = null;
            $this->decisionWrite = null;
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
            try {
                $owned();

                // The thread is read once while the lock is held, then only
                // what was appended since (G-387 round 16, ThreadReads).
                return ThreadReads::scoped(fn (): mixed => $callback($this));
            } finally {
                $this->writeFence = $previous;
                $this->mergeFence = $previousMerge;
                $this->lease = $previousLease;
                $this->leaseTtl = $previousTtl;
                $this->cachedState = null;
                $this->decisionWrite = null;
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
            $this->changeState(static function (array $state) use ($until): array {
                $run = $state['run'] ?? null;
                $owner = is_array($run) && ($run['status'] ?? null) === 'running' ? ($run['owner'] ?? null) : null;
                if (! is_array($owner) || ! is_int($owner['lease_until'] ?? null) || $owner['lease_until'] >= $until) {
                    return $state;
                }
                $state['run']['owner']['lease_until'] = $until;

                return $state;
            });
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
     * Run something that must not happen twice.
     *
     * Two workers can hold the same session at the same moment: a queued job
     * finishing a run while the user sends another message is ordinary. Advance
     * a run inside this, not outside it.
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
     * Drop the ephemeral half. The conversation is untouched.
     *
     * Under the session lock, so it never lands between a run's own writes:
     * while a run holds the session it throws SessionLocked, dropping nothing.
     */
    public function forget(int $waitSeconds = 5): self
    {
        $this->assertWritableResolution();

        return $this->lock(function (): self {
            $this->ephemeral->forget($this->ephemeralKey());
            // Pre-runtime releases stored ephemeral state at the unsuffixed key.
            $this->ephemeral->forget($this->key());
            $this->cachedState = null;

            return $this;
        }, waitSeconds: $waitSeconds);
    }

    /**
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return $this->cachedState ??= $this->ephemeral->get($this->ephemeralKey())
            ?? $this->ephemeral->get($this->key())
            ?? [];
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

    protected function write(string $key, mixed $value): self
    {
        return $this->writeAll([$key => $value]);
    }

    /** @param array<string, mixed> $values written together, in one store write */
    protected function writeAll(array $values): self
    {
        return $this->changeState(static function (array $state) use ($values): array {
            foreach ($values as $key => $value) {
                $state[$key] = $value;
            }

            return $state;
        });
    }

    /**
     * Apply `$change` to the ephemeral state and write it, in one store write
     * (G-472, W2a). Under a fenced lock the change is applied to the state AS
     * STORED at the write, in the store's own write step where the store can
     * ({@see MergesOwnedState}), else to a fresh read: a key another worker
     * wrote since this run read the state (a model, a mode) is kept, never
     * overwritten by a stale copy. Outside a fenced lock, to the state as read.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $change  pure: it may be applied more than once
     */
    private function changeState(Closure $change): self
    {
        $this->assertWritableResolution();
        if ($this->mergeFence !== null) {
            // Pre-runtime releases stored the state at the unsuffixed key.
            $state = ($this->mergeFence)(fn (?array $current): array => $change($current ?? $this->ephemeral->get($this->key()) ?? []));
            if ($state === null) {
                $this->cachedState = null;
                throw SessionLockLost::afterRejectedWrite($this->key());
            }
            $this->cachedState = $state;

            return $this;
        }
        if ($this->writeFence !== null) {
            $this->cachedState = null;
        }

        return $this->putState($change($this->state()));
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
        // A run whose run lease is no longer held writes no end at all
        // ({@see self::refuseLapsedEnd()}): checked before anything is
        // written, the failed mark included, and again by writeRunEnd().
        $this->refuseLapsedEnd($id, $status);
        $this->runToFinish($id);
        // Kept DURABLY by run id beside its run tree: an approval
        // decided into a failed run never runs on a later resume, whatever
        // the thread kept of its own answers. Written BEFORE the slot says
        // the run ended, and only while the slot holds this run: a mark that
        // cannot be written ends nothing, and the slot never says failed
        // while the record lacks the mark. Fenced by the run lease, as every
        // durable write on the run's behalf is: a lease lost meanwhile
        // refuses it, and the end is then refused as a lapsed one.
        if ($status === 'failed') {
            try {
                $this->rememberRunFailed($id);
            } catch (SessionLockLost $lost) {
                if ($lost->isWriteRejected()) {
                    $this->refuseLapsedEnd($id, $status);
                }

                throw $lost;
            }
        }
        // Under the cancel lock (G-285): a cancel that set the flag before
        // this point ends the run cancelled, even when its last step had
        // already finished, so a cancel that returned `ok` is never followed
        // by a run that reads `completed`.
        $this->underCancelLock(fn () => $this->writeRunEnd($id, $status, $details));
        if ($status === 'failed') {
            $this->confirmFailedEnd($id);
        }

        return $this->afterRunEnd($id);
    }

    /**
     * Read back, from the store, the failed end just written for run `$id`:
     * the slot must hold the run ended (failed, or cancelled by a cancel
     * that came first). Otherwise the end is not reported as written.
     *
     * Accepted limit: a writer that holds no session lock cannot fence its
     * end, so what it confirms is only the slot as read back at this point.
     * Its durable failed mark, written before the slot, is what keeps the
     * run's approvals from running, and a run start replaces the slot only
     * while it still holds the run it read ({@see self::beginRun()}).
     *
     * @throws \LogicException when the slot does not hold the run's end
     */
    private function confirmFailedEnd(string $id): void
    {
        $this->cachedState = null;
        $run = $this->storedRun();
        if (! is_array($run) || ($run['id'] ?? null) !== $id || ! in_array($run['status'] ?? null, ['failed', 'cancelled'], true)) {
            throw new \LogicException('Harness run state changed while the run was active.');
        }
    }

    /**
     * A run whose run lease is no longer held writes no end at all,
     * completed, awaiting a tool, cancelled or failed: the lease can lapse
     * (on this process's clock) while the session lock is still held (on
     * the store's), and an end written then would be one no lease covers.
     * The end is refused whole: nothing announced, the slot left as it was
     * (a running run stays indexed for the reaper). A running run refused
     * its end can never end as it meant to, so it is marked failed first,
     * while the session is provably still this worker's: its decided
     * approvals never run on a later turn, whether or not a reaper ever
     * ends it. Every end path runs this: finishRun() and writeRunEnd(),
     * which closeCancelledAwaiting() calls directly.
     *
     * @throws SessionLockLost when the lease is no longer held
     */
    private function refuseLapsedEnd(string $id, string $status): void
    {
        $lease = $this->runLease();
        if ($lease === null || RunLeases::held($lease)) {
            return;
        }
        // Marked as the reaper would end it: failed, unless a cancel ends it
        // or it is parked on a person (whose decision still runs it). A run
        // refused its park on a tool never parked, so it reads as a run that
        // could not complete. The mark is only ever written while the slot
        // still holds the run RUNNING ({@see self::markLapsedRunFailed()}),
        // so a run already waiting on its tools is never marked here. The
        // mark is the reaper's to write when it cannot be written here (its
        // record's lock contended, the store down): the lease loss is what
        // the caller gets, never the mark's failure.
        try {
            if ($status === 'failed' || (in_array($status, ['completed', 'awaiting_tool'], true)
                && ! $this->cancelRequestedFor($id) && ! $this->parkedUntouched($id))) {
                $this->markLapsedRunFailed($id);
            }
        } catch (\Throwable) {
            // The lease loss below is the failure that matters.
        }

        throw SessionLockLost::afterRejectedWrite($lease['key']);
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
        // Again here, under the cancel lock: an end written by any path, a
        // cancel-once close included, is refused whole without the lease.
        $this->refuseLapsedEnd($id, $status);
        if ($status !== 'cancelled' && $this->cancelRequestedFor($id)) {
            $details = ['failure' => 'cancelled', 'ended_as' => $status];
            $status = 'cancelled';
        }
        $finishedAt = now()->toIso8601String();
        // Built from the run AS STORED at the write, never from a copy read
        // earlier: a run slot dropped meanwhile stays dropped, and a field
        // written meanwhile is kept.
        $this->changeState(function (array $state) use ($id, $details, $status, $finishedAt): array {
            $stored = $state['run'] ?? null;
            if (! is_array($stored) || ($stored['id'] ?? null) !== $id) {
                return $state;
            }
            $state['run'] = [...$this->withCancel($stored), ...$details, 'status' => $status, 'finished_at' => $finishedAt];

            return $state;
        });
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
