<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\InconsistentHostValue;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolError;
use Prism\Prism\ValueObjects\ToolOutput;
use Prism\Prism\ValueObjects\ToolResult;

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
 * A returned artifact whose serialised form disagrees with its own
 * properties is the tool failing the same way, with the bare
 * inconsistent_host_value message ({@see HostValues::artifacts()}); a host's
 * result holding one is refused with that code.
 *
 * @internal
 */
final class UnserialisableResult
{
    public const MESSAGE = "The tool's result could not be serialised, so it was not recorded.";

    public static function output(string|ToolOutput|ToolError $output): string|ToolOutput|ToolError
    {
        if (! $output instanceof ToolOutput) {
            return json_encode(is_string($output) ? $output : $output->message) === false ? new ToolError(self::MESSAGE) : $output;
        }

        // Each artifact's metadata resolved ONCE into a plain copy, before
        // anything encodes it: the copy runs no code, so what is checked
        // here is what core sends and the thread stores.
        $artifacts = JsonCarried::artifacts($output->artifacts);
        if ($artifacts === null) {
            return new ToolError(self::MESSAGE);
        }

        // An artifact whose serialised form says other than its properties
        // is the tool failing, with the bare inconsistent_host_value message:
        // the model is sent, and the thread stores, that text and nothing of
        // the artifact.
        try {
            HostValues::artifacts($output->artifacts, $artifacts);
        } catch (InconsistentHostValue $refused) {
            return new ToolError($refused->getMessage());
        }

        // Measured against the row it is stored in, not the bare value: the
        // row holds the metadata inside its own containers, so a value JSON
        // carries alone can still be too deep for the row to store or read.
        $row = MessageMapper::toArray(new ToolResultMessage([new ToolResult('', '', [], $output->result, null, $artifacts)]));

        return StoredPayload::fits($row) ? new ToolOutput($output->result, $artifacts) : new ToolError(self::MESSAGE);
    }
}
