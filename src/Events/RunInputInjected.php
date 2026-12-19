<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A person's message, injected while the run was working, was delivered to
 * the model at a step boundary (G-391.4).
 *
 * Fired once per message, AFTER the message is recorded in the thread and
 * before the provider request that carries it. It names the step the message
 * followed and nothing else: never the text, which is the person's content
 * and is in the thread for anyone allowed to read it.
 */
final readonly class RunInputInjected extends HarnessEvent
{
    public function __construct(
        string $sessionKey,
        string $runId,
        /** The number of model steps the run had taken when the message was delivered. */
        public int $step,
        ?string $parentRunId = null,
        ?string $rootRunId = null,
        ?string $harnessAgent = null,
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
