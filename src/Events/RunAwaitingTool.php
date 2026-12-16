<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A run parked on tools that outlast its turn (G-391.6 A). The session takes
 * no new message until each call completes or reaches its deadline. Never a
 * capability, never a hash: ids and the earliest deadline only.
 */
final readonly class RunAwaitingTool extends HarnessEvent
{
    /** @param list<string> $toolCallIds */
    public function __construct(
        string $sessionKey,
        string $runId,
        public array $toolCallIds,
        public int $deadlineAt,
        ?string $parentRunId = null,
        ?string $rootRunId = null,
        ?string $harnessAgent = null,
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
