<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use JsonSerializable;
use stdClass;
use Throwable;

/**
 * Whether JSON carries a value as itself, at every depth: null, a boolean, an
 * integer, a finite float, UTF-8 text, and arrays or plain objects of those,
 * or a JsonSerializable whose output is one of those.
 *
 * json_encode() alone is not that test. It writes a closure, or an object
 * whose properties are not public, as `{}` or a partial map, and so would
 * store and send a value that is not the one the tool returned.
 *
 * @internal
 */
final class JsonCarried
{
    /** JSON's own default depth, as for everything else the harness stores. */
    private const MAX_DEPTH = 512;

    public static function holds(mixed $value): bool
    {
        return self::within($value, 0);
    }

    private static function within(mixed $value, int $depth): bool
    {
        if ($depth >= self::MAX_DEPTH) {
            return false;
        }

        return match (true) {
            $value === null, is_bool($value), is_int($value) => true,
            is_float($value) => is_finite($value),
            is_string($value) => mb_check_encoding($value, 'UTF-8'),
            is_array($value) => self::entries($value, $depth),
            // A plain object, as decoded JSON holds one: written as itself.
            $value instanceof stdClass => self::entries(get_object_vars($value), $depth),
            $value instanceof JsonSerializable => self::serialised($value, $depth),
            default => false,
        };
    }

    /** @param array<array-key, mixed> $entries */
    private static function entries(array $entries, int $depth): bool
    {
        foreach ($entries as $key => $entry) {
            if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                return false;
            }
            if (! self::within($entry, $depth + 1)) {
                return false;
            }
        }

        return true;
    }

    private static function serialised(JsonSerializable $value, int $depth): bool
    {
        try {
            $output = $value->jsonSerialize();
        } catch (Throwable) {
            return false;
        }

        return self::within($output, $depth + 1);
    }
}
