<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;

/**
 * A tool's result that cannot be serialised (bytes that are not UTF-8, in
 * its text, in a ToolOutput's result or in an artifact) is the tool FAILING,
 * with one fixed message, and nothing of the value is kept: it could not be
 * stored, so a started call would otherwise be left with no outcome, read
 * back as interrupted.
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
    public const MESSAGE = "The tool's result could not be serialised, so it was not recorded.";

    public static function output(string|ToolOutput|ToolError $output): string|ToolOutput|ToolError
    {
        // An artifact's metadata JSON would write as something else (a
        // closure or a private property as `{}`) is checked first, at every
        // depth, before json_encode() runs any of its code.
        if ($output instanceof ToolOutput && ! self::metadataCarried($output->artifacts)) {
            return new ToolError(self::MESSAGE);
        }

        $value = match (true) {
            is_string($output) => $output,
            $output instanceof ToolOutput => [$output->result, array_map(static fn (Artifact $artifact): array => $artifact->toArray(), $output->artifacts)],
            default => $output->message,
        };

        return json_encode($value) === false ? new ToolError(self::MESSAGE) : $output;
    }

    /**
     * Whether every artifact's metadata is carried by JSON as itself.
     *
     * @param  array<array-key, mixed>  $artifacts
     */
    public static function metadataCarried(array $artifacts): bool
    {
        foreach ($artifacts as $artifact) {
            if ($artifact instanceof Artifact && ! JsonCarried::holds($artifact->metadata)) {
                return false;
            }
        }

        return true;
    }
}
