<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use InvalidArgumentException;
use Prism\Harness\Contracts\HasErrorCode;

/**
 * A tool was registered under a name with no visible character: empty, or
 * made only of the invisible characters a call id is judged empty by. No
 * call could name it apart from another, so it is not registered.
 */
final class InvalidToolName extends InvalidArgumentException implements HasErrorCode
{
    public static function registered(): self
    {
        return new self('A tool name must have a visible character, so the tool was not registered.');
    }

    #[\Override]
    public function code(): string
    {
        return 'invalid_tool_name';
    }
}
