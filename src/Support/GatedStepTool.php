<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Tools\DelegatingTool;
use Prism\Harness\Tools\ToolRefusals;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;

/**
 * A tool that runs only while its step is admitted (see StepGate). It
 * stands in for the tool exactly (see DelegatingTool). In a refused step it
 * runs nothing, asks no approval, is not left to the client and is not run
 * concurrently: it answers its call with NOT_RUN.
 *
 * @internal
 */
final class GatedStepTool extends DelegatingTool
{
    public const NOT_RUN = 'not run: the step was refused';

    private StepGate $gate;

    /**
     * Every tool, gated by `$gate`; null when one of them cannot be stood in
     * for exactly.
     *
     * @param  list<Tool>  $tools
     * @return list<Tool>|null
     */
    public static function all(array $tools, StepGate $gate): ?array
    {
        $gated = [];
        foreach ($tools as $tool) {
            if (! self::canWrap($tool)) {
                return null;
            }
            $wrapped = new self;
            $wrapped->adopt($tool);
            $wrapped->gate = $gate;
            $gated[] = $wrapped;
        }

        return $gated;
    }

    public function handle(...$args): string|ToolOutput|ToolError
    {
        if ($this->gate->refused) {
            // Recorded as a refusal, so the run step stream codes it
            // tool_call_refused.
            return ToolRefusals::record($this->gate->runId, $this->inner->name(), self::NOT_RUN);
        }

        return $this->inner->handle(...$args);
    }

    public function needsApproval(array $arguments = []): bool
    {
        return ! $this->gate->refused && $this->inner->needsApproval($arguments);
    }

    public function isClientExecuted(): bool
    {
        return ! $this->gate->refused && $this->inner->isClientExecuted();
    }

    public function isConcurrent(): bool
    {
        return ! $this->gate->refused && $this->inner->isConcurrent();
    }
}
