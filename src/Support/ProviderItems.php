<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Models\Thread;
use Prism\Harness\Tools\CanonicalJson;
use Prism\Prism\Providers\Anthropic\Support\ContentBlocks;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * What a HOST's assistant row may send of its provider content and its
 * provider item ids (G-387 round 18): the last pass of the replay
 * ({@see ThreadView::placed()}), on the rows in the order they are sent.
 * A row the runtime wrote (the one trust signal, round 16) is sent as
 * stored; only a host's row (Thread::record(), a pre-migration row) is
 * changed, and only by these two rules:
 *
 *  - ITS OWN PROVIDER CONTENT ONLY (G-415, carried from the 0.26 line):
 *    core sends `output_items` (OpenAI) and `content_blocks` (Anthropic) in
 *    place of a row's text and calls, so a host's copy or note carrying
 *    another step's content would send that step's calls, unanswered, and
 *    never its own text. They are kept only when they are the row's own:
 *    their tool items are exactly the row's calls (id and name, as a
 *    multiset), nothing in them answers a call, and their text is the row's
 *    text. Reasoning that cannot be checked against the row (an OpenAI
 *    reasoning item, Anthropic thinking, a call naming a reasoning item) is
 *    another response's: the provider content goes entirely, and the calls
 *    are sent without reasoning. A provider's server-side tool calls and
 *    their results (`provider_tool_calls`, `provider_tool_results`) are
 *    never sent from a host's row, and a row whose provider lists hold an
 *    item of a type a host's row may not send ({@see self::HOST_ITEM_TYPES})
 *    sends none of its provider content or reasoning.
 *  - NO COPIED PROVIDER ITEM ID (G-418): a provider refuses a request that
 *    carries one item id twice ("Duplicate item found with id"), and the
 *    stored shape would refuse every later request of the session. A host
 *    row's COPY of a call ({@see self::withoutCopiedCalls()}: the same id,
 *    tool and arguments while the earlier call has no result, or a row that
 *    re-carries an earlier approval or provider item id) is not sent, nor
 *    are the results that answer it; a host row's provider content holding
 *    an id already sent goes too. A row left with no call and no text is not
 *    sent. A host step that asks an ANSWERED call again under its id (same
 *    tool, same arguments) is a copy too (G-472): sent, its id would appear
 *    twice, and a provider that requires unique ids refuses every later
 *    request of the session.
 *
 * Every call that IS sent is still answered exactly once in its own result
 * run (round 17): the fold answers it as before.
 *
 * @internal
 */
final class ProviderItems
{
    /** Additional-content keys that carry reasoning a host row cannot prove its own. */
    private const REASONING_KEYS = ['thinking', 'thinking_signature', 'thinking_blocks'];

    /**
     * The item types a host's row may send in each provider list, matched
     * exactly. A row holding an item of any other type (a provider's own
     * server or MCP tool use, a hosted tool's call or its result) sends none
     * of its provider content: it is mapped from its text and calls only.
     */
    public const HOST_ITEM_TYPES = [
        'content_blocks' => ['text', 'thinking', 'redacted_thinking', 'tool_use', 'tool_result', 'fallback'],
        'output_items' => ['message', 'reasoning', 'function_call', 'function_call_output'],
    ];

