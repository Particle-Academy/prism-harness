<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A skill the run read brought tools into its offer mid-turn (G-391.4).
 *
 * Only ever tools the run was authorised to offer when it started: the
 * skill's declared tools that went through the same resolution, approval
 * gating and authorisation as the rest of the offer, and were held back
 * until the skill was read. Fired when the next provider request offers
 * them.
 */
final readonly class ToolsActivated extends HarnessEvent
{
    /**
     * @param  list<string>  $names
     */
    public function __construct(
        string $sessionKey,
        string $runId,
        public string $skill,
        public array $names,
        ?string $parentRunId = null,
        ?string $rootRunId = null,
        ?string $harnessAgent = null,
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
