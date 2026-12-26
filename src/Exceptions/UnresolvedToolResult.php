<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * A tool result row a host recorded answers no call of the conversation, so
 * no provider could pair it with anything. It was refused and nothing was
 * written.
 */
final class UnresolvedToolResult extends RuntimeException implements HasErrorCode
{
    public static function recorded(): self
    {
        return new self('A recorded tool result answers no call of the conversation, so nothing was written.');
    }

    #[\Override]
    public function code(): string
    {
        return 'unresolved_tool_result';
    }
}
