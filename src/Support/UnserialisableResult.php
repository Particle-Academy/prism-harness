<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;

/**
 * A tool's result that cannot be serialised (bytes that are not UTF-8, in
 * its text, in a ToolOutput's result or in an artifact) is the tool FAILING,
 * with one fixed message, and nothing of the value is kept: it could not be
 * stored, so a started call would otherwise be left with no outcome, read
 * back as interrupted.
 *
 *  - {@see self::output()}: where the harness wraps a tool's handler, the
 *    value becomes a ToolError before core sees it, so the model is sent the
 *    same message the thread stores.
 *  - {@see self::entry()}: at the storage boundary, for a tool the harness
 *    cannot wrap, the stored result is the same message.
 *
 * @internal
 */
final class UnserialisableResult
{
    public const MESSAGE = "The tool's result could not be serialised, so it was not recorded.";

    public static function output(string|ToolOutput|ToolError $output): string|ToolOutput|ToolError
    {
        $value = match (true) {
            is_string($output) => $output,
            $output instanceof ToolOutput => [$output->result, array_map(static fn (mixed $artifact): mixed => is_object($artifact) && method_exists($artifact, 'toArray') ? $artifact->toArray() : $artifact, $output->artifacts)],
            default => $output->message,
        };

        return json_encode($value) === false ? new ToolError(self::MESSAGE) : $output;
    }

    /**
     * A stored tool result entry, or the same entry with the fixed message
     * and no artifacts when it cannot be serialised.
     *
     * @param  array<array-key, mixed>  $entry
     * @return array<array-key, mixed>
     */
    public static function entry(array $entry): array
    {
        if (json_encode($entry) !== false) {
            return $entry;
        }

        return [...$entry, 'result' => self::MESSAGE, 'artifacts' => []];
    }
}
