<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A run asked the model again after a blank end_turn (G-391.3): one per
 * continuation, before it is sent. It carries NO text, the model's or the
 * continuation's; `attempt` of `max` says how far the bounded loop has gone.
 */
final readonly class RunContinued extends HarnessEvent
{
    public function __construct(
        string $sessionKey,
        string $runId,
        public string $reason,
        public int $attempt,
        public int $max,
        ?string $parentRunId = null,
        ?string $rootRunId = null,
        ?string $harnessAgent = null,
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
