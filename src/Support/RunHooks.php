<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunContext;
use WeakMap;

/**
 * What the runtime asks of a run's model loop and of its ungated tools
 * (G-387 round 16): the two points core gives no hook for.
 *
 *  - Before each model step: a run takes no further model step once a newer
 *    step on its session, written by anyone else, waits on approval (a tool's
 *    own nested send, or the host, parked the session after the run read
 *    it). Its answer would replace the step a caller was just told is
 *    waiting. It ends `parked_elsewhere` ({@see RunNotPermitted::parkedElsewhere()}).
 *  - Before each UNGATED call core runs inside a model step: the write-ahead
 *    journal row ({@see StepRows::JOURNAL}), because that step is not stored
 *    yet. An approved call has its own started row, written by the resolver.
 *  - At both: the run's session lease is renewed, while it still holds
 *    ({@see Session::renewRunLease()}). A run whose
 *    lease lapsed or was taken takes no further step and runs no further call.
 *
 * Attached by the runtime to the RunContext it hands its loop, detached when
 * the run ends; a loop or a tool of a run nothing attached to does nothing
 * here.
 *
 * @internal
 */
final class RunHooks
{
    /** @var WeakMap<RunContext, string>|null */
    private static ?WeakMap $runs = null;

    /** @var array<string, array{journal: Closure(string, array<array-key, mixed>): void, halted: Closure(): bool, renew: Closure(): void, lease: Closure(): (array{key: string, token: string}|null), generating: int, started: int}> */
    private static array $hooks = [];

    /**
     * @param  Closure(string, array<array-key, mixed>): void  $journal
     * @param  Closure(): bool  $halted
     * @param  Closure(): void  $renew  renews the run's lease, or throws
     * @param  Closure(): (array{key: string, token: string}|null)  $lease  the run's lease, while held
     * @return Closure(): void detaches
     */
    public static function attach(RunContext $run, string $runId, Closure $journal, Closure $halted, Closure $renew, Closure $lease): Closure
    {
        self::$runs ??= new WeakMap;
        self::$runs[$run] = $runId;
        // A subagent's run holds its own session while its parent's turn waits
        // on it as one tool call: each of its renewals then renews the
        // parent's lease (and so up the tree), each one conditional, so a
        // child of many short steps never costs its parent the session, and a
        // child whose parent lost it takes no further step. A refusal stops
        // the climb: nothing above a lapsed or retaken lease is renewed.
        $parent = $run->parentRunId === null ? null : (self::$hooks[$run->parentRunId]['renew'] ?? null);
        if ($parent !== null) {
            $own = $renew;
            $renew = static function () use ($parent, $own): void {
                $own();
                $parent();
            };
        }
        self::$hooks[$runId] = ['journal' => $journal, 'halted' => $halted, 'renew' => $renew, 'lease' => $lease, 'generating' => 0, 'started' => 0];

        return static function () use ($runId): void {
            unset(self::$hooks[$runId]);
        };
    }

    /**
     * The lease run `$runId` holds, while it is attached and holds one.
     *
     * @return array{key: string, token: string}|null
     */
    public static function leaseOf(string $runId): ?array
    {
        $hooks = self::$hooks[$runId] ?? null;

        return $hooks === null ? null : ($hooks['lease'])();
    }

    /**
     * Before a model step of `$run`: refused when a newer step on its
     * session waits on approval.
     *
     * @throws RunNotPermitted parked_elsewhere
     * @throws SessionLockLost the run no longer holds its session
     */
    public static function beforeModelStep(RunContext $run): void
    {
        $runId = self::$runs[$run] ?? null;
        $hooks = $runId === null ? null : (self::$hooks[$runId] ?? null);
        if ($hooks === null) {
            return;
        }
        ($hooks['renew'])();
        if (($hooks['halted'])()) {
            throw RunNotPermitted::parkedElsewhere();
        }
    }

    /**
     * Whether run `$runId` may no longer write a turn (G-387 round 17, item
     * 3): a newer step on its session, written by anyone else after the run
     * read it, waits on approval. False for a run nothing attached to.
     */
    public static function halted(string $runId): bool
    {
        $hooks = self::$hooks[$runId] ?? null;

        return $hooks !== null && ($hooks['halted'])();
    }

    /**
     * Mark `$run`'s model call as in progress: core runs its ungated calls
     * inside it. The closure ends it.
     *
     * @return Closure(): void
     */
    public static function generating(RunContext $run): Closure
    {
        $runId = self::$runs[$run] ?? null;
        if ($runId === null || ! isset(self::$hooks[$runId])) {
            return static function (): void {};
        }
        self::$hooks[$runId]['generating']++;
        $done = false;

        return static function () use ($runId, &$done): void {
            if (! $done && isset(self::$hooks[$runId])) {
                self::$hooks[$runId]['generating']--;
            }
            $done = true;
        };
    }

    /**
     * Before an ungated call of run `$runId` runs inside a model step: its
     * journal row.
     *
     * @param  array<array-key, mixed>  $arguments
     *
     * @throws SessionLockLost the run no longer holds its session; the call does not run
     */
    public static function beforeUngatedCall(?string $runId, string $toolName, array $arguments): void
    {
        $hooks = $runId === null ? null : (self::$hooks[$runId] ?? null);
        if ($hooks !== null) {
            ($hooks['renew'])();
            // Counted before it runs, whatever happens next (G-391.6): a step
            // whose attempt started a tool is never asked again elsewhere.
            self::$hooks[$runId]['started']++;
        }
        if ($hooks !== null && $hooks['generating'] > 0) {
            ($hooks['journal'])($toolName, $arguments);
        }
    }

    /**
     * How many guarded calls of `$run` have started so far (G-391.6). A
     * step's attempt that moved this never falls back: what ran is not run
     * again by asking another model for the same step.
     */
    public static function callsStarted(RunContext $run): int
    {
        $runId = self::$runs[$run] ?? null;

        return $runId === null ? 0 : (self::$hooks[$runId]['started'] ?? 0);
    }

    /**
     * Whether run `$runId` is inside a model step right now (G-391.6 A):
     * only an ungated call core runs inside one may go pending.
     */
    public static function generatingRun(string $runId): bool
    {
        return (self::$hooks[$runId]['generating'] ?? 0) > 0;
    }

    /** Whether `$run` is a run the runtime attached hooks to (G-391.6). */
    public static function runIdOf(RunContext $run): ?string
    {
        $runId = self::$runs[$run] ?? null;

        return $runId !== null && isset(self::$hooks[$runId]) ? $runId : null;
    }
}
