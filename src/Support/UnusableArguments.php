<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Tools\CanonicalJson;
use Prism\Prism\ValueObjects\ToolCall;
use stdClass;

/**
 * A step's call arguments as every write stores them: WHAT RAN.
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
 * The provider's own record of a call is sealed by item TYPE: only the items
 * that carry a call the harness runs are read (OpenAI `function_call`,
 * Anthropic `tool_use`, a Chat Completions `function` entry), each is tied
 * to its OWN call by identity (a Responses item by `call_id` or `id`; a
 * block or a Chat entry by `id`), tool name and arguments as core reads
 * them, never by position ({@see self::owner()}), and every arguments field
 * it carries, a nested `function.arguments` included, is replaced by its
 * call's stored form. An item no call claims is sealed on its own value. Every other item is the
 * provider's own record and is kept exactly as written.
 *
 * Every assistant row passes through here, the runtime's and a host's, so the
 * stored form equals what ran for every call, and the readers key every call
 * by one form. Calls are sealed one by one, never by an id they share: a
 * runtime step's unusable call reaches here as core's copy without its
 * arguments, which {@see UnusableCalls} knows for what it is, so its item is
 * its own and the usable call beside it under the same id keeps its
 * arguments. An item carrying arguments core refuses that belongs to no call
 * refuses each call it names that no item of the row holds.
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
     * call's stored form, whichever its type implies.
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
     * Which calls are refused is decided PER CALL (fail closed): the calls
     * whose own arguments core refuses (or that carry the stored marker, or
     * are core's copy of such a call); each call no item holds that an item
     * belonging to no call names while carrying arguments core refuses; and
     * the call of an item that names a refused call by an identity its own
     * call does not carry (its id one call's, its call_id another's): such
     * an item refuses its call too, fail closed. An item names a call when its `id` or `call_id` is the
     * call's id or result id. A call item belonging to a call carries that
     * call's stored form; any other item naming a refused call carries the
     * marker. Every call not refused keeps exactly the arguments it runs
     * with, whatever id it shares.
     *
     * One pass, stored as is: sealing a stored row again changes nothing (a
     * sealed item carries the marker, which is refused, and names only calls
     * already refused), and the order of the calls or items does not change
     * which calls are refused.
     *
     * @param  list<ToolCall>  $calls
     * @param  array<array-key, mixed>  $content  the encoded additional content
     * @return array{0: list<array<string, mixed>>, 1: array<array-key, mixed>}
     */
    public static function sealed(array $calls, array $content): array
    {
        // Every item of the replayed lists: where it is, the calls it names,
        // whether a field core reads a call from carries arguments core
        // refuses, and (a call item) the call it belongs to.
        $items = [];
        $claimed = [];
        foreach (self::ITEM_LISTS as $list) {
            if (! is_array($content[$list] ?? null)) {
                continue;
            }
            foreach ($content[$list] as $at => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $type = $item['type'] ?? null;
                $isCall = is_string($type) && array_key_exists($type, self::CALL_ITEMS);
                $named = [];
                foreach ($calls as $k => $call) {
                    if (self::named($item, $call)) {
                        $named[] = $k;
                    }
                }
                $unusable = false;
                if ($isCall) {
                    foreach (self::CALL_ITEMS[$type] as $path) {
                        $value = self::at($item, $path);
                        if ($value !== null && self::probe($value)->hasMalformedArguments()) {
                            $unusable = true;
                        }
                    }
                }
                $items[] = [
                    'list' => $list, 'at' => $at, 'item' => $item, 'named' => $named, 'unusable' => $unusable,
                    'owner' => $isCall ? self::owner($item, $type, $calls, $claimed) : null,
                ];
            }
        }

        // 1. The calls refused on their own: core refuses their arguments,
        // or they are core's copy of such a call (UnusableCalls).
        $refused = [];
        foreach ($calls as $k => $call) {
            if (UnusableCalls::unusable($call)) {
                $refused[$k] = true;
            }
        }
        // 2. Per call, never by a shared id: a call item whose arguments core
        // refuses belongs to its own call, which step 1 has refused. One
        // that belongs to no call refuses each call it names that no item of
        // the row holds (fail closed), and never a call that has its own.
        $owned = array_flip(array_filter(array_column($items, 'owner'), static fn (?int $owner): bool => $owner !== null));
        foreach ($items as $entry) {
            if ($entry['unusable'] && $entry['owner'] === null) {
                foreach ($entry['named'] as $k) {
                    if (! isset($owned[$k])) {
                        $refused[$k] = true;
                    }
                }
            }
        }
        // 3. An item naming a refused call by an identity its own call does
        // not carry (its id one call's, its call_id another's) refuses its
        // call too, fail closed, also where that call is refused here.
        do {
            $grew = false;
            foreach ($items as $entry) {
                $owner = $entry['owner'];
                if ($owner === null || isset($refused[$owner])) {
                    continue;
                }
                $own = [$calls[$owner]->id, $calls[$owner]->resultId];
                foreach (self::names($entry['item']) as $name) {
                    if (in_array($name, $own, true)) {
                        continue;
                    }
                    foreach ($calls as $k => $call) {
                        if (isset($refused[$k]) && in_array($name, [$call->id, $call->resultId], true)) {
                            $refused[$owner] = true;
                            $grew = true;

                            continue 3;
                        }
                    }
                }
            }
        } while ($grew);

        // 4. Every refused call stored as core stores a malformed call; every
        // other call as the object it runs with.
        $stored = [];
        foreach ($calls as $k => $call) {
            $row = $call->toArray();
            if (isset($refused[$k])) {
                $stored[] = self::marked($row);

                continue;
            }
            $row['arguments'] = $call->argumentsAsObject();
            $stored[] = $row;
        }

        foreach ($items as ['list' => $list, 'at' => $at, 'item' => $item, 'named' => $named, 'owner' => $owner]) {
            // A call item is its own call's; any other item holds the
            // arguments of every call it names.
            $namesRefused = $owner !== null ? isset($refused[$owner])
                : array_filter($named, static fn (int $k): bool => isset($refused[$k])) !== [];
            foreach (self::ARGUMENT_FIELDS as $path) {
                $value = self::at($item, $path);
                if ($value === null) {
                    continue;
                }
                if ($namesRefused) {
                    // An item that names a refused call holds that call's
                    // arguments: every field that can carry them holds the
                    // marker, whatever its type.
                    $form = self::MARKER;
                } elseif ($owner !== null) {
                    // A call item of a usable call: what ran, in the form the
                    // provider carries it.
                    $form = is_string($value) ? $calls[$owner]->argumentsAsJson() : $calls[$owner]->argumentsAsObject();
                } elseif (! is_string($item['type'] ?? null) || ! array_key_exists($item['type'], self::CALL_ITEMS)) {
                    // The provider's own record, naming no refused call.
                    continue;
                } else {
                    // A call item that names no call: sealed on its own value.
                    $form = self::ownForm($value);
                }
                if (count($path) === 1) {
                    $content[$list][$at][$path[0]] = $form;
                } else {
                    $content[$list][$at][$path[0]][$path[1]] = $form;
                }
            }
        }

        return [$stored, $content];
    }

    /** A value no call claims, as core reads it: the marker when core refuses it. */
    private static function ownForm(mixed $value): mixed
    {
        $probe = self::probe($value);

        return match (true) {
            $probe->hasMalformedArguments() => self::MARKER,
            is_string($value) => $probe->argumentsAsJson(),
            default => $probe->argumentsAsObject(),
        };
    }

    /**
     * Whether `$item` names `$call`: its id or call_id is the call's id or
     * result id.
     *
     * @param  array<array-key, mixed>  $item
     */
    private static function named(array $item, ToolCall $call): bool
    {
        $names = self::names($item);

        return in_array($call->id, $names, true) || ($call->resultId !== null && in_array($call->resultId, $names, true));
    }

    /**
     * The call an item belongs to: a call no earlier item took with the
     * item's identity (a Responses item by `call_id` as the call's result id,
     * or by `id`; an Anthropic block or a Chat Completions entry by `id`),
     * its tool name and its arguments as core reads them (unusable arguments
     * equal only unusable arguments). Calls equal in all three are taken in
     * their order. An item that matches no call belongs to none, and is
     * sealed on its own value: never the next call with its id by position.
     *
     * @param  array<array-key, mixed>  $item
     * @param  list<ToolCall>  $calls
     * @param  array<int, true>  $claimed
     */
    private static function owner(array $item, string $type, array $calls, array &$claimed): ?int
    {
        $ids = $type === 'function_call'
            ? [['call_id', fn (ToolCall $call): ?string => $call->resultId], ['id', fn (ToolCall $call): string => $call->id]]
            : [['id', fn (ToolCall $call): string => $call->id]];
        $name = $type === 'function' ? self::at($item, ['function', 'name']) : ($item['name'] ?? null);
        $value = null;
        foreach (self::CALL_ITEMS[$type] as $path) {
            $value ??= self::at($item, $path);
        }
        $probe = self::probe($value ?? []);
        $args = $probe->hasMalformedArguments() ? null : CanonicalJson::digest($probe->arguments());
        foreach ($calls as $k => $call) {
            if (isset($claimed[$k]) || $call->name !== $name) {
                continue;
            }
            $named = false;
            foreach ($ids as [$field, $of]) {
                $named = $named || (is_string($item[$field] ?? null) && $item[$field] !== '' && $of($call) === $item[$field]);
            }
            $own = UnusableCalls::unusable($call) ? null : CanonicalJson::digest($call->arguments());
            if ($named && $own === $args) {
                $claimed[$k] = true;

                return $k;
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
