<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * Thrown before a request is sent when its tool results cannot be paired
 * with its calls one to one: an id a message calls k times answered by more
 * than k results, or by some but fewer than k, or a result naming a call of
 * an earlier message. Nothing is sent.
 *
 * The code is `duplicate_tool_call_id`; the message names no id.
 */
final class DuplicateToolCallId extends RuntimeException implements HasErrorCode
{
    public function code(): string
    {
        return 'duplicate_tool_call_id';
    }

    public static function ambiguous(): self
    {
        return new self('A tool result in this request cannot be paired with exactly one call, so the request was not sent.');
    }
}
