<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A held tool call settled, and its result is now recorded (G-391.6 A).
 * Fired once per held call, when the step that held it is recorded.
 *
 * `completedBy` is WHO COMPLETED IT (G-489), a trust property: the actor the
 * host supplied on the completing call (`Session::completeTool()` or
 * `expirePendingTools()` with a `RunContext` naming one), or `host` when the
 * call named none, and for calls settled by a cancel or by expiry on a
 * request. Never a value the model, the tool's output, the job or the turn
 * that went pending asserted.
 */
final readonly class PendingToolSettled extends HarnessEvent
{
    public function __construct(
        string $sessionKey,
        string $runId,
        ?string $parentRunId,
        ?string $rootRunId,
        ?string $harnessAgent,
        public ?string $turnId,
        public ?string $toolCallId,
        public string $toolName,
        /** `done`, `expired` or `cancelled`. */
        public string $status,
        public string $completedBy,
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
