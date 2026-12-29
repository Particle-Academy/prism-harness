<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Tools\CanonicalJson;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * Whether a call the application recorded is one the conversation holds
 * already: it has the id, the tool and the arguments of a call of an earlier
 * row. The call id of OpenAI's Responses format is not compared. An
 * approval of such a call starts nothing.
 *
 * @internal
 */
final class CopiedCalls
{
    /** Whether `$call` is `$earlier` again. A call without an id is never one. */
    public static function same(ToolCall $call, ToolCall $earlier): bool
    {
        return $call->id !== '' && $call->id === $earlier->id && $call->name === $earlier->name
            && self::arguments($call) === self::arguments($earlier);
    }

    /** The arguments as they would run; those that cannot run, as they were given. */
    private static function arguments(ToolCall $call): string
    {
        return CanonicalJson::digest($call->hasMalformedArguments() ? ['$raw' => $call->arguments] : $call->arguments());
    }
}
