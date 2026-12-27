<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\DelegatingTool;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;

/**
 * A tool that tells a {@see ResolutionRecorder} what each of its calls returned.
 *
 * It stands in for the tool exactly (see DelegatingTool), and its handle()
 * reports the wrapped tool's return value after the call, unchanged. A call
 * that throws reports nothing.
 *
 * @internal
 */
final class ObservedTool extends DelegatingTool
{
    private ResolutionRecorder $recorder;

    /** The tool, watched; null when it cannot be stood in for exactly. */
    public static function of(Tool $tool, ResolutionRecorder $recorder): ?Tool
    {
        if (! self::canWrap($tool)) {
            return null;
        }
        $observed = new self;
        $observed->adopt($tool);
        $observed->recorder = $recorder;

        return $observed;
    }

    public function handle(...$args): string|ToolOutput|ToolError
    {
        return Session::whileRunning(fn (): string|ToolOutput|ToolError => $this->observed($args));
    }

    /** @param  array<int|string, mixed>  $args */
    private function observed(array $args): string|ToolOutput|ToolError
    {
        // The policies, then the write-ahead started row, before the call runs.
        $output = $this->recorder->starting($this->inner->name(), $args, fn (): bool => $this->admitsCall($args), $this->stillAdmitsCall(...));
        if ($output !== null) {
            $this->dropsCall();
            $this->recorder->completed($this->inner->name(), $args, $output);

            // As a plain text it would be told as the result of a call that ran.
            return new ToolError($output);
        }
        $output = $this->inner->handle(...$args);
        $this->recorder->completed($this->inner->name(), $args, $output);

        return $output;
    }
}
