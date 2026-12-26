<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * A provider step called a tool the turn did not offer, or a tool with an
 * empty name. The step is refused as a whole when the harness receives it,
 * and the run ends. A streamed step is refused before any of
 * its calls runs.
 */
final class UnavailableToolCall extends RuntimeException implements HasErrorCode
{
    public static function inStep(): self
    {
        return new self('A provider step called a tool this turn did not offer, so the run ended there.');
    }

    #[\Override]
    public function code(): string
    {
        return 'tool_not_available';
    }
}
