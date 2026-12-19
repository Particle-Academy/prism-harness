<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use WeakMap;

/**
 * Which stored row of a thread a message read from it, or one of its tool
 * results, came from: its position in the thread. Known only for what was
 * read from exactly one row; anything else has none.
 *
 * @internal
 */
final class StoredRows
{
    /** @var WeakMap<object, int>|null */
    private static ?WeakMap $positions = null;

    /** Records that `$message`, and each of its tool results, is the row at `$position`. */
    public static function read(Message $message, int $position): void
    {
        self::keep($message, $position);
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                self::keep($result, $position);
            }
        }
        if ($message instanceof AssistantMessage) {
            foreach ($message->toolCalls as $call) {
                self::keep($call, $position);
            }
        }
    }

    /** Records that `$copy` stands for the row `$original` came from, if any. */
    public static function follow(object $original, object $copy): void
    {
        $position = self::of($original);
        if ($position !== null) {
            self::keep($copy, $position);
        }
    }

    /** The position of the row `$value` came from, or null when it is not known. */
    public static function of(object $value): ?int
    {
        return self::$positions?->offsetExists($value) === true ? self::$positions[$value] : null;
    }

    private static function keep(object $value, int $position): void
    {
        /** @var WeakMap<object, int> $positions */
        $positions = self::$positions ?? new WeakMap;
        $positions[$value] = $position;
        self::$positions = $positions;
    }
}
