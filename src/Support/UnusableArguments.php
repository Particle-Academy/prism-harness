<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\ValueObjects\ToolCall;

/**
 * A step's unusable call arguments, as every write stores them (G-472).
 *
 * A model can send arguments that are not a usable map: text that is not
 * JSON, a JSON string, a list, a truncated object. Core refuses such a call
 * before any approval check or handler, and stores it as `"]"` with
 * `arguments_malformed: true`. But a step the runtime records has already been
 * through core's `withoutMalformedArguments()` (its calls say `[]`), and the
 * provider's own items beside it (`output_items`, `content_blocks`) still hold
 * the raw text. Stored as is, the row keeps text the model never validly sent,
 * and reads back as a call with no arguments.
 *
 * So every assistant row, the runtime's and a host's, is stored with each
 * provider item's unusable argument text replaced by the marker, and each call
 * such an item belongs to marked malformed. Only an empty text counts as no
 * arguments. Which text is unusable is core's rule, the one that refused the
 * call, so what is stored agrees with what ran.
 *
 * @internal
 */
final class UnusableArguments
{
    /** What a record holds in place of unusable arguments (core's own marker). */
    public const MARKER = ']';

    /** The fields a provider item carries argument text in. */
    private const TEXT_FIELDS = ['arguments', 'input', 'partial_json'];

    /** The provider-native lists of a row's additional content. */
    private const ITEM_LISTS = ['output_items', 'content_blocks'];

    /** Whether `$text` is argument text core refuses. An empty text is no arguments. */
    public static function isUnusableText(string $text): bool
    {
        return $text !== '' && $text !== self::MARKER && (new ToolCall('', 'arguments', $text))->hasMalformedArguments();
    }

    /**
     * The calls and additional content of an assistant row as stored: every
     * provider item's unusable argument text replaced by the marker, and every
     * call such an item names (by id or result id) marked malformed.
     *
     * @param  list<array<string, mixed>>  $calls  each call as core's toArray() gives it
     * @param  array<array-key, mixed>  $content  the encoded additional content
     * @return array{0: list<array<string, mixed>>, 1: array<array-key, mixed>}
     */
    public static function sealed(array $calls, array $content): array
    {
        $unusable = [];
        foreach (self::ITEM_LISTS as $list) {
            if (! is_array($content[$list] ?? null)) {
                continue;
            }
            foreach ($content[$list] as $at => $item) {
                if (! is_array($item)) {
                    continue;
                }
                foreach (self::TEXT_FIELDS as $field) {
                    if (is_string($item[$field] ?? null) && self::isUnusableText($item[$field])) {
                        $content[$list][$at][$field] = self::MARKER;
                        foreach (['id', 'call_id'] as $idField) {
                            if (is_string($item[$idField] ?? null) && $item[$idField] !== '') {
                                $unusable[$item[$idField]] = true;
                            }
                        }
                    }
                }
            }
        }
        foreach ($calls as $at => $call) {
            if (($call['arguments_malformed'] ?? null) === true) {
                continue;
            }
            $named = (is_string($call['id'] ?? null) && isset($unusable[$call['id']]))
                || (is_string($call['result_id'] ?? null) && isset($unusable[$call['result_id']]));
            if ($named) {
                $calls[$at] = self::marked($call);
            }
        }

        return [$calls, $content];
    }

    /**
     * `$call` stored as core stores a malformed call: the marker in place of
     * its arguments, flagged, every other key as it was.
     *
     * @param  array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private static function marked(array $call): array
    {
        $out = [];
        foreach ($call as $key => $value) {
            if ($key === 'arguments') {
                $out['arguments'] = self::MARKER;
                $out['arguments_malformed'] = true;

                continue;
            }
            $out[$key] = $value;
        }
        if (! array_key_exists('arguments', $out)) {
            $out['arguments'] = self::MARKER;
            $out['arguments_malformed'] = true;
        }

        return $out;
    }
}
