<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * Thrown before a request is sent when its tool results cannot be paired
 * with its calls one to one: an id a message calls k times answered by more
 * than k results, or by some but fewer than k; a result paired with a call
 * whose id another call of its step shares that names another tool or
 * carries other arguments; or a result naming a call of an earlier message.
 * Also thrown when a request would carry a tool call id twice and cannot be
 * sent under wire ids (it carries a prompt or a thread beside its messages).
 * Nothing is sent.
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

    public static function unsendable(): self
    {
        return new self('This request would send a tool call id twice and cannot be sent under ids of its own, so it was not sent.');
    }
}
