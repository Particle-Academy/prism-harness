<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\UnmappableContent;

/**
 * Text a host hands to a provider entry point (a prompt, a system prompt,
 * words to speak) has no JSON form unless it is UTF-8, so a request carrying
 * it could never be built. Refused up front, with the same coded refusal a
 * stored value gets, before any lock, row, lease or request.
 *
 * @internal
 */
final class Utf8Text
{
    /** @throws UnmappableContent `unserialisable_value` */
    public static function admit(?string ...$texts): void
    {
        foreach ($texts as $text) {
            if ($text !== null && preg_match('//u', $text) !== 1) {
                throw UnmappableContent::unserialisableValue();
            }
        }
    }
}
