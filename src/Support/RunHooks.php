<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\ValueObjects\ToolDispatch;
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
 *  - Before each UNGATED call core dispatches inside a model step (core's
 *    pre-dispatch hook, {@see self::dispatchHook()}): the write-ahead journal
 *    row ({@see StepRows::JOURNAL}), because that step is not stored yet. An
 *    approved call has its own started row, written by the resolver.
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

    /** @var array<string, array{journal: Closure(string, array<array-key, mixed>): void, halted: Closure(): bool, generating: int}> */
    private static array $hooks = [];

    /**
     * @param  Closure(string, array<array-key, mixed>): void  $journal
     * @param  Closure(): bool  $halted
     * @return Closure(): void detaches
     */
    public static function attach(RunContext $run, string $runId, Closure $journal, Closure $halted): Closure
    {
        self::$runs ??= new WeakMap;
        self::$runs[$run] = $runId;
        self::$hooks[$runId] = ['journal' => $journal, 'halted' => $halted, 'generating' => 0];

        return static function () use ($runId): void {
            unset(self::$hooks[$runId]);
        };
    }

    /**
     * Before a model step of `$run`: refused when a newer step on its
     * session waits on approval.
     *
     * @throws RunNotPermitted parked_elsewhere
     */
    public static function beforeModelStep(RunContext $run): void
    {
        $runId = self::$runs[$run] ?? null;
        $hooks = $runId === null ? null : (self::$hooks[$runId] ?? null);
        if ($hooks !== null && ($hooks['halted'])()) {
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
     * Core's pre-dispatch hook for a run's generation (G-455, core 0.157):
     * called in the PARENT immediately before core dispatches each call,
     * in-process or in a concurrent child, Laravel MCP tools included, and
     * never for a call core does not dispatch (a step a client-executed tool
     * withholds, a malformed or unknown call, one waiting on approval). An
     * ungated call's write-ahead journal row is written here; a write that
     * throws stops the dispatch. A call the approval resolver runs (an
     * approval id) has its own started row and writes none here.
     *
     * @return Closure(ToolDispatch): ?string
     */
    public static function dispatchHook(string $runId): Closure
    {
        return static function (ToolDispatch $dispatch) use ($runId): ?string {
            if ($dispatch->approvalId === null) {
                self::beforeUngatedCall($runId, $dispatch->toolName, $dispatch->arguments);
            }

            return null;
        };
    }

    /**
     * Before an ungated call of run `$runId` runs inside a model step: its
     * journal row.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public static function beforeUngatedCall(?string $runId, string $toolName, array $arguments): void
    {
        $hooks = $runId === null ? null : (self::$hooks[$runId] ?? null);
        if ($hooks !== null && $hooks['generating'] > 0) {
            ($hooks['journal'])($toolName, $arguments);
        }
    }
}
