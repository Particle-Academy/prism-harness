<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

use Prism\Harness\Steps\RunStep;

/**
 * A run produced a step (G-282 A).
 *
 * Dispatched for every step of a streamed run, whether the caller iterates
 * `stream()` or `streamSteps()`. OBSERVATION ONLY: a listener that throws is
 * reported and the run carries on, because a broken renderer must never be
 * able to stop, or alter, the work it is rendering.
 *
 * `blank` is true only on a STEP_FINISH whose model step ended cleanly with
 * nothing in it: no visible text, no tool call (G-391.3). It sits on the event,
 * not in the step's data, so the RunStep wire contract is unchanged.
 */
final readonly class RunStepped extends HarnessEvent
{
    public function __construct(
        string $sessionKey,
        public RunStep $step,
        ?string $harnessAgent = null,
        public bool $blank = false,
    ) {
        parent::__construct($sessionKey, $step->runId, $step->parentRunId, $step->rootRunId, $harnessAgent);
    }
}
