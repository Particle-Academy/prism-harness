<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

use Closure;

/**
 * The default {@see RunProbe}: reads /proc on Linux. Anywhere else, or for a
 * run whose start identity was not recorded, it answers `unknown`.
 *
 * The two reads are injectable so the identity rules are tested without a
 * real process table: `$startTicks(pid)` (null when no such process is
 * visible) and `$identity()` (this process's own start identity).
 */
final class ProcRunProbe implements RunProbe
{
    /**
     * @param  (Closure(int): ?string)|null  $startTicks
     * @param  (Closure(): ?string)|null  $identity
     */
    public function __construct(
        private readonly ?Closure $startTicks = null,
        private readonly ?Closure $identity = null,
    ) {}

    public function status(RunOwner $owner): string
    {
        $recorded = $owner->processStartedAt;
        $mine = $this->identity !== null ? ($this->identity)() : ProcessIdentity::startIdentity(ProcessIdentity::current()->pid);
        if ($recorded === null || $mine === null) {
            return 'unknown';
        }
        // linux:<boot>:<pid namespace>:<ticks>, compared part by part.
        $theirs = self::parts($recorded);
        $ours = self::parts($mine);
        if ($theirs === null || $ours === null) {
            return 'unknown';
        }
        if ($theirs[2] !== $ours[2]) {
            // Another PID namespace (another container): its PIDs mean nothing here.
            return 'unknown';
        }
        if ($theirs[1] !== $ours[1]) {
            // The machine has rebooted since: every process of that boot is gone.
            return 'gone';
        }
        $ticks = $this->startTicks !== null ? ($this->startTicks)($owner->pid) : ProcessIdentity::startTicks($owner->pid);

        // No such PID, or the PID now names a process that started at
        // another time: the owner is gone either way.
        return $ticks === $theirs[3] ? 'alive' : 'gone';
    }

    /** @return array{1: string, 2: string, 3: string}|null boot id, pid namespace, start ticks */
    private static function parts(string $identity): ?array
    {
        if (preg_match('/\Alinux:([0-9a-f-]{36}):(pid:\[[0-9]{1,20}\]):([0-9]{1,20})\z/D', $identity, $match) !== 1) {
            return null;
        }

        return [1 => $match[1], 2 => $match[2], 3 => $match[3]];
    }
}
