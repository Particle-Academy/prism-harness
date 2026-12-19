<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A run reached an end state.
 *
 * `$finishReason` is carried verbatim rather than reduced to success/failure,
 * because `pause` — a run waiting on a human — is neither, and an application
 * that cannot tell it apart from `stop` will either lose the prompt to approve
 * or report finished work as stalled.
 */
final readonly class RunFinished extends HarnessEvent
{
    public function __construct(
        string $sessionKey,
        string $runId,
        public string $finishReason,
        public int $steps,
        public bool $awaitingApproval,
        ?string $parentRunId = null,
        ?string $rootRunId = null,
        ?string $harnessAgent = null,
        /**
         * What the host must do with the run (G-391.3): `completed`, `empty`,
         * `awaiting_approval`, `max_steps`, `max_tokens`, `refusal`.
         * `$finishReason` reads `empty` on an empty run, never `stop`.
         */
        public string $outcome = 'completed',
        /** Normalised provider truth: end_turn, max_tokens, max_turn_requests, refusal. */
        public ?string $stopReason = null,
        /** The provider's own stop reason, raw. */
        public ?string $providerStopReason = null,
        /** Blank end_turn continuations the run took. */
        public int $blankContinuations = 0,
        /** Injected messages (G-391.4) still undelivered when the run ended; the next turn opens with them. */
        public int $injectionsCarried = 0,
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
