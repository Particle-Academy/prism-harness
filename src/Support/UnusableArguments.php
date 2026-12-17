<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\ValueObjects\ToolCall;
use stdClass;

/**
 * A step's call arguments as every write stores them: WHAT RAN (G-472).
 *
 * A model's arguments arrive as provider text (OpenAI's `arguments` string),
 * a provider value (Anthropic's `input`), or anything a compatible endpoint
 * chooses to send. Core decides once whether they are usable and, if so, the
 * object a handler gets. The stored row records exactly that decision, and
 * never the model's own text:
 *
 *   - A call core ACCEPTS is stored as the object it runs with, container
 *     types kept: `""`, `null`, `[]`, `{}` and `0` are all `{}`, and
 *     `{ "zone" :  "UTC" }` is `{"zone":"UTC"}`. Its provider items carry the
 *     same object (encoded, where the provider carries text).
 *   - A call core REFUSES is stored as core stores a malformed call: `"]"`
 *     with `arguments_malformed: true`, and every provider item that named it
 *     carries the marker in place of its value.
 *
 * Every assistant row passes through here, the runtime's and a host's, so the
 * stored form equals what ran for every call, and the readers key every call
 * by one form. Which values are usable is core's rule, the one that decided
 * what ran; a call whose provider item is refused is refused, whatever the
 * call itself says (a runtime step's calls have already been through core's
 * `withoutMalformedArguments()`, which reads as no arguments).
 *
 * @internal
 */
final class UnusableArguments
{
    /** What a record holds in place of unusable arguments (core's own marker). */
    public const MARKER = ']';

    /** The fields a provider item carries a call's arguments in. */
    private const VALUE_FIELDS = ['arguments', 'input', 'partial_json'];

    /** The provider-native lists of a row's additional content. */
    private const ITEM_LISTS = ['output_items', 'content_blocks'];

    /**
     * The calls and additional content of an assistant row as stored.
     *
     * @param  list<ToolCall>  $calls
     * @param  array<array-key, mixed>  $content  the encoded additional content
     * @return array{0: list<array<string, mixed>>, 1: array<array-key, mixed>}
     */
    public static function sealed(array $calls, array $content): array
    {
        $refused = [];
        foreach (self::ITEM_LISTS as $list) {
            if (! is_array($content[$list] ?? null)) {
                continue;
            }
            foreach ($content[$list] as $at => $item) {
                if (! is_array($item)) {
                    continue;
                }
                foreach (self::VALUE_FIELDS as $field) {
                    if (! array_key_exists($field, $item) || $item[$field] === null) {
                        continue;
                    }
                    $value = $item[$field];
                    $probe = new ToolCall('', 'arguments', $value instanceof stdClass ? self::plain($value) : $value);
                    if ($probe->hasMalformedArguments()) {
                        $content[$list][$at][$field] = self::MARKER;
                        foreach (['id', 'call_id'] as $idField) {
                            if (is_string($item[$idField] ?? null) && $item[$idField] !== '') {
                                $refused[$item[$idField]] = true;
                            }
                        }

                        continue;
                    }
                    // What ran, in the form the provider carries it.
                    $content[$list][$at][$field] = is_string($value) ? $probe->argumentsAsJson() : $probe->argumentsAsObject();
                }
            }
        }

        $stored = [];
        foreach ($calls as $call) {
            $row = $call->toArray();
            $named = isset($refused[$call->id]) || ($call->resultId !== null && isset($refused[$call->resultId]));
            if (($row['arguments_malformed'] ?? null) === true || $call->hasMalformedArguments() || $named) {
                $stored[] = self::marked($row);

                continue;
            }
            $row['arguments'] = $call->argumentsAsObject();
            $stored[] = $row;
        }

        return [$stored, $content];
    }

    /** A decoded provider object as the JSON text core reads, container types kept. */
    private static function plain(stdClass $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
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
            if ($key === 'arguments_malformed') {
                continue;
            }
            $out[$key] = $value;
            if ($key === 'arguments') {
                $out['arguments'] = self::MARKER;
                $out['arguments_malformed'] = true;
            }
        }
        if (! array_key_exists('arguments', $out)) {
            $out['arguments'] = self::MARKER;
            $out['arguments_malformed'] = true;
        }

        return $out;
    }
}
