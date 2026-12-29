<?php

declare(strict_types=1);

namespace Prism\Harness\Tools;

use Closure;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;

/**
 * A tool that needs approval, asked once more right before each of its calls:
 * a call neither a person nor the host's tool policy let through does not run.
 * It stands in for the tool exactly (see DelegatingTool): a call that may run
 * reaches the tool's own handle() with core's arguments, and its return
 * value, ToolError or exception comes back unchanged.
 *
 * @internal
 */
final class GatedTool extends DelegatingTool
{
    /** @var Closure(array<array-key, mixed>): ?string */
    private Closure $refuses;

    /** @param  Closure(array<array-key, mixed>): ?string  $refuses  asked for each call right before it runs: null lets it run, a text is what it reads instead */
    public static function of(Tool $tool, Closure $refuses): self
    {
        $gated = new self;
        $gated->adopt($tool);
        $gated->refuses = $refuses;

        return $gated;
    }

    public function handle(...$args): string|ToolOutput|ToolError
    {
        return ($this->refuses)($args) ?? $this->inner->handle(...$args);
    }
}
