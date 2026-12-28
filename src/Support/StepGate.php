<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

/**
 * Whether the streamed step in progress was refused because one of its calls
 * names a tool the turn does not offer (see StepCallIds::observe()). While it
 * is, none of the step's calls runs or asks approval: each answers with
 * {@see GatedStepTool::NOT_RUN}. Cleared at every step boundary.
 *
 * @internal
 */
final class StepGate
{
    public bool $refused = false;

    /** @param  string|null  $runId  the run a refused call's answer is recorded as a refusal of */
    public function __construct(public readonly ?string $runId = null) {}
}
