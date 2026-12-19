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
 * The code is `duplicate_tool_call_id`. Where the refusal comes from a
 * stored row of the thread, it names that row by its position, and the call
 * id involved ({@see self::rowPosition()}, {@see self::callId()}); the
 * message then ends with the same reference. It never says what the row
 * holds.
 */
final class DuplicateToolCallId extends RuntimeException implements HasErrorCode
{
    private ?int $rowPosition = null;

    private ?string $callId = null;

    public function code(): string
    {
        return 'duplicate_tool_call_id';
    }

    /** The position in its thread of the stored row the refusal comes from, when known. */
    public function rowPosition(): ?int
    {
        return $this->rowPosition;
    }

    /** The call id involved, as stored, when the row is known. */
    public function callId(): ?string
    {
        return $this->callId;
    }

    public static function ambiguous(?int $rowPosition = null, ?string $callId = null): self
    {
        $message = 'A tool result in this request cannot be paired with exactly one call, so the request was not sent.';
        if ($rowPosition === null || $callId === null) {
            return new self($message);
        }
        $refusal = new self($message.' (stored row '.$rowPosition.', call '.$callId.')');
        $refusal->rowPosition = $rowPosition;
        $refusal->callId = $callId;

        return $refusal;
    }

    public static function unsendable(): self
    {
        return new self('This request would send a tool call id twice and cannot be sent under ids of its own, so it was not sent.');
    }
}
