<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

use Prism\Harness\Contracts\HeldSessionLocks;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Events\RunCancelled;
use Prism\Harness\Events\RunIndexOverflowed;
use Prism\Harness\Events\RunReaped;
use Prism\Harness\Events\RunSuspect;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Models\Thread;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\RunLeases;
use Throwable;

/**
 * Ends `running` runs whose worker is provably dead (G-391.5). It settles
 * RECORDS only: it never signals, kills or otherwise touches a process.
 *
 * A run is reaped only when ALL of these hold:
 *  1. it is still `running`, as the index named it;
 *  2. its owner's installation id is this installation's (a run with no
 *     owner, or another installation's, is never touched);
 *  3. it is not parked on a person's decision;
 *  4. its lease has expired on the REAPER's clock by more than the skew
 *     margin;
 *  5. there is a positive death signal: on this host, the {pid, process
 *     start} pair it recorded is gone; on another host, that host's registry
 *     heartbeat has expired or a supervisor reports the worker gone;
 *  6. the reaper then takes the session's fenced lock WITHOUT waiting. The
 *     store decides that by its own clock, so a run (or a resume) that still
 *     holds its lease is `held`, whatever any clock says. Under the lock the
 *     run is read again and must still be the same run with the same lease.
 *
 * A run whose lease has expired with no death signal is `suspect`: reported
 * and announced ({@see RunSuspect}), never ended.
 *
 * Reaping writes the run's end through the lock's own fence (`putIfOwned`),
 * under the session's cancel lock (G-285), so the lease the dead worker held
 * can never write again: a worker that wakes after being reaped meets
 * SessionLockLost at its next write. A run whose cancel was requested ends
 * `cancelled` (failure `cancelled`, ended_as `reaped`, with
 * {@see RunCancelled}); any other ends `failed` with failure `reaped` and
 * {@see RunReaped}. Approvals are never touched: a parked run is not reaped,
 * and an approval in a reaped run keeps exactly the status it had. A run
 * ending `failed` is first marked so in the session's durable run record, as
 * a run's own failure is ({@see Session::recordRunEndedFailed()}), so a call
 * approved into it and not yet started never runs on a later turn; the mark
 * is written before the run's end, so a mark that cannot be written leaves
 * the run running and indexed for the next sweep. Spend is
 * never settled here: a run tree hold the dead run held stays, and is charged
 * in full when it expires, so a reaped call that may still be billed is
 * counted at its worst case, never as zero.
 */
final class RunReaper
{
    public const HEARTBEAT_KEY = 'prism-harness:runs:reaper-heartbeat';

    public function __construct(
        private readonly SessionStore $ephemeral,
        private readonly SessionStore $durable,
        private readonly Clock $clock,
        private readonly RunProbe $probe,
        private readonly WorkerRegistry $registry,
        private readonly ?string $installationId,
        private readonly string $localHost,
        private readonly int $skewMargin = 30,
        private readonly ?int $ephemeralTtl = null,
    ) {}

    public function enabled(): bool
    {
        return $this->installationId !== null;
    }

    /**
     * Look at every indexed running run once. With `$dryRun`, decide and act
     * on nothing (a reapable run reads `reapable`, and no event fires).
     *
     * @return list<ReapDecision>
     */
    public function sweep(bool $dryRun = false): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $decisions = [];
        $gone = [];
        foreach (RunIndex::all($this->durable) as $sessionKey => $entry) {
            try {
                $decision = $this->consider($sessionKey, $entry, $dryRun);
                $decisions[] = $decision;
                if ($decision->verdict === 'gone') {
                    $gone[$sessionKey] = $entry['run'];
                }
            } catch (Throwable $failure) {
                // One session's store error never stops the sweep.
                report($failure);
            }
        }
        if (! $dryRun) {
            // The runs that ended on their own leave the index in one write.
            RunIndex::removeMany($this->durable, $gone);
            // Never silent: runs the cap dropped are never reaped, so say how many, once.
            $dropped = RunIndex::takeDropped($this->durable);
            if ($dropped > 0) {
                event(new RunIndexOverflowed(RunIndex::KEY, $dropped, RunIndex::MAX));
            }
            $this->durable->put(self::HEARTBEAT_KEY, ['at' => $this->clock->now()]);
        }

