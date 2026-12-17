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
 *     `{ "zone" :  "UTC" }` is `{"zone":"UTC"}`.
 *   - A call core REFUSES is stored as core stores a malformed call: `"]"`
 *     with `arguments_malformed: true`.
 *
 * The provider's own record of a call is sealed by item TYPE and IDENTITY,
 * never by matching values (G-494): only the items that carry a call the
 * harness runs are read (OpenAI `function_call`, Anthropic `tool_use`, a Chat
 * Completions `function` entry), each is tied to its call the way the
 * provider ties them (a Responses item by `call_id`, then `id`; a block or a
 * Chat entry by `id`), and every arguments field it carries, a nested
 * `function.arguments` included, is replaced by its call's stored form. An
 * item no call claims is sealed on its own value. Every other item is the
 * provider's own record and is kept exactly as written.
 *
 * Every assistant row passes through here, the runtime's and a host's, so the
 * stored form equals what ran for every call, and the readers key every call
 * by one form. A call whose item carries arguments core refuses, in the field
 * core reads the call from, is refused, whatever the call itself says (a
 * runtime step's calls have already been through core's
 * `withoutMalformedArguments()`, which reads as no arguments).
 *
 * @internal
 */
final class UnusableArguments
{
    /** What a record holds in place of unusable arguments (core's own marker). */
    public const MARKER = ']';

    /**
     * The item types that carry a call the harness runs, and the fields core
     * reads that call's arguments from: the only fields that can refuse it.
     * Every field in {@see self::ARGUMENT_FIELDS} of such an item carries the
     * call's stored form (G-503), whichever its type implies.
     */
    private const CALL_ITEMS = [
        'function_call' => [['arguments']],
        'tool_use' => [['input'], ['partial_json']],
        'function' => [['function', 'arguments']],
    ];

    /** Every field a provider item can carry a call's arguments in. */
    private const ARGUMENT_FIELDS = [['arguments'], ['input'], ['partial_json'], ['function', 'arguments']];

    /** The provider-native lists of a row's additional content. */
    private const ITEM_LISTS = ['output_items', 'content_blocks', 'tool_calls'];

