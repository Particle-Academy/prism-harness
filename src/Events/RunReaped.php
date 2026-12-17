<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * The run reaper ended a `running` run whose worker is provably dead
 * (G-391.5). Terminal, and fired INSTEAD of {@see RunFailed}: the run's
 * record reads status `failed`, failure `reaped`. A run whose cancel had been
 * requested ends cancelled instead, with {@see RunCancelled}.
 *
 * `reason` is the death signal: `process_gone` (same host: the recorded
 * {pid, process start} pair no longer exists), `host_expired` (another host
 * whose registry heartbeat lapsed) or `worker_gone` (a host supervisor
 * reported the worker gone).
 */
final readonly class RunReaped extends HarnessEvent
{
    public function __construct(
        string $sessionKey,
        string $runId,
        ?string $parentRunId = null,
        ?string $rootRunId = null,
        ?string $harnessAgent = null,
        public ?string $turnId = null,
        public string $reason = '',
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
