<?php

declare(strict_types=1);

namespace Prism\Harness\Tools;

use Closure;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;

/**
 * A tool whose calls are put to an authorization check first (see
 * AuthorizedTool). It stands in for the tool exactly (see DelegatingTool):
 * an allowed call reaches the tool's own handle() with core's arguments, and
 * its return value, ToolError or exception comes back unchanged.
 *
 * @internal
 */
final class GuardedTool extends DelegatingTool
{
    private CallCheck $check;

    /**
     * @param  (Closure(array<string, mixed>): (string|null))|CallCheck  $check  asked for each call before it reaches the tool
     */
    public static function of(Tool $tool, Closure|CallCheck $check): ?Tool
    {
        if (! self::canWrap($tool)) {
            return null;
        }
        $guarded = new self;
        $guarded->adopt($tool);
        $guarded->check = $check instanceof CallCheck ? $check : new CallCheck($check);

        return $guarded;
    }

    /** The policies in front of the tool's calls. */
    public function check(): CallCheck
    {
        return $this->check;
    }

    public function handle(...$args): string|ToolOutput|ToolError
    {
        return $this->check->answer($args) ?? $this->check->whileAllowed($this->inner, $args, fn (): string|ToolOutput|ToolError => $this->inner->handle(...$args));
    }
}
