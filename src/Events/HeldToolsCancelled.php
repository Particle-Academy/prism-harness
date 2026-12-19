<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * The pending tool calls a run held were cancelled after the run had already
 * ended, failed or completed (G-391.6): what was cancelled is the held tools,
 * not the run, which keeps the status it ended with. Closes the pair its
 * {@see RunCancelRequested} (state `ended_holding`) opened. Never
 * {@see RunCancelled}, which replaces a run's end (G-285) and this run's end
 * was already announced.
 *
 * Fired once the held calls are settled, with the ids of the calls (each the
 * provider's tool call id) that were still pending.
 */
final readonly class HeldToolsCancelled extends HarnessEvent
{
    /** @param list<string> $toolCallIds */
    public function __construct(
        string $sessionKey,
        string $runId,
        ?string $parentRunId = null,
        ?string $rootRunId = null,
        ?string $harnessAgent = null,
        public ?string $turnId = null,
        public array $toolCallIds = [],
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
