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

    /** How deep the snapshot of a row's content may nest: past the walk, which then seals it. */
    private const SNAPSHOT_DEPTH = 0x7FFFFFFF;

    /** The provider-native lists of a row's additional content: each entry is an item. */
    private const ITEM_LISTS = ['output_items', 'content_blocks', 'tool_calls'];

    /** Every key that can carry a call's arguments, at any depth. */
    private const ARGUMENT_KEYS = ['arguments', 'input', 'partial_json', 'args', 'parameters'];

    /** The keys by which an object names the call it is. */
    private const DIRECT_ID_KEYS = ['id', 'toolUseId', 'call_id', 'tool_use_id', 'tool_call_id'];

    /** The keys an object's own identity is read from, when judging whether it is an item of its own. */
    private const OWN_ID_KEYS = ['id', 'toolUseId'];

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
    public const SEALED_ARGUMENTS = ['tool_use' => 'input', 'function_call' => 'arguments'];

    /**
     * The item types a refused call's item is not stored at all as, by type
     * matched exactly: a provider's own server or MCP tool use, which a
     * provider replays only with the arguments it ran.
     */
    public const DROPPED_TYPES = ['server_tool_use', 'mcp_tool_use'];

    /**
     * The calls and additional content of an assistant row as stored.
     *
     * Which calls are refused is a CLOSURE (fail closed, one rule in every
     * language): it starts from the calls whose own arguments core refuses
     * (or that carry the stored marker), and grows until it is stable. Every
     * item that names a refused call, or carries arguments core refuses in a
     * field core reads a call from, is sealed, and EVERY call it names is
     * refused too. An item names a call when one of its own id fields
     * ({@see self::DIRECT_ID_KEYS}) is the call's id or result id; one item
     * may name several calls. Every call not refused keeps exactly the arguments it runs with.
     *
     * Every value of the additional content is walked, at any depth. An
     * object whose own id fields ({@see self::DIRECT_ID_KEYS}) name a refused
     * call keeps only what identifies it, and the arguments field its type
     * carries holding the marker ({@see self::sealedItem()}). So does an
     * object that names one any other way (any text in it, outside its
     * arguments and any item of its own nested in it, is a refused call's id
     * or result id), unless its own id fields name a usable call: then it
     * keeps its keys, with every arguments field in it, at any depth,
     * holding the marker. An item of its own nested in an object (an id and
     * an arguments field) is judged by itself.
     *
     * Some items of a refused call are not stored at all: a server or MCP
     * tool use ({@see self::DROPPED_TYPES}), an item whose name is not text,
     * and the result paired with either (its tool_use_id is that item's id).
     * A stored Prism value object is kept or dropped whole, so every row
     * stored is read back.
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
        // One snapshot, read once: what is sealed is what is stored, whatever
        // an object in it would say when read again.
        $content = self::snapshot($content);
        $calls = array_map(self::plainCall(...), $calls);
        // Every item of the replayed lists, nested ones included, by where
        // it is: the calls it names, whether a field core reads a call from
        // carries arguments core refuses, and (a call item) the call it
        // belongs to.
        $items = [];
        $claimed = [];
        foreach (self::contentKeys($content) as $key) {
            if (! is_array($content[$key])) {
                continue;
            }
            if (in_array($key, self::ITEM_LISTS, true)) {
                foreach ($content[$key] as $at => $item) {
                    if (is_array($item)) {
                        self::collect($item, [$key, $at], true, $calls, $claimed, $items);
                    }
                }

                continue;
            }
            self::collect($content[$key], [$key], false, $calls, $claimed, $items);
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

        $identities = [];
        foreach (array_keys($refused) as $k) {
            foreach ([$calls[$k]->id, $calls[$k]->resultId] as $name) {
                if (is_string($name) && $name !== '') {
                    $identities[$name] = true;
                }
            }
        }
        $walk = ['items' => $items, 'calls' => $calls, 'refused' => $refused, 'identities' => $identities, 'dropped' => []];
        // A refused call's server or MCP tool use, and an item naming a
        // refused call whose name is not text, is not stored at all, and
        // neither is a result paired with it (its tool_use_id is that item's id).
        if ($refused !== []) {
            foreach (self::contentKeys($content) as $key) {
                if (is_array($content[$key])) {
                    self::droppedIds($content[$key], [$key], $walk, $walk['dropped']);
                }
            }
        }
        foreach (self::contentKeys($content) as $key) {
            if (! is_array($content[$key])) {
                continue;
            }
            if (self::isDropped($content[$key], [$key], $walk)) {
                unset($content[$key]);

                continue;
            }
            $content[$key] = self::seal($content[$key], [$key], $walk, false);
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
     * `$call` with arguments that are plain values: a map holding an object
     * is read once, as the JSON text it encodes to (the marker when it
     * encodes to none), so what is judged is what is stored.
     */
    public static function plainCall(ToolCall $call): ToolCall
    {
        if (! is_array($call->arguments) || self::isPlain($call->arguments)) {
            return $call;
        }
        $text = json_encode($call->arguments, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new ToolCall($call->id, $call->name, $text === false ? self::MARKER : $text, $call->resultId, $call->reasoningId, $call->reasoningSummary);
    }

    /** Whether `$value` holds no object, at any depth. */
    public static function isPlain(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $inner) {
                if (! self::isPlain($inner)) {
                    return false;
                }
            }

            return true;
        }

        return ! is_object($value) && ! is_resource($value);
    }

    /**
     * `$content` as its JSON reads back, taken once: arrays and scalars only.
     *
     * @param  array<array-key, mixed>  $content
     * @return array<array-key, mixed>
     */
    private static function snapshot(array $content): array
    {
        $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $read = json_decode(json_encode($content, $flags, self::SNAPSHOT_DEPTH), true, self::SNAPSHOT_DEPTH, JSON_THROW_ON_ERROR);

        return is_array($read) ? $read : [];
    }

    /**
     * The additional content's keys in the order they are walked: the
     * replayed lists first, in their own order, then every other key.
     *
     * @param  array<array-key, mixed>  $content
     * @return list<array-key>
     */
    private static function contentKeys(array $content): array
    {
        $lists = array_values(array_filter(self::ITEM_LISTS, static fn (string $list): bool => array_key_exists($list, $content)));

        return [...$lists, ...array_values(array_filter(array_keys($content), static fn (int|string $key): bool => ! in_array($key, self::ITEM_LISTS, true)))];
    }

    /**
     * Records `$node` (when it is an item) and every item nested in it, in
     * document order: an entry of a replayed list is always an item; any
     * other object is one when it carries an own id field.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<array-key>  $path
     * @param  list<ToolCall>  $calls
     * @param  array<int, true>  $claimed
     * @param  array<string, array{named: list<int>, unusable: bool, owner: ?int}>  $items
     */
    private static function collect(array $node, array $path, bool $listEntry, array $calls, array &$claimed, array &$items): void
    {
        if ($listEntry || (! array_is_list($node) && self::names($node) !== [])) {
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
     * `$node` as stored. An object whose own id fields name a refused call
     * keeps only what identifies it ({@see self::sealedItem()}). An object
     * that names one any other way, or sits inside one that does
     * (`$sealed`), keeps its keys with every arguments field holding the
     * marker; an item of its own nested in it is judged by itself. An item
     * of a usable call carries, in its arguments fields, the form its call
     * runs with. In a row holding a refused call, a value nested past
     * {@see self::SEAL_DEPTH} is the marker, whole.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<array-key>  $path
     * @param  array{items: array<string, array{named: list<int>, unusable: bool, owner: ?int}>, calls: list<ToolCall>, refused: array<int, true>, identities: array<string, true>, dropped: array<string, true>}  $walk
     * @return array<array-key, mixed>
     */
    private static function seal(array $node, array $path, array $walk, bool $sealed): array
    {
        $deep = $walk['refused'] !== [] && count($path) + 1 >= self::SEAL_DEPTH;
        if (array_is_list($node)) {
            $out = [];
            foreach ($node as $key => $inner) {
                if (! is_array($inner)) {
                    $out[] = $inner;
                } elseif ($deep) {
                    $out[] = self::MARKER;
                } elseif (! self::isDropped($inner, [...$path, $key], $walk)) {
                    $out[] = self::seal($inner, [...$path, $key], $walk, $sealed);
                }
            }

            return $out;
        }
        $entry = $walk['items'][self::where($path)] ?? null;
        $linked = $walk['identities'] !== [] && self::links($node, count($path), $walk['identities']);
        if (self::namesRefused($entry, $linked, $walk)) {
            return self::sealedItem($node);
        }
        if (! $sealed || self::isOwnItem($node)) {
            $sealed = $linked;
        }
        foreach ($node as $key => $inner) {
            if ($sealed && in_array($key, self::ARGUMENT_KEYS, true)) {
                $node[$key] = self::MARKER;
            } elseif (is_array($inner) && ! $deep && self::isDropped($inner, [...$path, $key], $walk)) {
                unset($node[$key]);
            } elseif (is_array($inner)) {
                $node[$key] = $deep ? self::MARKER : self::seal($inner, [...$path, $key], $walk,
                    ! in_array($key, self::ARGUMENT_KEYS, true) && $sealed && ! (! array_is_list($inner) && self::isOwnItem($inner)));
            }
        }
        if ($sealed || $entry === null) {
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
                ? (is_string($value) ? $walk['calls'][$owner]->argumentsAsJson() : $walk['calls'][$owner]->argumentsAsObject())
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
     * Whether an object names a refused call: by its own id fields, or by a
     * link (`$linked`) unless its own id fields name a usable call (then it
     * keeps its keys, every arguments field in it holding the marker).
     *
     * @param  array{named: list<int>, unusable: bool, owner: ?int}|null  $entry
     * @param  array{refused: array<int, true>}  $walk
     */
    private static function namesRefused(?array $entry, bool $linked, array $walk): bool
    {
        if ($entry !== null && self::namesAny($entry['named'], $walk['refused'])) {
            return true;
        }
        $namesUsable = $entry !== null && array_filter($entry['named'], static fn (int $k): bool => ! isset($walk['refused'][$k])) !== [];

        return $linked && ! $namesUsable;
    }

    /**
     * Whether an object is not stored at all: it names a refused call and is
     * a server or MCP tool use ({@see self::DROPPED_TYPES}) or carries a name
     * that is not text; or it is the result paired with such an item.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<array-key>  $path
     * @param  array{items: array<string, array{named: list<int>, unusable: bool, owner: ?int}>, refused: array<int, true>, identities: array<string, true>, dropped: array<string, true>}  $walk
     */
    private static function isDropped(array $node, array $path, array $walk): bool
    {
        if ($walk['refused'] === []) {
            return false;
        }
        if (is_array($node[ValueObjectMapper::PROPS_KEY] ?? null) && array_key_exists(ValueObjectMapper::CLASS_KEY, $node)) {
            // A stored value object is rebuilt from every property it was
            // stored with: one that would lose one, or be sealed to its
            // identity, is not stored at all.
            $props = $node[ValueObjectMapper::PROPS_KEY];
            $at = [...$path, ValueObjectMapper::PROPS_KEY];
            $linked = $walk['identities'] !== [] && self::links($props, count($at), $walk['identities']);
            if (self::isDropped($props, $at, $walk) || (! array_is_list($props) && self::namesRefused($walk['items'][self::where($at)] ?? null, $linked, $walk))) {
                return true;
            }
            foreach ($props as $key => $value) {
                if (is_array($value) && self::isDropped($value, [...$at, $key], $walk)) {
                    return true;
                }
            }

            return false;
        }

        return self::droppedItself($node, $path, $walk)
            || (! array_is_list($node) && is_string($node['tool_use_id'] ?? null) && isset($walk['dropped'][$node['tool_use_id']]));
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<array-key>  $path
     * @param  array{items: array<string, array{named: list<int>, unusable: bool, owner: ?int}>, refused: array<int, true>, identities: array<string, true>}  $walk
     */
    private static function droppedItself(array $node, array $path, array $walk): bool
    {
        if ($walk['refused'] === [] || array_is_list($node)) {
            return false;
        }
        $type = $node['type'] ?? null;
        if (! (is_string($type) && in_array($type, self::DROPPED_TYPES, true)) && ! (array_key_exists('name', $node) && ! is_string($node['name']))) {
            return false;
        }
        $linked = $walk['identities'] !== [] && self::links($node, count($path), $walk['identities']);

        return self::namesRefused($walk['items'][self::where($path)] ?? null, $linked, $walk);
    }

    /**
     * The ids of every object in `$node`, at any depth, not stored at all.
     *
     * @param  array<array-key, mixed>  $node
     * @param  list<array-key>  $path
     * @param  array{items: array<string, array{named: list<int>, unusable: bool, owner: ?int}>, refused: array<int, true>, identities: array<string, true>}  $walk
     * @param  array<string, true>  $out
     */
    private static function droppedIds(array $node, array $path, array $walk, array &$out): void
    {
        if (is_string($node['id'] ?? null) && self::droppedItself($node, $path, $walk)) {
            $out[$node['id']] = true;
        }
        foreach ($node as $key => $inner) {
            if (is_array($inner) && count($path) + 1 < self::SEAL_DEPTH) {
                self::droppedIds($inner, [...$path, $key], $walk, $out);
            }
        }
    }

    /**
     * Whether `$node` names a refused call other than by its own id fields:
     * any text in it, outside its arguments fields (and a nested function's
     * arguments), at any depth and not inside an item of its own, is a
     * refused call's id or result id. A node too deep to walk to its end
     * names one.
     *
     * @param  array<array-key, mixed>  $node
     * @param  array<string, true>  $identities
     */
    private static function links(array $node, int $depth, array $identities): bool
    {
        foreach ($node as $key => $inner) {
            if (in_array($key, self::ARGUMENT_KEYS, true)) {
                continue;
            }
            if ($key === 'function' && is_array($inner) && ! array_is_list($inner)) {
                foreach ($inner as $name => $value) {
                    if ($name !== 'arguments' && self::linked($value, $depth + 2, $identities)) {
                        return true;
                    }
                }

                continue;
            }
            if (self::linked($inner, $depth + 1, $identities)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$value`, at `$depth`, holds a refused call's identity as text.
     *
     * @param  array<string, true>  $identities
     */
    private static function linked(mixed $value, int $depth, array $identities): bool
    {
        if (is_string($value)) {
            return isset($identities[$value]);
        }
        if (! is_array($value)) {
            return false;
        }
        if ($depth >= self::SEAL_DEPTH) {
            return true;
        }
        if (! array_is_list($value) && self::isOwnItem($value)) {
            return false;
        }
        foreach ($value as $inner) {
            if (self::linked($inner, $depth + 1, $identities)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an object is an item of its own: an own id
     * ({@see self::OWN_ID_KEYS}) and an arguments field, at its top level or
     * under `function`.
     *
     * @param  array<array-key, mixed>  $node
     */
    private static function isOwnItem(array $node): bool
    {
        if (array_filter(self::OWN_ID_KEYS, static fn (string $key): bool => array_key_exists($key, $node)) === []) {
            return false;
        }
        $function = is_array($node['function'] ?? null) ? $node['function'] : [];
        foreach (self::ARGUMENT_KEYS as $key) {
            if (array_key_exists($key, $node) || array_key_exists($key, $function)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An item that holds a refused call's arguments, as stored: only the
     * keys that identify it ({@see self::SEALED_KEEPS}) whose value is text, and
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
            } elseif (in_array($key, self::SEALED_KEEPS, true) && is_string($value)) {
                $out[$key] = $value;
            }
        }

        return $out;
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
     * Whether `$item` names `$call`: one of its own id fields
     * ({@see self::DIRECT_ID_KEYS}) is the call's id or result id.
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
        foreach (self::DIRECT_ID_KEYS as $field) {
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
