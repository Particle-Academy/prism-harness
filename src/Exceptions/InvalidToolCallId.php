<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Support\EmptyCallId;
use RuntimeException;

/**
 * A provider step gave one of its tool calls an empty id: no characters, or
 * only characters from the set {@see EmptyCallId}
 * counts as empty. Such an id pairs no result with its call. The step is
 * refused when the harness receives it, and the run ends. A
 * streamed step is refused before any of its calls runs. A stored step
 * holding one is refused, with nothing sent.
 */
final class InvalidToolCallId extends RuntimeException implements HasErrorCode
{
    public static function inStep(): self
    {
        return new self('A provider step gave one of its tool calls an empty id, so the run ended there.');
    }

    public static function stored(): self
    {
        return new self('A stored step of the conversation holds an empty tool call id, so nothing was sent. Recover the thread to clear it.');
    }

    /** Core's own refusal of an empty id, kept as the previous exception. */
    public static function from(\Throwable $refused): self
    {
        return new self('Core refused a tool call or result with an empty id, so the run ended there.', 0, $refused);
    }

    #[\Override]
    public function code(): string
    {
        return 'invalid_tool_call_id';
    }
}
