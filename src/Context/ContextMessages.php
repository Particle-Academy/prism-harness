<?php

declare(strict_types=1);

namespace Prism\Harness\Context;

use Prism\Harness\Support\TurnMessages;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use WeakMap;

/**
 * The volatile-context system messages a run placed in its request (G-391.2).
 *
 * They are sent and never recorded: context is computed per turn, and a thread
 * that kept it would replay last turn's memory as if it were conversation.
 * Marked by identity, the way {@see TurnMessages}
 * marks a turn's prompt, because core needs a plain SystemMessage (its maps
 * match on the exact class).
 *
 * @internal
 */
final class ContextMessages
{
    /** @var WeakMap<Message, true>|null */
    private static ?WeakMap $context = null;

    public static function of(string $text): SystemMessage
    {
        self::$context ??= new WeakMap;
        $message = new SystemMessage($text);
        self::$context[$message] = true;

        return $message;
    }

    public static function isContext(Message $message): bool
    {
        return self::$context !== null && isset(self::$context[$message]);
    }

    /**
     * @param  iterable<Message>  $messages
     * @return list<Message>
     */
    public static function without(iterable $messages): array
    {
        $kept = [];
        foreach ($messages as $message) {
            if (! self::isContext($message)) {
                $kept[] = $message;
            }
        }

        return $kept;
    }
}
