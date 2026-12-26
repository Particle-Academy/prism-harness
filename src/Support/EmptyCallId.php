<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

/**
 * Whether a tool call id is empty: it has no characters, or only characters
 * from this set. The set decides emptiness and nothing else. An id with any
 * other character is compared exactly as the provider sent it, and nothing
 * is ever removed from it.
 *
 * @internal
 */
final class EmptyCallId
{
    /** The codepoints U+0000, U+0009-U+000D, U+0020, U+0085, U+00A0, U+1680, U+2000-U+200D, U+2028, U+2029, U+202F, U+205F, U+3000 and U+FEFF, each written out. */
    private const CHARACTERS = [
        "\u{0000}", "\u{0009}", "\u{000A}", "\u{000B}", "\u{000C}", "\u{000D}",
        "\u{0020}", "\u{0085}", "\u{00A0}", "\u{1680}", "\u{2000}", "\u{2001}",
        "\u{2002}", "\u{2003}", "\u{2004}", "\u{2005}", "\u{2006}", "\u{2007}",
        "\u{2008}", "\u{2009}", "\u{200A}", "\u{200B}", "\u{200C}", "\u{200D}",
        "\u{2028}", "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}", "\u{FEFF}",
    ];

    public static function is(mixed $id): bool
    {
        if (! is_string($id)) {
            return true;
        }
        if ($id === '') {
            return true;
        }
        if (preg_match('//u', $id) !== 1) {
            // Not UTF-8: it has content outside the set.
            return false;
        }
        $chars = preg_split('//u', $id, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return false;
        }
        foreach ($chars as $char) {
            if (! in_array($char, self::CHARACTERS, true)) {
                return false;
            }
        }

        return true;
    }
}