        return $decisions;
    }

    /** @return array{at: int}|null */
    public function heartbeat(): ?array
    {
        $beat = $this->durable->get(self::HEARTBEAT_KEY);

        return is_array($beat) && is_int($beat['at'] ?? null) ? ['at' => $beat['at']] : null;
    }

    public function now(): int
    {
        return $this->clock->now();
    }

    /**
     * The decision before any lock: rules 1 to 5. Pure but for the probe and
     * the registry, which are only asked once rules 1 to 4 have passed.
     *
     * @param  array<string, mixed>|null  $run  the run record as stored
     * @return array{0: string, 1: ?string} [verdict, reason]; verdict `dead` means rules 1-5 passed
     */
    public static function decide(?array $run, string $runId, ?string $installationId, string $localHost, int $now, int $skewMargin,
        bool $parked, RunProbe $probe, WorkerRegistry $registry): array
    {
        if ($run === null || ($run['id'] ?? null) !== $runId || ($run['status'] ?? null) !== 'running') {
            return ['gone', null];
        }
        $owner = RunOwner::fromRecord($run['owner'] ?? null);
        if ($owner === null || $installationId === null || $owner->installationId === null
            || ! hash_equals($installationId, $owner->installationId)) {
            return ['not_ours', null];
        }
        if ($parked) {
            return ['parked', null];
        }
        if ($now <= $owner->leaseUntil + max(0, $skewMargin)) {
            return ['live', null];
        }
        if ($owner->host === $localHost) {
            return match ($probe->status($owner)) {
                'gone' => ['dead', 'process_gone'],
                'alive' => ['suspect', 'process_alive'],
                default => ['suspect', 'process_unknown'],
            };
        }

        return match ($registry->verdict($owner)) {
            'expired' => ['dead', 'host_expired'],
            'gone' => ['dead', 'worker_gone'],
            'live' => ['suspect', 'host_live'],
            default => ['suspect', 'host_unknown'],
        };
    }

    /** @param array{run: string, thread: ?int, agent: ?string} $entry */
    private function consider(string $sessionKey, array $entry, bool $dryRun): ReapDecision
    {
        $runId = $entry['run'];
        $run = $this->storedRun($sessionKey);
        // The thread is read only for an owned, still-running run.
        $owned = RunOwner::fromRecord($run['owner'] ?? null);
        $parked = $owned !== null && $this->installationId !== null && $owned->installationId === $this->installationId
            && ($run['id'] ?? null) === $runId && ($run['status'] ?? null) === 'running'
            && $this->parkedOn($entry['thread'], $sessionKey, $runId);
        [$verdict, $reason] = self::decide($run, $runId, $this->installationId, $this->localHost, $this->clock->now(),
            $this->skewMargin, $parked, $this->probe, $this->registry);
        if ($verdict === 'gone') {
            // Removed from the index by the sweep, in one write with the rest.
            return new ReapDecision($sessionKey, $runId, 'gone');
        }
        if ($verdict === 'suspect') {
            if (! $dryRun) {
                event(new RunSuspect($sessionKey, $runId, self::tag($run, 'parent_run_id'), self::tag($run, 'root_run_id'),
                    $entry['agent'], self::tag($run, 'turn_id'), (string) $reason));
            }

            return new ReapDecision($sessionKey, $runId, 'suspect', $reason);
        }
        if ($verdict !== 'dead' || $owned === null) {
            return new ReapDecision($sessionKey, $runId, $verdict);
        }
        if ($dryRun) {
            return new ReapDecision($sessionKey, $runId, 'reapable', $reason);
        }

        return $this->reap($sessionKey, $runId, $owned, (string) $reason, $entry['agent']);
    }

    private function reap(string $sessionKey, string $runId, RunOwner $owner, string $reason, ?string $agent): ReapDecision
    {
        $store = $this->ephemeral;
        if (! $store instanceof HeldSessionLocks) {
            // No fence to write through: nothing is ended.
            return new ReapDecision($sessionKey, $runId, 'unsupported', $reason);
        }
        // Read before the lock: the run lease is taken below only while it is
        // still this one, so a reaper that stalls past its lock never takes
        // (and then deletes) a lease a new holder took meanwhile.
        $prior = RunLeases::current($sessionKey);
        try {
            // Never waits: a lease still held, by the store's clock, is the run's.
            $token = $store->acquireFencedLock($sessionKey, 30, 0);
        } catch (SessionLocked) {
            return new ReapDecision($sessionKey, $runId, 'held', $reason);
        }
        $ended = null;
        $leased = false;
        try {
            // The same order as every run: session lock, then cancel lock.
            $cancelLock = $store->acquireFencedLock($sessionKey.':cancel-lock', 10, 10);
            try {
                $state = $store->get($sessionKey.':ephemeral');
                $run = is_array($state) && is_array($state['run'] ?? null) ? $state['run'] : null;
                $current = $run === null ? null : RunOwner::fromRecord($run['owner'] ?? null);
                if ($run === null || ($run['id'] ?? null) !== $runId || ($run['status'] ?? null) !== 'running'
                    || $current === null || ! hash_equals($owner->leaseId, $current->leaseId)) {
                    $ended = 'gone';
                } else {
                    $cancelled = $this->cancelRequested($sessionKey, $runId);
                    $at = date(DATE_ATOM, $this->clock->now());
                    $state['run'] = [
                        ...$run,
                        'status' => $cancelled ? 'cancelled' : 'failed',
                        'failure' => $cancelled ? 'cancelled' : 'reaped',
                        ...($cancelled ? ['ended_as' => 'reaped'] : []),
                        'reaped' => ['reason' => $reason, 'at' => $at],
                        'finished_at' => $at,
                    ];
                    // The run lease (round 18) is this lock's from here: the dead
                    // run's thread writes are checked against it, so they are
                    // refused from now on, and one already in flight finishes
                    // before it changes hands.
                    $leased = RunLeases::takeFrom($sessionKey, $prior, $token, RunLeases::nowMs() + 30 * 1000);
                    if ($leased && ! $cancelled) {
                        // BEFORE the write ending it, once the run is proven
                        // dead (its lease is this lock's): the run's approvals
                        // end with it in its durable record, as a run's own
                        // failRun() does, so they never run once a later run
                        // takes the slot. A mark that cannot be written ends
                        // nothing: the run stays running and indexed, and the
                        // next sweep tries again. A mark on a run whose end
                        // is then refused fails closed: the slot still says
                        // running, so its id can never begin again.
                        Session::recordRunEndedFailed($this->durable, $sessionKey, $runId);
                    }
                    $ended = $leased && $store->putIfOwned($sessionKey, $token, $state, $this->ephemeralTtl)
                        ? ($cancelled ? 'cancelled' : 'failed') : 'held';
                    if ($ended !== 'held') {
                        $run = $state['run'];
                    }
                }
            } finally {
                $store->releaseFencedLock($sessionKey.':cancel-lock', $cancelLock);
            }
        } finally {
            try {
                if ($leased) {
                    // Released, never handed back: no token holds it.
                    RunLeases::release($sessionKey, $token);
                }
            } finally {
                $store->releaseFencedLock($sessionKey, $token);
            }
        }
        if ($ended === 'held') {
            return new ReapDecision($sessionKey, $runId, 'held', $reason);
        }
        RunIndex::remove($this->durable, $sessionKey, $runId);
        if ($ended === 'gone') {
            return new ReapDecision($sessionKey, $runId, 'gone');
        }
        /** @var array<string, mixed> $run */
        $event = $ended === 'cancelled'
            ? new RunCancelled($sessionKey, $runId, self::tag($run, 'parent_run_id'), self::tag($run, 'root_run_id'), $agent, self::tag($run, 'turn_id'))
            : new RunReaped($sessionKey, $runId, self::tag($run, 'parent_run_id'), self::tag($run, 'root_run_id'), $agent, self::tag($run, 'turn_id'), $reason);
        event($event);

        return new ReapDecision($sessionKey, $runId, 'reaped', $reason);
    }

    /** @return array<string, mixed>|null */
    private function storedRun(string $sessionKey): ?array
    {
        $state = $this->ephemeral->get($sessionKey.':ephemeral');

        return is_array($state) && is_array($state['run'] ?? null) ? $state['run'] : null;
    }

    /**
     * Whether the run is parked on a person, untouched: it asked an approval
     * nobody has decided, and none of its decided approvals has been acted
     * on ({@see Session::untouchedPark()}). Only such a run is never reaped.
     * A run that acted on any decision is ended, and marked, failed once it
     * is dead, however many of its approvals are still pending: a decision
     * into it never runs on a later turn. A run whose approvals are all
     * decided waits on no person, so it is not parked either.
     */
    private function parkedOn(?int $threadId, string $sessionKey, string $runId): bool
    {
        $thread = $threadId === null ? null : Thread::query()->find($threadId);

        return $thread instanceof Thread && Session::untouchedPark($thread, $this->durable, $sessionKey, $runId, false);
    }

    /**
     * The G-285 cancel flag as Session::cancelRequestedFor() reads it: the
     * session's own flag, or the run tree the run began in.
     */
    private function cancelRequested(string $sessionKey, string $runId): bool
    {
        $flags = $this->durable->get($sessionKey.':cancel');
        if (is_array($flags['runs'] ?? null) && array_key_exists($runId, $flags['runs'])) {
            return true;
        }
        $trees = $this->durable->get($sessionKey.':run-trees');
        $tree = is_array($trees['runs'] ?? null) && is_array($trees['runs'][$runId] ?? null) ? ($trees['runs'][$runId]['tree'] ?? null) : null;

        return is_array($tree) && is_string($tree['session'] ?? null) && is_string($tree['run'] ?? null)
            && is_array($this->durable->get($tree['session'].':run-tree:'.$tree['run'].':cancelled'));
    }

    /** @param array<string, mixed>|null $run */
    private static function tag(?array $run, string $key): ?string
    {
        return is_array($run) && is_string($run[$key] ?? null) ? $run[$key] : null;
    }
}
