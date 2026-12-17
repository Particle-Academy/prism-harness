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
 * that went pending asserted. It is the stamp the harness wrote on the call
 * when it settled, kept in the session store beside the call's result: the
 * store is trusted for one as for the other, and nothing else in it (a value
 * on a call still pending, the resume, the record) is read as an actor.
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