    /**
     * The stored rows with every host step's COPIED calls taken out (G-418),
     * oldest first: what every reader and the replay read
     * ({@see ThreadView::of()}), so no reader lists a request, pauses on a
     * call or wants an outcome for a call the provider is never sent.
     *
     * A host row's call is a COPY when an EARLIER row (the runtime's or a
     * host's) carries a call with the same non-empty id, the same tool name
     * and the same canonical arguments, whether that earlier call is still
     * open or already answered (G-472: an answered call asked again under
     * its id would send the id twice, and a provider that requires unique
     * ids refuses every later request of the session; round 18 kept that
     * repeat as a step). A call that reuses an id for another tool or other
     * arguments is always ANOTHER call (round 13b, G-392). Two identical
     * calls in ONE row are both calls (a row's keys count only after it).
     *
     * A row that re-carries an approval id an earlier row asked for, or an
     * item id an earlier row's provider content carries, is a copy of that
     * whole row once its copied calls are gone (below).
     *
     * Each request issued for a copied call goes with it, and so does the
     * row's provider content (it is no longer the row's own). A row left
     * with no call is no row at all when it has no text or re-carries an
     * earlier row's approval or provider item ids (a copy of the whole row:
     * it neither ends a paused step nor is sent); one left with its own
     * text only is a text row, not a step. Results
     * after it belong to the step before it, where the fold answers each
     * call once.
     *
     * @template TRow of array{position: int, type: string, run_id?: ?string, harness?: bool, payload: array<array-key, mixed>}
     *
     * @param  list<TRow>  $rows  oldest first
     * @return list<TRow>
     */
    public static function withoutCopiedCalls(array $rows): array
    {
        // By call key: how many earlier calls carry it.
        $carried = [];
        $askedIds = [];
        $itemIds = [];
        $removed = [];
        foreach ($rows as $k => $row) {
            $payload = $row['payload'];
            if ($row['type'] !== MessageMapper::TYPE_ASSISTANT || ! is_array($payload['tool_calls'] ?? null)) {
                continue;
            }
            $content = is_array($payload['additional_content'] ?? null) ? $payload['additional_content'] : [];
            $asked = [];
            foreach (is_array($payload['tool_approval_requests'] ?? null) ? $payload['tool_approval_requests'] : [] as $request) {
                if (is_array($request) && is_scalar($request['approval_id'] ?? null)) {
                    $asked[] = (string) $request['approval_id'];
                }
            }
            $items = self::contentIds($content);
            $copiesState = array_intersect($asked, array_keys($askedIds)) !== [] || array_intersect($items, array_keys($itemIds)) !== [];
            $harness = StepRows::isHarnessRow($row);
            $kept = [];
            $dropped = [];
            $own = [];
            foreach ($payload['tool_calls'] as $key => $call) {
                $same = self::callKey($call);
                if (! $harness && $same !== null && isset($carried[$same])) {
                    $dropped[] = is_array($call) && is_scalar($call['id'] ?? null) ? (string) $call['id'] : '';

                    continue;
                }
                if ($same !== null) {
                    $own[$same] = ($own[$same] ?? 0) + 1;
                }
                $kept[$key] = $call;
            }
            foreach ($own as $same => $count) {
                $carried[$same] = ($carried[$same] ?? 0) + $count;
            }
            $askedIds += array_fill_keys($asked, true);
            $itemIds += array_fill_keys($items, true);
            if ($dropped === []) {
                continue;
            }
            $keptIds = array_map(static fn (mixed $call): string => is_array($call) && is_scalar($call['id'] ?? null) ? (string) $call['id'] : '', $kept);
            $payload['tool_calls'] = array_is_list($payload['tool_calls']) ? array_values($kept) : $kept;
            if (is_array($payload['tool_approval_requests'] ?? null)) {
                $payload['tool_approval_requests'] = array_values(array_filter($payload['tool_approval_requests'],
                    static fn (mixed $request): bool => ! (is_array($request) && is_scalar($request['tool_call_id'] ?? null)
                        && in_array((string) $request['tool_call_id'], $dropped, true) && ! in_array((string) $request['tool_call_id'], $keptIds, true))));
            }
            if (is_array($payload['additional_content'] ?? null)) {
                unset($payload['additional_content']['output_items'], $payload['additional_content']['content_blocks']);
            }
            // A row that was nothing but a copy (no call and no text left) is
            // no row at all: it neither ends a paused step nor is sent.
            // Text too, when the row re-carries an earlier row's approval or
            // provider item ids: it is a copy of that whole row.
            if ($kept === [] && ($copiesState || trim(is_string($payload['content'] ?? null) ? $payload['content'] : '') === '')) {
                $removed[$k] = true;

                continue;
            }
            $rows[$k]['payload'] = $payload;
        }

        return array_values(array_filter($rows, static fn (int $k): bool => ! isset($removed[$k]), ARRAY_FILTER_USE_KEY));
    }

    /** A stored call's identity as a copy is judged: id, tool name, canonical arguments; null for no id. */
    private static function callKey(mixed $call): ?string
    {
        if (! is_array($call) || ! is_string($call['id'] ?? null) || $call['id'] === '') {
            return null;
        }
        $name = is_string($call['name'] ?? null) ? $call['name'] : '';

        return strlen($call['id']).':'.$call['id'].'|'.strlen($name).':'.$name.'|'.CanonicalJson::digest(self::canonicalArguments($call['arguments'] ?? []));
    }

