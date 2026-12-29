<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Support\ToolResultText;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;

/**
 * A tool's result that cannot be serialised (bytes that are not UTF-8, in
 * its text, in a ToolOutput's result or in an artifact) is the tool FAILING,
 * with one fixed message, and nothing of the value is kept: it could not be
 * stored, so a started call would otherwise be left with no outcome, read
 * back as interrupted. The message is the one core gives such a result: the
 * tool ran, and running it again may repeat what it did.
 *
 * Where the harness wraps a tool's handler ({@see self::output()}), the
 * value becomes a ToolError before core sees it, so the model is sent the
 * same message the thread stores. Only a tool's own return: a host's result
 * holding such a value is refused, never stored as a failure
 * ({@see HostValues::assertSerialisable()}).
 *
 * @internal
 */
final class UnserialisableResult
{
    public static function output(string|ToolOutput|ToolError $output): string|ToolOutput|ToolError
    {
        $value = match (true) {
            is_string($output) => $output,
            $output instanceof ToolOutput => [$output->result, array_map(static fn (Artifact $artifact): array => $artifact->toArray(), $output->artifacts)],
            default => $output->message,
        };

        return json_encode($value) === false ? new ToolError(ToolResultText::NOT_SHOWN) : $output;
    }
}
