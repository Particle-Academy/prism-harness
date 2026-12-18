<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\ValueObjects\Messages\AssistantMessage;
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
 * item no call claims is sealed on its own value. An item that holds a
 * refused call, at any depth of the content, keeps only what identifies it,
 * with the marker in every arguments field. Every other item is the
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

    /**
     * The deepest nesting walked, counting the list as 1 and its entries as
     * 2: the JSON encoder's own ceiling. A row that holds a refused call
     * stores a value nested deeper as the marker, whole, rather than walk it.
     */
    private const SEAL_DEPTH = 512;

    /** The provider-native lists of a row's additional content. */
    private const ITEM_LISTS = ['output_items', 'content_blocks', 'tool_calls'];

    /**
     * The keys a sealed item keeps: what identifies it and pairs it with its
     * call or result when core replays it (an OpenAI `function_call` item,
     * an Anthropic `tool_use` block, a server tool's result block).
     */
    public const SEALED_KEEPS = ['type', 'id', 'call_id', 'name', 'status', 'tool_use_id'];

    /**
     * The arguments field a sealed item keeps, holding the marker, by its
     * type matched exactly: an Anthropic tool use block's `input`, an OpenAI
     * `function_call` item's `arguments`. An item of any other type keeps no
     * arguments field.
     */
    public const SEALED_ARGUMENTS = ['tool_use' => 'input', 'server_tool_use' => 'input', 'mcp_tool_use' => 'input', 'function_call' => 'arguments'];

    /**
     * The calls and additional content of an assistant row as stored.
     *
     * Which calls are refused is a CLOSURE (fail closed, one rule in every
     * language): it starts from the calls whose own arguments core refuses
     * (or that carry the stored marker), and grows until it is stable. Every
     * item that names a refused call, or carries arguments core refuses in a
     * field core reads a call from, is sealed, and EVERY call it names is
     * refused too. An item names a call when its `id`, `call_id` or
     * `tool_use_id` is the call's id or result id; one item may name several
     * calls. Every call not refused keeps exactly the arguments it runs with.
     *
     * An item is every entry of a replayed list, and every object nested at
     * any depth inside one that carries an identity of its own: a call item
     * wrapped in another item is sealed as itself. A sealed item keeps only
     * what identifies it, and the arguments field its type carries holding
     * the marker ({@see self::sealedItem()}).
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
        // Every item of the replayed lists, nested ones included, by where
        // it is: the calls it names, whether a field core reads a call from
        // carries arguments core refuses, and (a call item) the call it
        // belongs to.
        $items = [];
        $claimed = [];
        foreach (self::ITEM_LISTS as $list) {
            if (! is_array($content[$list] ?? null)) {
                continue;
            }
            foreach ($content[$list] as $at => $item) {
                if (is_array($item)) {
                    self::collect($item, [$list, $at], true, $calls, $claimed, $items);
                }
            }
        }

        // 1. The calls refused on their own.
        $refused = [];
        foreach ($calls as $k => $call) {
            if ($call->hasMalformedArguments() || ($call->toArray()['arguments_malformed'] ?? null) === true) {
                $refused[$k] = true;
            }
        }
        // 2. Until stable: an item that names a refused call, or carries
        // refused arguments where core reads a call from, is sealed, and
        // every call it names is refused.
        do {
            $grew = false;
            foreach ($items as $entry) {
                if (! $entry['unusable'] && ! self::namesAny($entry['named'], $refused)) {
                    continue;
                }
                foreach ($entry['named'] as $k) {
                    if (! isset($refused[$k])) {
                        $refused[$k] = true;
                        $grew = true;
                    }
                }
            }
        } while ($grew);

        // 3. Every refused call stored as core stores a malformed call; every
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

        foreach (self::ITEM_LISTS as $list) {
            if (! is_array($content[$list] ?? null)) {
                continue;
            }
            foreach ($content[$list] as $at => $item) {
                if (is_array($item)) {
                    $content[$list][$at] = self::seal($item, [$list, $at], $items, $calls, $refused);
                }
            }
        }

        return [$stored, $content];
    }

    /**
     * An assistant message of the run in flight as its next request may
     * carry it: unchanged unless a call of it is refused, and then with its
     * additional content and its refused calls as they are stored, so a
     * refused call's argument text is no more sent than it is stored. A
     * refused call carries the marker its sealed items carry, under its own
     * id and name, so core pairs each sealed item with its call and sends
     * the call once, without arguments.
     */
    public static function sealedMessage(AssistantMessage $message): AssistantMessage
    {
        $calls = array_values($message->toolCalls);
        [$stored, $content] = self::sealed($calls, ValueObjectMapper::encode($message->additionalContent));
        $refused = false;
        foreach ($stored as $k => $row) {
            if (($row['arguments_malformed'] ?? false) === true) {
                $refused = true;
                $call = $calls[$k];
                $calls[$k] = new ToolCall($call->id, $call->name, self::MARKER, $call->resultId, $call->reasoningId, $call->reasoningSummary);
            }
        }
        if (! $refused) {
            return $message;
        }

        return new AssistantMessage($message->content, $calls, ValueObjectMapper::decode($content), $message->toolApprovalRequests);
    }

    /**
     * Records `$node` (when it is an item) and every item nested in it, in
     * document order: an entry of a replayed list is always an item; a
     * nested object is one when it carries an identity and an arguments
     * field of its own.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<array-key>  $path
     * @param  list<ToolCall>  $calls
     * @param  array<int, true>  $claimed
     * @param  array<string, array{named: list<int>, unusable: bool, owner: ?int}>  $items
     */
    private static function collect(array $node, array $path, bool $listEntry, array $calls, array &$claimed, array &$items): void
    {
        if ($listEntry || self::isNestedItem($node)) {
            $type = $node['type'] ?? null;
            $isCall = is_string($type) && array_key_exists($type, self::CALL_ITEMS);
            $named = [];
            foreach ($calls as $k => $call) {
                if (self::named($node, $call)) {
                    $named[] = $k;
                }
            }
            $unusable = false;
            if ($isCall) {
                foreach (self::CALL_ITEMS[$type] as $field) {
                    $value = self::at($node, $field);
                    if ($value !== null && self::probe($value)->hasMalformedArguments()) {
                        $unusable = true;
                    }
                }
            }
            $items[self::where($path)] = [
                'named' => $named, 'unusable' => $unusable,
                'owner' => $isCall ? self::owner($node, $type, $calls, $claimed) : null,
            ];
        }
        foreach ($node as $key => $inner) {
            if (is_array($inner) && count($path) + 1 < self::SEAL_DEPTH) {
                self::collect($inner, [...$path, $key], false, $calls, $claimed, $items);
            }
        }
    }

    /**
     * `$node` as stored: a sealed item keeps only what identifies it
     * ({@see self::sealedItem()}); any other node has every item nested in
     * it sealed, and (an item) its arguments fields in their stored form.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<array-key>  $path
     * @param  array<string, array{named: list<int>, unusable: bool, owner: ?int}>  $items
     * @param  list<ToolCall>  $calls
     * @param  array<int, true>  $refused
     * @return array<array-key, mixed>
     */
    private static function seal(array $node, array $path, array $items, array $calls, array $refused): array
    {
        $entry = $items[self::where($path)] ?? null;
        if ($entry !== null && ($entry['unusable'] || self::namesAny($entry['named'], $refused))) {
            return self::sealedItem($node);
        }
        foreach ($node as $key => $inner) {
            if (is_array($inner)) {
                $node[$key] = $refused !== [] && count($path) + 1 >= self::SEAL_DEPTH
                    ? self::MARKER
                    : self::seal($inner, [...$path, $key], $items, $calls, $refused);
            }
        }
        if ($entry === null) {
            return $node;
        }
        $owner = $entry['owner'];
        $isCall = is_string($node['type'] ?? null) && array_key_exists($node['type'], self::CALL_ITEMS);
        if ($owner === null && ! $isCall) {
            // The provider's own record, naming no refused call.
            return $node;
        }
        foreach (self::ARGUMENT_FIELDS as $field) {
            $value = self::at($node, $field);
            if ($value === null) {
                continue;
            }
            // A call item of a usable call: what ran, in the form the
            // provider carries it. A call item that names no call: sealed on
            // its own value.
            $form = $owner !== null
                ? (is_string($value) ? $calls[$owner]->argumentsAsJson() : $calls[$owner]->argumentsAsObject())
                : self::ownForm($value);
            if (count($field) === 1) {
                $node[$field[0]] = $form;
            } else {
                $node[$field[0]][$field[1]] = $form;
            }
        }

        return $node;
    }

    /**
     * An item that holds a refused call's arguments, as stored: only the
     * keys that identify it ({@see self::SEALED_KEEPS}), each scalar, and
     * the arguments field its type carries ({@see self::SEALED_ARGUMENTS})
     * holding the marker. Every other key goes, at every depth: whatever it
     * holds, it is not sent again.
     *
     * @param  array<array-key, mixed>  $item
     * @return array<array-key, mixed>
     */
    private static function sealedItem(array $item): array
    {
        $type = $item['type'] ?? null;
        $sealed = is_string($type) ? (self::SEALED_ARGUMENTS[$type] ?? null) : null;
        $out = [];
        foreach ($item as $key => $value) {
            if ($key === $sealed) {
                $out[$key] = self::MARKER;
            } elseif (in_array($key, self::SEALED_KEEPS, true) && (is_scalar($value) || $value === null)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * Whether a nested object is an item in its own right: it carries an
     * identity of its own ({@see self::names()}).
     *
     * @param  array<array-key, mixed>  $node
     */
    private static function isNestedItem(array $node): bool
    {
        return self::names($node) !== [];
    }

    /**
     * @param  list<int>  $named
     * @param  array<int, true>  $refused
     */
    private static function namesAny(array $named, array $refused): bool
    {
        return array_filter($named, static fn (int $k): bool => isset($refused[$k])) !== [];
    }

    /**
     * A node's place in the content, as one key.
     *
     * @param  list<array-key>  $path
     */
    private static function where(array $path): string
    {
        return (string) json_encode($path);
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
     * Whether `$item` names `$call`: its id, call_id or tool_use_id is the
     * call's id or result id.
     *
     * @param  array<array-key, mixed>  $item
     */
    private static function named(array $item, ToolCall $call): bool
    {
        $names = self::names($item);

        return in_array($call->id, $names, true) || ($call->resultId !== null && in_array($call->resultId, $names, true));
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
        foreach (['id', 'call_id', 'tool_use_id'] as $field) {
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
