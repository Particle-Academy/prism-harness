<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

use Illuminate\Support\Facades\Log;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Events\RunIndexOverflowed;
use Throwable;

/**
 * The sessions with a `running` run, for the reaper to look at (G-391.5).
 * Kept in the durable store only when an installation id is configured, so a
 * host that does not reap pays nothing for it.
 *
 * An entry is a CANDIDATE, never evidence: the reaper re-reads the run record
 * itself, under the session lock, before it ends anything.
 *
 * @internal
 */
final class RunIndex
{
    public const KEY = 'prism-harness:runs:running';

    /**
     * Bounded: a host with more running runs than this reaps the newest it
     * indexed. Never silently: every entry the cap drops is counted under
     * DROPPED_KEY, and the next sweep announces the count once
     * ({@see RunIndexOverflowed}).
     */
    public const MAX = 5000;

    /**
     * The log key of a run that could not be indexed: such a run is never
     * reaped. Logged at warning with `session_key`, `run_id` and `error` (the
     * exception's class only, never its message). Hosts should alert on it.
     */
    public const WRITE_FAILED_LOG = 'prism-harness.run_index_write_failed';

    /** {count: int}: entries the cap dropped since a sweep last announced them. */
    public const DROPPED_KEY = 'prism-harness:runs:running:dropped';

    public static function add(SessionStore $store, string $sessionKey, string $runId, ?int $threadId, ?string $agent = null): void
    {
        self::change($store, static function (array $index) use ($store, $sessionKey, $runId, $threadId, $agent): array {
            unset($index[$sessionKey]);
            $index[$sessionKey] = ['run' => $runId, 'thread' => $threadId, 'agent' => $agent];
            $dropped = count($index) - self::MAX;
            if ($dropped > 0) {
                // Under the index lock, so no drop is ever lost to a race.
                $store->put(self::DROPPED_KEY, ['count' => self::dropped($store) + $dropped]);
            }

            return array_slice($index, -self::MAX, preserve_keys: true);
        }, static function (Throwable $failure) use ($sessionKey, $runId): void {
            Log::warning(self::WRITE_FAILED_LOG, ['session_key' => $sessionKey, 'run_id' => $runId, 'error' => $failure::class]);
        });
    }

    /** Drop the entry, only while it still names this run. */
    public static function remove(SessionStore $store, string $sessionKey, string $runId): void
    {
        self::removeMany($store, [$sessionKey => $runId]);
    }

    /**
     * Drop each entry, only while it still names its run: one write for the
     * lot, so a sweep over a full index costs one rewrite, not one per run.
     *
     * @param  array<string, string>  $runs  session key => run id
     */
    public static function removeMany(SessionStore $store, array $runs): void
    {
        if ($runs === []) {
            return;
        }
        self::change($store, static function (array $index) use ($runs): array {
            foreach ($runs as $sessionKey => $runId) {
                if (is_array($index[$sessionKey] ?? null) && ($index[$sessionKey]['run'] ?? null) === $runId) {
                    unset($index[$sessionKey]);
                }
            }

            return $index;
        });
    }

    /** How many entries the cap has dropped since they were last taken. */
    public static function dropped(SessionStore $store): int
    {
        $count = $store->get(self::DROPPED_KEY)['count'] ?? 0;

        return is_int($count) && $count > 0 ? $count : 0;
    }

    /** Take (read and reset) the dropped count, under the index lock. 0 when it cannot be read. */
    public static function takeDropped(SessionStore $store): int
    {
        try {
            return $store->withLock(self::KEY, static function () use ($store): int {
                $count = self::dropped($store);
                if ($count > 0) {
                    $store->put(self::DROPPED_KEY, ['count' => 0]);
                }

                return $count;
            }, 10, 5);
        } catch (Throwable $failure) {
            report($failure);

            return 0;
        }
    }

    /** @return array<string, array{run: string, thread: ?int, agent: ?string}> */
    public static function all(SessionStore $store): array
    {
        $index = $store->get(self::KEY) ?? [];
        $entries = [];
        foreach ($index as $sessionKey => $entry) {
            if (is_array($entry) && is_string($entry['run'] ?? null)) {
                $thread = $entry['thread'] ?? null;
                $agent = $entry['agent'] ?? null;
                $entries[(string) $sessionKey] = ['run' => $entry['run'], 'thread' => is_int($thread) ? $thread : null, 'agent' => is_string($agent) ? $agent : null];
            }
        }

        return $entries;
    }

    /**
     * @param  \Closure(array<string, mixed>): array<string, mixed>  $change
     * @param  (\Closure(Throwable): void)|null  $failed  how a failure is told; report() when null
     */
    private static function change(SessionStore $store, \Closure $change, ?\Closure $failed = null): void
    {
        try {
            $store->withLock(self::KEY, function () use ($store, $change): void {
                $index = $store->get(self::KEY) ?? [];
                $store->put(self::KEY, $change($index));
            }, 10, 5);
        } catch (Throwable $failure) {
            // The index is a candidate list for the reaper, never the run's
            // own state: failing to keep it never fails the run. A run missing
            // from it is simply not reaped.
            $failed !== null ? $failed($failure) : report($failure);
        }
    }
}