    /**
     * Arguments as they are keyed and replayed (round 18, coordinator ruling
     * on string arguments): a stored string that decodes to a JSON object or
     * list IS that value; an empty string is `{}` (no arguments); any other
     * string or scalar is `{"$raw": value}`, never `{}`, so two different
     * raw values are never one call.
     */
    public static function canonicalArguments(mixed $arguments): mixed
    {
        if (is_array($arguments)) {
            return $arguments;
        }
        if ($arguments === '') {
            return [];
        }
        if (is_object($arguments)) {
            // A JSON object read as an object (an empty `{}`, say).
            $arguments = (string) json_encode($arguments);
        }
        if (is_string($arguments)) {
            $decoded = json_decode($arguments, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            // Text core runs with no arguments ("null", "0"), as an earlier
            // build stored it: keyed as what ran, `{}` (G-472), so a copy
            // stored as `{}` is that call. Text core refuses stays raw.
            $call = new ToolCall('', 'arguments', $arguments);
            if (! $call->hasMalformedArguments()) {
                return $call->arguments();
            }
        }

        return ['$raw' => $arguments];
    }

    /**
     * A row's tool calls with each stored string of arguments that decodes
     * to a JSON object or list replayed as that value, and an empty string
     * as `{}`, so a provider is sent one shape however the row was stored.
     * Other values are left as stored.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function withDecodedArguments(array $payload): array
    {
        if (! is_array($payload['tool_calls'] ?? null)) {
            return $payload;
        }
        foreach ($payload['tool_calls'] as $k => $call) {
            if (is_array($call) && is_string($call['arguments'] ?? null)) {
                $decoded = $call['arguments'] === '' ? [] : json_decode($call['arguments'], true);
                if (is_array($decoded)) {
                    $payload['tool_calls'][$k]['arguments'] = $decoded;
                }
            }
        }

        return $payload;
    }

    /**
     * The last pass of the replay, on the rows in the order they are sent:
     * each host row keeps only its own provider content (G-415), and none
     * whose item id was already sent (G-418: a copied text row's message
     * id, say). Its calls were settled by {@see self::withoutCopiedCalls()}.
     *
     * @param  list<array{type: string, payload: array<array-key, mixed>, harness: bool}>  $rows  in the order they are sent
     * @return list<array{type: string, payload: array<array-key, mixed>, harness: bool}>
     */
    public static function ofHostRows(array $rows): array
    {
        $seen = [];
        foreach ($rows as $row) {
            if ($row['harness'] && $row['type'] === MessageMapper::TYPE_ASSISTANT) {
                foreach (self::idsOf($row['payload']) as $id) {
                    $seen[$id] = true;
                }
            }
        }
        $out = [];
        foreach ($rows as $row) {
            if ($row['harness'] || $row['type'] !== MessageMapper::TYPE_ASSISTANT) {
                $out[] = $row;

                continue;
            }
            $payload = self::ownContent($row['payload']);
            $content = is_array($payload['additional_content'] ?? null) ? $payload['additional_content'] : [];
            if (array_filter(self::contentIds($content), static fn (string $id): bool => isset($seen[$id])) !== []) {
                unset($content['output_items'], $content['content_blocks']);
            }
            $calls = is_array($payload['tool_calls'] ?? null) ? array_values($payload['tool_calls']) : [];
            $text = is_string($payload['content'] ?? null) ? $payload['content'] : '';
            $payload['additional_content'] = self::withOwnOrder($content, $calls, $text);
            foreach (self::idsOf($payload) as $id) {
                $seen[$id] = true;
            }
            if ($calls === [] && $text === '') {
                // Nothing of its own left to send (a copy with no call of its own).
                continue;
            }
            $out[] = [...$row, 'payload' => $payload];
        }

        return $out;
    }

    /**
     * A host row's payload with only the provider content that is its own
     * (G-415), and no reasoning it cannot prove its own.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function ownContent(array $payload): array
    {
        $content = is_array($payload['additional_content'] ?? null) ? $payload['additional_content'] : [];
        $calls = is_array($payload['tool_calls'] ?? null) ? array_values(array_filter($payload['tool_calls'], 'is_array')) : [];
        $text = is_string($payload['content'] ?? null) ? $payload['content'] : '';
        if (! self::holdsHostTypesOnly($content)) {
            foreach (['output_items', 'content_blocks', ...self::REASONING_KEYS] as $key) {
                unset($content[$key]);
            }
        }
        if (self::carriesReasoning($content, $calls)) {
            foreach (['output_items', 'content_blocks', ...self::REASONING_KEYS] as $key) {
                unset($content[$key]);
            }
            $payload['tool_calls'] = array_map(static fn (array $call): array => [...$call, 'reasoning_id' => null, 'reasoning_summary' => null], $calls);
        }
        $multiset = self::callMultiset($calls);
        if (is_array($content['output_items'] ?? null) && ! self::outputItemsAreOwn(array_values($content['output_items']), $multiset, $text)) {
            unset($content['output_items']);
        }
        if (is_array($content['content_blocks'] ?? null) && ! self::contentBlocksAreOwn(array_values($content['content_blocks']), $multiset, $text)) {
            unset($content['content_blocks']);
        }
        // A provider's server-side tool calls and their results are the
        // provider's own record of a response: a host's row never sends them.
        unset($content['provider_tool_calls'], $content['provider_tool_results']);
        $payload['additional_content'] = $content;

        return $payload;
    }

    /**
     * Whether every item of a host row's provider lists is of a type a host's
     * row may send ({@see self::HOST_ITEM_TYPES}).
     *
     * @param  array<array-key, mixed>  $content
     */
    private static function holdsHostTypesOnly(array $content): bool
    {
        foreach (self::HOST_ITEM_TYPES as $list => $types) {
            foreach (is_array($content[$list] ?? null) ? $content[$list] : [] as $item) {
                if (! is_array($item) || ! is_string($item['type'] ?? null) || ! in_array($item['type'], $types, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * PHP's own map order (not a cross-language shape): with no provider
     * content, core's OpenAI map sends a row's calls, then its text, which
     * parts each call from its output. A host row with calls and text is
     * given its own items in a response's order instead: its text, then its
     * calls.
     *
     * @param  array<array-key, mixed>  $content
     * @param  list<mixed>  $calls
     * @return array<array-key, mixed>
     */
    private static function withOwnOrder(array $content, array $calls, string $text): array
    {
        if ($calls === [] || $text === '' || isset($content['output_items']) || isset($content['content_blocks'])) {
            return $content;
        }
        $items = [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]]];
        foreach ($calls as $call) {
            $call = is_array($call) ? $call : [];
            $arguments = $call['arguments'] ?? [];
            $items[] = ['type' => 'function_call', 'id' => $call['id'] ?? '', 'call_id' => $call['result_id'] ?? null, 'name' => $call['name'] ?? '',
                'arguments' => is_string($arguments) ? $arguments : (string) json_encode($arguments === [] ? new \stdClass : $arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        }
        $content['output_items'] = $items;

        return $content;
    }

    /**
     * Every provider item id an assistant payload carries: its calls' ids,
     * result ids and reasoning ids, and its provider content's item ids.
     *
     * @param  array<array-key, mixed>  $payload
     * @return list<string>
     */
    public static function idsOf(array $payload): array
    {
        $ids = [];
        foreach (is_array($payload['tool_calls'] ?? null) ? $payload['tool_calls'] : [] as $call) {
            if (is_array($call)) {
                $ids = [...$ids, ...self::nonEmpty([$call['id'] ?? null, $call['result_id'] ?? null, $call['reasoning_id'] ?? null])];
            }
        }
        $content = is_array($payload['additional_content'] ?? null) ? $payload['additional_content'] : [];

        return array_values(array_unique([...$ids, ...self::contentIds($content)]));
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return list<string>
     */
    private static function contentIds(array $content): array
    {
        $ids = [];
        foreach (is_array($content['output_items'] ?? null) ? $content['output_items'] : [] as $item) {
            if (is_array($item)) {
                $ids = [...$ids, ...self::nonEmpty([$item['id'] ?? null, is_string($item['type'] ?? null) && str_ends_with($item['type'], '_call') ? ($item['call_id'] ?? null) : null])];
            }
        }
        foreach (is_array($content['content_blocks'] ?? null) ? $content['content_blocks'] : [] as $block) {
            if (is_array($block)) {
                $ids = [...$ids, ...self::nonEmpty([$block['id'] ?? null])];
            }
        }

        return $ids;
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string>
     */
    private static function nonEmpty(array $values): array
    {
        return array_values(array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== ''));
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @param  list<array<array-key, mixed>>  $calls
     */
    private static function carriesReasoning(array $content, array $calls): bool
    {
        foreach (self::REASONING_KEYS as $key) {
            if (! empty($content[$key])) {
                return true;
            }
        }
        foreach (is_array($content['output_items'] ?? null) ? $content['output_items'] : [] as $item) {
            if (is_array($item) && ($item['type'] ?? null) === 'reasoning') {
                return true;
            }
        }
        foreach (is_array($content['content_blocks'] ?? null) ? $content['content_blocks'] : [] as $block) {
            if (is_array($block) && in_array($block['type'] ?? null, ContentBlocks::THINKING_TYPES, true)) {
                return true;
            }
        }
        foreach ($calls as $call) {
            if (($call['reasoning_id'] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<array-key, mixed>>  $calls
     * @return list<string> each call's id and name, length-prefixed, sorted
     */
    private static function callMultiset(array $calls): array
    {
        $out = array_map(static fn (array $call): string => self::key($call['id'] ?? '', $call['name'] ?? ''), $calls);
        sort($out);

        return $out;
    }

    private static function key(mixed $id, mixed $name): string
    {
        $id = is_scalar($id) ? (string) $id : '';
        $name = is_scalar($name) ? (string) $name : '';

        return strlen($id).':'.$id.'|'.$name;
    }

    /**
     * OpenAI output items are the row's own: their function calls are the
     * row's calls, no item answers a call, and their text is the row's text
     * as core reads it (every message, the final answer, or the last message).
     *
     * @param  list<mixed>  $items
     * @param  list<string>  $calls
     */
    private static function outputItemsAreOwn(array $items, array $calls, string $text): bool
    {
        $tools = [];
        $texts = [];
        foreach ($items as $item) {
            $type = is_array($item) && is_string($item['type'] ?? null) ? $item['type'] : null;
            // Anything that answers a call (function_call_output, any
            // *_output) is never a row's own; every tool-shaped item (any
            // *_call: function_call, custom_tool_call, mcp_call, a hosted
            // tool's call) counts against the row's calls, so an item of a
            // kind the row cannot hold fails closed.
            if (! is_array($item) || ($type !== null && str_ends_with($type, '_output'))) {
                return false;
            }
            if ($type !== null && str_ends_with($type, '_call')) {
                $tools[] = self::key($item['id'] ?? '', $item['name'] ?? '');
            }
            if (($item['type'] ?? null) === 'message') {
                $part = '';
                foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $piece) {
                    if (is_array($piece) && ($piece['type'] ?? null) === 'output_text' && is_scalar($piece['text'] ?? null)) {
                        $part .= (string) $piece['text'];
                    }
                }
                $texts[] = $part;
            }
        }
        sort($tools);
        if ($tools !== $calls) {
            return false;
        }

        /** @var array<int, array<string, mixed>> $items */
        return in_array($text, [implode('', $texts), OutputItems::text($items), OutputItems::finalMessageText($items)], true);
    }

    /**
     * Anthropic content blocks are the row's own: the tool_use blocks of the
     * model that served the response are the row's calls, no block answers a
     * call, and the text blocks are the row's text.
     *
     * @param  list<mixed>  $blocks
     * @param  list<string>  $calls
     */
    private static function contentBlocksAreOwn(array $blocks, array $calls, string $text): bool
    {
        $texts = '';
        foreach ($blocks as $block) {
            // Any *tool_result block answers a call: never a row's own.
            if (! is_array($block) || (is_string($block['type'] ?? null) && str_ends_with($block['type'], 'tool_result'))) {
                return false;
            }
            if (($block['type'] ?? null) === 'text' && is_scalar($block['text'] ?? null)) {
                $texts .= (string) $block['text'];
            }
        }
        $tools = [];
        /** @var array<int, array<string, mixed>> $serving */
        $serving = $blocks;
        foreach (ContentBlocks::servingBlocks($serving) as $block) {
            // Every *tool_use block (tool_use, server_tool_use, mcp_tool_use).
            if (is_string($block['type'] ?? null) && str_ends_with($block['type'], 'tool_use')) {
                $tools[] = self::key($block['id'] ?? '', $block['name'] ?? '');
            }
        }
        sort($tools);

        return $tools === $calls && $texts === $text;
    }
}
