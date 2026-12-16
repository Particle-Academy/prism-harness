<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

use Closure;

/**
 * The default {@see RunProbe}: reads /proc on Linux. Anywhere else, or for a
 * run whose start identity was not recorded, it answers `unknown`.
 *
 * The reads are injectable so the identity rules are tested without a real
 * process table: `$startTicks(pid)` (null when no such process is visible),
 * `$identity()` (this process's own start identity) and `$pidsHidden()`
 * (whether /proc hides other users' processes from this one).
 *
 * A pid this process cannot see is a death signal ONLY when /proc shows it
 * every process. Under `hidepid`, another user's live worker is invisible,
 * so its absence answers `unknown`, never `gone`. With an injected
 * `$startTicks` and no `$pidsHidden`, the table is taken to show everything.
 */
final class ProcRunProbe implements RunProbe
{
    /**
     * @param  (Closure(int): ?string)|null  $startTicks
     * @param  (Closure(): ?string)|null  $identity
     * @param  (Closure(): bool)|null  $pidsHidden
     */
    public function __construct(
        private readonly ?Closure $startTicks = null,
        private readonly ?Closure $identity = null,
        private readonly ?Closure $pidsHidden = null,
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
        if ($ticks === null) {
            $hidden = $this->pidsHidden !== null ? (bool) ($this->pidsHidden)() : ($this->startTicks === null && ProcessIdentity::pidsHidden());
            if ($hidden) {
                // Invisible is not gone: /proc hides other users' processes.
                return 'unknown';
            }
        }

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
