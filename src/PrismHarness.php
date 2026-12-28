<?php

declare(strict_types=1);

namespace Prism\Harness;

use Illuminate\Database\Eloquent\Model;
use Prism\Harness\Contracts\AgentTaskSource;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Events\StepMarkedUnreplayable;
use Prism\Harness\Exceptions\InvalidTaskLease;
use Prism\Harness\Models\Thread;
use Prism\Harness\Participants\ParticipantAdapters;
use Prism\Harness\Participants\ParticipantRef;
use Prism\Harness\Sessions\DatabaseAddressIndex;
use Prism\Harness\Sessions\IndexedSessionStore;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionAddress;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Tasks\StoreTaskSource;

/**
 * The entry point: resolve a session for a participant.
 *
 *     $session = PrismHarness::for($user)->session('support');
 *
 * Bound as a singleton, but the sessions it hands out are not cached — each
 * call reconstructs one from the store. That is the point: a session you can
 * hold across requests is a session that goes stale the moment another worker
 * touches it.
 */
class PrismHarness
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(
        protected readonly SessionStoreManager $stores,
        protected readonly AgentRuntime $runtime,
        protected readonly array $config = [],
        protected readonly ?string $agent = null,
        protected readonly ?ParticipantAdapters $participants = null,
    ) {}

    public function forAgent(?string $agent): self
    {
        SessionAddress::validateAgent($agent);
        $agents = $this->config['agents'] ?? [];
        $options = $agent === null ? [] : (is_array($agents) ? ($agents[$agent] ?? []) : null);
        if (! is_array($options)) {
            throw new \InvalidArgumentException('Agent settings must be a map.');
        }
        if (array_key_exists('ephemeral_ttl', $options) && $options['ephemeral_ttl'] !== null && (! is_int($options['ephemeral_ttl']) || $options['ephemeral_ttl'] < 0)) {
            throw new \InvalidArgumentException('Agent ephemeral TTL must be nonnegative whole seconds or null.');
        }
        foreach (['default_scope', 'default_task_list'] as $key) {
            if (array_key_exists($key, $options) && (! is_string($options[$key]) || ($key === 'default_task_list' && $options[$key] === ''))) {
                throw new \InvalidArgumentException('Agent scope/list defaults must be valid strings.');
            }
        }

        return new self($this->stores, $this->runtime, $this->config, $agent, $this->participants);
    }

    public function for(Model|ParticipantRef $participant): PendingSession
    {
        return new PendingSession($this, $participant);
    }

    public function session(Model|ParticipantRef $participant, ?string $scope = null, ?object $actor = null): Session
    {
        return new Session(
            participant: $participant,
            scope: $scope ?? $this->defaultScope(),
            ephemeral: $this->stores->ephemeral(),
            durable: $this->stores->durable(),
            ttlSeconds: $this->ephemeralTtl(),
            runtime: $this->runtime,
            taskLeaseSeconds: $this->taskLease(),
            agent: $this->agent,
            actor: $participant instanceof ParticipantRef
                ? ($this->participants ?? throw new \LogicException('Participant adapters are not configured.'))->actor($participant, $actor)
                : ($actor ?? $participant),
        );
    }

    /**
     * A durable task list that is NOT tied to one session.
     *
     *     $tasks = PrismHarness::tasks('nightly-reconciliation');
     *
     * A list belonging to a conversation is reached through
     * {@see Session::tasks()} instead, which addresses it beside that session's
     * own state. This is the other case: a list several sessions share, or one
     * that outlives all of them.
     *
     * ALWAYS ON THE DURABLE SLOT, never the ephemeral one, and not
     * configurable. The list is the record of what is left to do: losing it is
     * a correctness failure rather than a degradation to a default, because a
     * list that vanished reads exactly like a list that was finished. The
     * durable slot already refuses a volatile store, and
     * {@see StoreTaskSource} refuses one again on its own account — the second
     * check is what protects a source built by hand in an application.
     */
    public function tasks(?string $list = null): StoreTaskSource
    {
        $list ??= $this->defaultTaskList();
        $address = new SessionAddress(null, null, 'task-list:'.$list, $this->agent);
        $store = $this->stores->durable();
        if ($this->agent !== null) {
            $store = new IndexedSessionStore(
                $store, DatabaseAddressIndex::configured((new Thread)->getConnection()), $address, 'durable', 'tasks',
            );
        }

        return new StoreTaskSource(
            store: $store,
            list: $this->agent === null ? $list : 'agent-list:'.$address->indexKey(),
            leaseSeconds: $this->taskLease(),
            lockWaitSeconds: $this->taskLockWait(),
        );
    }

    /**
     * Recover threads whose stored steps cannot be replayed, so their
     * conversations can go on.
     *
     * A result names its call only by id, so a step whose calls share one (a
     * call id, or a Responses item id under different call ids, or a request's
     * call id or approval id) cannot say which result belongs to which call,
     * and a provider can refuse every later request that replays it. Such
     * steps were stored by releases that did not check the ids when they
     * received a step (reason `repeated_call_id`). A step whose stored
     * provider content core refuses to send back, because it does not match
     * the step's calls, is recovered the same way (reason
     * `stored_content_mismatch`); until it is, every request on the session
     * is refused with the code `unreplayable_stored_content`.
     *
     * No stored row is rewritten. One tool result row is appended per step,
     * written by the harness and naming the step:
     * `unreplayable: {reason, recovered_at, position}`, `harness: true`,
     * `recovery_denial: {code: "recovered_unreplayable"}`. The step, the rows
     * answering its calls and that row are left out of every later request;
     * the row is a record, and nothing in it answers a call. None of the
     * step's calls runs, now or later: each call without a result ends as not
     * run and each pending approval of it closes as a denial, both coded
     * `recovered_unreplayable`; a call a run started, or one no request asked
     * approval for, may have run, so it ends coded `prior_run_unconfirmed`
     * and its approval is not denied. A decision sent for any of them
     * afterwards runs nothing. When the steps recovered were the only ones
     * after an earlier step that asked for approval, that step's calls
     * without a result end as replaced. One {@see StepMarkedUnreplayable} is
     * dispatched per step, then one {@see ApprovalNotCarriedOut} per approved
     * call that had no result.
     *
     * A call has one outcome. When a stored call has two results that
     * differ, every request sends one of them (the harness's own over a
     * host's, else the first stored) and leaves the other out, as a
     * {@see Events\ResultRowIgnored} reports. Each row holding a result left
     * out is listed here too, with `reason: "duplicate_tool_result"` and the
     * calls it names; nothing is written for it, no event is dispatched, and
     * it is listed again while it stays stored.
     *
     * A row only recovery writes is honoured only at a step that cannot be
     * replayed, and only the first for a step. {@see Events\RecoveryRowIgnored}
     * reports any other, and says what is sent and read of it.
     *
     * The host decides when. Without it only a step whose calls share an id,
     * or take the id of an earlier step's call, is marked, when a turn
     * starts. Each thread is held as
     * a turn holds its session, so this throws SessionLocked, having changed
     * that thread not at all, while a run holds it. The rows are written in
     * one transaction. A dry run returns the same list and writes and
     * dispatches nothing. A step already recovered is not recovered again, so
     * a second call returns an empty list and writes nothing.
     *
     * @param  Thread|iterable<Thread>  $threads
     * @return list<array{thread_id: mixed, session_key: ?string, position: int, call_ids: list<string>, reason?: string}>
     */
    public function recoverRepeatedIdSteps(Thread|iterable $threads, bool $dryRun = false): array
    {
        $marked = [];
        foreach ($threads instanceof Thread ? [$threads] : $threads as $thread) {
            $key = $thread->sessionKey();
            foreach ($thread->recoverRepeatedIdSteps($dryRun, $approved) as $step) {
                $marked[] = ['thread_id' => $thread->getKey(), 'session_key' => $key, ...$step];
                if (! $dryRun && ! isset($step['reason'])) {
                    event(new StepMarkedUnreplayable($key, $step['position'], $step['call_ids']));
                }
            }
            foreach ($approved as $call) {
                event(new ApprovalNotCarriedOut($key, null, $call['approval_id'], $call['tool_call_id'], $call['result']));
            }
        }

        return $marked;
    }

    public function stores(): SessionStoreManager
    {
        return $this->stores;
    }

    /** @return list<array{name: string, owner: string, source: string}> */
    public function effectiveTools(string $mode, Model|ParticipantRef $participant, ?string $scope = null): array
    {
        return $this->runtime->effectiveTools($this->for($participant)->session($scope), $mode);
    }

    public function defaultScope(): string
    {
        $scope = $this->scalarConfig('default_scope');

        return is_string($scope) ? $scope : 'default';
    }

    protected function ephemeralTtl(): ?int
    {
        $ttl = $this->scalarConfig('ephemeral_ttl');

        return is_int($ttl) ? $ttl : null;
    }

    private function defaultTaskList(): string
    {
        $list = $this->scalarConfig('default_task_list') ?? 'default';
        if (! is_string($list) || $list === '') {
            throw new \InvalidArgumentException('The default task list must be a nonempty string.');
        }

        return $list;
    }

    private function scalarConfig(string $key): mixed
    {
        $agents = $this->config['agents'] ?? [];
        $options = $this->agent === null ? [] : (is_array($agents) ? ($agents[$this->agent] ?? []) : []);

        return is_array($options) && array_key_exists($key, $options) ? $options[$key] : ($this->config[$key] ?? null);
    }

    /**
     * The configured lease, refused rather than rounded.
     *
     * PHP's own signature would have caught a float passed to `claim()` — the
     * parameter is `?int` under strict types — but NOT this path: a config
     * value arrives as a string or a float and `(int) '90.4'` is `90`, quietly.
     * That is the same shape as clamping a lease of zero to one, one scale
     * down, and it is refused for the same reason: the lease you get is not the
     * lease you wrote, and nothing says so.
     *
     * The comparison is against the value's own truncation rather than
     * `is_int()`, because `'300'` out of an environment variable is a whole
     * number of seconds written the only way an env file can write one.
     */
    protected function taskLease(): int
    {
        $value = $this->taskConfig('lease_seconds');

        if (! is_numeric($value)) {
            return AgentTaskSource::DEFAULT_LEASE_SECONDS;
        }

        if ((float) $value !== (float) (int) $value) {
            throw InvalidTaskLease::notWholeSeconds('prism-harness.tasks.lease_seconds', (string) $value);
        }

        return (int) $value;
    }

    /**
     * How long to wait for another worker's claim before giving up.
     *
     * Deliberately NOT held to the lease's strict rule. This is a local wait
     * bound, not part of the contract the three languages share, and it never
     * reaches a stored record — a fractional value truncating here changes how
     * long one call blocks and nothing else. The lease decides who holds a
     * task; this decides how patient you are about finding out.
     */
    protected function taskLockWait(): int
    {
        $value = $this->taskConfig('lock_wait');

        return is_numeric($value) ? (int) $value : 5;
    }

    protected function taskConfig(string $key): mixed
    {
        $tasks = $this->config['tasks'] ?? [];

        return is_array($tasks) ? ($tasks[$key] ?? null) : null;
    }
}
