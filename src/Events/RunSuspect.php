<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A `running` run's lease has expired, and there is NO positive death signal
 * for its worker (G-391.5). It is reported, never ended: a worker blocked on
 * a long tool, or a host whose heartbeat is live, may still finish it.
 *
 * `reason`: `process_alive`, `process_unknown` (same host), `host_live` or
 * `host_unknown` (another host). Fired by each reaper sweep that finds it.
 */
final readonly class RunSuspect extends HarnessEvent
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
