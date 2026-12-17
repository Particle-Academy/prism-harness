<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

/**
 * A string from a stored row or a caller, written into an error message as a
 * JSON string, the way core writes a model's or a tool's text into a log line
 * (Prism core's `ToolOutputMarks::quote()`): text that is not UTF-8 becomes
 * U+FFFD, `"` and the backslash are escaped, and every line break, control
 * character, bidi control and byte order mark is written as a lowercase
 * `\uXXXX`. So nothing in it reaches a log as itself, and it cannot forge a
 * line. Capped, so a long value cannot fill one.
 *
 * @internal
 */
final class LogQuote
{
    /** The codepoints written as `\uXXXX`, the same set core escapes. */
    public const ESCAPED = '\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}';

    /** At most this many characters of the value are written; the rest is cut. */
    public const MAX = 200;

    public static function of(string $value): string
    {
        // json_encode only replaces invalid UTF-8, the same way on every PHP.
        $valid = json_decode((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $valid = is_string($valid) ? $valid : '';
        $cut = mb_strlen($valid, 'UTF-8') > self::MAX;
        if ($cut) {
            $valid = mb_substr($valid, 0, self::MAX, 'UTF-8');
        }

        $escaped = (string) preg_replace_callback(
            '/["\x5C]|['.self::ESCAPED.']/u',
            static fn (array $match): string => match ($match[0]) {
                '"' => '\"',
                '\\' => '\\\\',
                default => sprintf('\u%04x', mb_ord($match[0], 'UTF-8')),
            },
            $valid,
        );

        return '"'.$escaped.'"'.($cut ? ' (cut)' : '');
    }
}