    /**
     * The calls and additional content of an assistant row as stored.
     *
     * @param  list<ToolCall>  $calls
     * @param  array<array-key, mixed>  $content  the encoded additional content
     * @return array{0: list<array<string, mixed>>, 1: array<array-key, mixed>}
     */
    public static function sealed(array $calls, array $content): array
    {
        // Each call item, the call it belongs to, and whether a field core
        // reads the call from carries arguments core refuses.
        $slots = [];
        $refused = [];
        $claimed = [];
        // Every item, of any type, sealed whole when it names a refused call.
        $others = [];
        foreach (self::ITEM_LISTS as $list) {
            if (! is_array($content[$list] ?? null)) {
                continue;
            }
            foreach ($content[$list] as $at => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $others[] = [$list, $at, $item];
                $type = $item['type'] ?? null;
                if (! is_string($type) || ! array_key_exists($type, self::CALL_ITEMS)) {
                    continue;
                }
                $owner = self::owner($item, $type, $calls, $claimed);
                $fields = [];
                foreach (self::ARGUMENT_FIELDS as $path) {
                    $value = self::at($item, $path);
                    if ($value !== null) {
                        $fields[] = [$path, $value, in_array($path, self::CALL_ITEMS[$type], true)];
                    }
                }
                foreach ($fields as [$path, $value, $decides]) {
                    $probe = self::probe($value);
                    if ($decides && $probe->hasMalformedArguments()) {
                        if ($owner !== null) {
                            $refused[$owner] = true;
                        }
                        foreach (self::names($item) as $name) {
                            foreach ($calls as $k => $call) {
                                if ($call->id === $name || $call->resultId === $name) {
                                    $refused[$k] = true;
                                }
                            }
                        }
                    }
                    $slots[] = [$list, $at, $path, $owner, $value, $probe];
                }
            }
        }

        $stored = [];
        $marked = [];
        foreach ($calls as $k => $call) {
            $row = $call->toArray();
            if (($row['arguments_malformed'] ?? null) === true || $call->hasMalformedArguments() || isset($refused[$k])) {
                $stored[] = self::marked($row);
                $marked[$k] = true;

                continue;
            }
            $row['arguments'] = $call->argumentsAsObject();
            $stored[] = $row;
        }

        // An item that names a refused call, by its id or call_id matching
        // the call's id OR result id, whatever its type says (a call type
        // included, whichever call it was tied to), holds that call's
        // arguments too (G-503): every field that can carry them gets the
        // marker. An item that names no refused call keeps its own form: a
        // call item its call's, any other the provider's own record.
        foreach ($others as [$list, $at, $item]) {
            $names = self::names($item);
            $named = false;
            foreach ($calls as $k => $call) {
                if (isset($marked[$k]) && (in_array($call->id, $names, true) || ($call->resultId !== null && in_array($call->resultId, $names, true)))) {
                    $named = true;
                }
            }
            if (! $named) {
                continue;
            }
            foreach (self::ARGUMENT_FIELDS as $path) {
                if (self::at($item, $path) !== null) {
                    $slots[] = [$list, $at, $path, null, self::MARKER, self::probe(self::MARKER)];
                }
            }
        }

        foreach ($slots as [$list, $at, $path, $owner, $value, $probe]) {
            $source = $owner !== null ? $calls[$owner] : $probe;
            $form = match (true) {
                $owner !== null && isset($marked[$owner]), $owner === null && $probe->hasMalformedArguments() => self::MARKER,
                // What ran, in the form the provider carries it.
                is_string($value) => $source->argumentsAsJson(),
                default => $source->argumentsAsObject(),
            };
            if (count($path) === 1) {
                $content[$list][$at][$path[0]] = $form;
            } else {
                $content[$list][$at][$path[0]][$path[1]] = $form;
            }
        }

        return [$stored, $content];
    }

    /**
     * The call an item belongs to, tied the way its provider ties them: a
     * Responses item by `call_id` (the call's result id), then by `id`; an
     * Anthropic block or a Chat Completions entry by `id`. When calls repeat
     * an identity, each item takes the first such call no earlier item took.
     *
     * @param  array<array-key, mixed>  $item
     * @param  list<ToolCall>  $calls
     * @param  array<int, true>  $claimed
     */
    private static function owner(array $item, string $type, array $calls, array &$claimed): ?int
    {
        $keys = $type === 'function_call'
            ? [['call_id', fn (ToolCall $call): ?string => $call->resultId], ['id', fn (ToolCall $call): string => $call->id]]
            : [['id', fn (ToolCall $call): string => $call->id]];
        foreach ($keys as [$field, $of]) {
            $name = $item[$field] ?? null;
            if (! is_string($name) || $name === '') {
                continue;
            }
            $first = null;
            foreach ($calls as $k => $call) {
                if ($of($call) !== $name) {
                    continue;
                }
                $first ??= $k;
                if (! isset($claimed[$k])) {
                    $claimed[$k] = true;

                    return $k;
                }
            }
            if ($first !== null) {
                return $first;
            }
        }

        return null;
    }

    /**
     * An item's value at `$path`, or null when it carries none there.
     *
     * @param  array<array-key, mixed>  $item
     * @param  list<string>  $path
     */
    private static function at(array $item, array $path): mixed
    {
        $value = $item;
        foreach ($path as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * The identities an item names, every one a call could be keyed by.
     *
     * @param  array<array-key, mixed>  $item
     * @return list<string>
     */
    private static function names(array $item): array
    {
        $names = [];
        foreach (['id', 'call_id'] as $field) {
            if (is_string($item[$field] ?? null) && $item[$field] !== '') {
                $names[] = $item[$field];
            }
        }

        return $names;
    }

    /** Core's reading of an arguments value, whatever its shape. */
    private static function probe(mixed $value): ToolCall
    {
        return new ToolCall('', 'arguments', $value instanceof stdClass ? self::plain($value) : $value);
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
