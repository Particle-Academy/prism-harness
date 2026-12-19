<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Exceptions\UnreplayableStoredContent;
use Prism\Harness\Tools\CanonicalJson;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The ids a request sends its tool calls under (harness-wire-ids-v1): no id
 * twice in one request, whatever ids the messages hold.
 *
 * One USED set per request, filled oldest message first with every id the
 * request sends: call ids, result ids, OpenAI Responses item ids and call
 * ids. The first use of an id is sent as it is. A later call whose id is
 * already used is sent under the first candidate ({@see self::candidate()})
 * not used yet, and that candidate joins USED. A call whose result id equals
 * its id keeps the two equal; otherwise each is renamed on its own.
 *
 * Each result is sent with its call's ids. A result pairs only with the
 * latest assistant message with calls before it (a text-only message does
 * not change which): that message and every tool-result message after it, up
 * to the next assistant message with calls, are one STEP, and its results
 * are placed together ({@see self::placed()}), then paired with the step's
 * calls strictly in order: the n-th result naming an id answers the n-th
 * call with that id. A step is refused before anything is sent
 * ({@see DuplicateToolCallId}) when its results answer some but not all of
 * the calls sharing an id, or more of them than there are; when a result
 * paired with a call whose id another call ANYWHERE IN THE REQUEST shares
 * (in its own step or another) names another tool, or carries other
 * arguments (absent or empty arguments make no claim); or when a result
 * names no call of its step under an id the request already used. Only a
 * call whose id appears once in the whole request leaves its result
 * uncompared. A result naming no call of its step under an unused
 * id is sent under its own id, which joins USED.
 *
 * Replayed stored content that holds no call counts too
 * ({@see self::counts()}): a stored tool_use block or function_call item
 * that no call of its message holds counts by its id (and an item by its
 * call_id) when finding the ids that repeat, and a result naming no call
 * that names it is compared with its stored name and arguments where its
 * id repeats.
 *
 * Approval requests in the messages name their call's wire id, and replayed
 * provider content (Anthropic `content_blocks` tool_use blocks, OpenAI
 * `output_items` function calls) carries it too.
 *
 * ON THE WIRE ONLY: what is stored, what a decision is bound to and which
 * call a result belongs to stay keyed by the original ids. A wire id depends
 * only on earlier messages, so request k is sent again unchanged inside
 * request k+1, and a message nothing renames is returned as the same object.
 *
 * @internal
 */
final class WireIds
{
    /** The longest id the harness sends. */
    public const CAP = 64;

    /**
     * @param  array<int, Message>  $messages  in the order they are sent
     * @return list<Message>
     *
     * @throws DuplicateToolCallId
     * @throws UnreplayableStoredContent
     */
    public static function messages(array $messages): array
    {
        $messages = array_values($messages);
        $requested = self::counts($messages);
        $used = [];
        /** @var list<array{id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>, wire: array{0: ?string, 1: ?string}}> $stored the latest step's stored content holding no call, each until a result names it */
        $stored = [];
        /** @var array{calls: list<ToolCall>, wire: list<array{0: string, 1: ?string}>}|null $step */
        $step = null;
        /** @var array<int, list<array{0: ToolResult, 1: int|null}>> $answers by message index, each result of the step as placed, with the call it answers */
        $answers = [];
        $out = [];
        foreach ($messages as $at => $message) {
            if ($message instanceof AssistantMessage) {
                $calls = array_values($message->toolCalls);
                $items = self::items($message, $calls);
                self::refuseUnheldSharing($message, $items, $calls);
                if ($calls === [] && $items === []) {
                    $out[] = $message;

                    continue;
                }
                $wire = [];
                foreach ($calls as $call) {
                    $id = self::claim($call->id, $used);
                    $result = match (true) {
                        $call->resultId === null => null,
                        $call->resultId === $call->id => $id,
                        default => self::claim($call->resultId, $used),
                    };
                    $wire[] = [$id, $result];
                }
                // Stored content holding no call is renamed as a call is,
                // after the message's calls, in the order it is stored.
                foreach ($items as $k => $item) {
                    if ($item['call'] !== null) {
                        continue;
                    }
                    $id = $item['id'] === null || $item['id'] === '' ? $item['id'] : self::claim($item['id'], $used);
                    $callId = match (true) {
                        $item['callId'] === null || $item['callId'] === '' => $item['callId'],
                        $item['callId'] === $item['id'] => $id,
                        default => self::claim($item['callId'], $used),
                    };
                    $items[$k]['wire'] = [$id, $callId];
                }
                $stored = array_values(array_filter($items, static fn (array $item): bool => $item['call'] === null));
                if ($calls !== []) {
                    $step = ['calls' => $calls, 'wire' => $wire];
                    $answers = self::step($messages, $at, $calls, $requested);
                }
                $out[] = self::assistant($message, $calls, $wire, $calls === [] ? [] : self::ranAfter($messages, $at, $calls), $items);

                continue;
            }
            if ($message instanceof ToolResultMessage) {
                $out[] = self::results($message, $step, $answers[$at] ?? null, $used, $stored, $requested);

                continue;
            }
            $out[] = $message;
        }

        return $out;
    }

    /**
     * `$messages` under wire ids ({@see self::messages()}) as a provider is
     * sent them: a call with no call id carries its wire id as one, and each
     * result answering it by that id with no call id carries it too, so a
     * provider that pairs by call id (OpenAI Responses) is never sent one
     * empty. Wire ids are distinct across the request, ids and call ids
     * alike, so a call's id names exactly one call. A provider that pairs by
     * the id alone sends nothing of it.
     *
     * @param  array<int, Message>  $messages  in the order they are sent
     * @return list<Message>
     *
     * @throws DuplicateToolCallId
     * @throws UnreplayableStoredContent
     */
    public static function sent(array $messages): array
    {
        return self::withCallIds(self::messages($messages));
    }

    /**
     * Messages already under wire ids ({@see self::messages()}), each call
     * with no call id given its wire id as one, and each result answering it
     * by that id with none given it too ({@see self::sent()}).
     *
     * @param  list<Message>  $out
     * @return list<Message>
     */
    public static function withCallIds(array $out): array
    {
        $ids = [];
        foreach ($out as $at => $message) {
            if (! $message instanceof AssistantMessage) {
                continue;
            }
            $calls = array_values($message->toolCalls);
            $filled = array_map(static fn (ToolCall $call): ToolCall => $call->resultId !== null ? $call
                : new ToolCall($call->id, $call->name, $call->arguments, $call->id, $call->reasoningId, $call->reasoningSummary), $calls);
            foreach ($calls as $call) {
                if ($call->resultId === null) {
                    $ids[$call->id] = true;
                }
            }
            if ($filled !== $calls) {
                $out[$at] = self::copied($message, new AssistantMessage($message->content, $filled, $message->additionalContent, $message->toolApprovalRequests));
            }
        }
        foreach ($out as $at => $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }
            $results = array_values($message->toolResults);
            $filled = array_map(static fn (ToolResult $result): ToolResult => $result->toolCallResultId === null && isset($ids[$result->toolCallId])
                ? new ToolResult($result->toolCallId, $result->toolName, $result->args, $result->result, $result->toolCallId, $result->artifacts)
                : $result, $results);
            if ($filled !== $results) {
                $out[$at] = self::copied($message, new ToolResultMessage($filled, $message->toolApprovalResponses));
            }
        }

        return $out;
    }

    /**
     * `$copy` with `$message`'s provider options and cache hint.
     *
     * @template TMessage of AssistantMessage|ToolResultMessage
     *
     * @param  TMessage  $copy
     * @return TMessage
     */
    private static function copied(AssistantMessage|ToolResultMessage $message, AssistantMessage|ToolResultMessage $copy): AssistantMessage|ToolResultMessage
    {
        /** @var array<string, mixed> $options */
        $options = $message->providerOptions();
        $copy->withProviderOptions($options);
        if (($stability = $message->cacheStability()) !== null) {
            $copy->withCacheHint($stability, $message->cacheTtl());
        }

        return $copy;
    }

    /**
     * The results of the step whose calls are at `$at`, by the message that
     * holds them: placed ({@see self::placed()}) across all of the step's
     * tool-result messages, then given back to those messages in the places
     * they held, each message keeping its number of results; and each with
     * the call it answers, paired strictly in order. Refused when the
     * pairing is ambiguous, or a result contradicts a call whose id the
     * request holds more than once.
     *
     * @param  list<Message>  $messages
     * @param  list<ToolCall>  $calls
     * @param  array{ids: array<string, int>, callIds: array<string, int>}  $requested  {@see self::counts()}
     * @return array<int, list<array{0: ToolResult, 1: int|null}>>
     *
     * @throws DuplicateToolCallId
     */
    private static function step(array $messages, int $at, array $calls, array $requested): array
    {
        $holders = [];
        $results = [];
        for ($i = $at + 1, $n = count($messages); $i < $n; $i++) {
            $message = $messages[$i];
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                break;
            }
            if ($message instanceof ToolResultMessage) {
                foreach (array_values($message->toolResults) as $result) {
                    $holders[] = $i;
                    $results[] = $result;
                }
            }
        }
        $placed = self::placed($calls, $results);
        $takers = self::inOrder($calls, $placed);

        $called = [];
        foreach ($calls as $call) {
            $called[$call->id] = ($called[$call->id] ?? 0) + 1;
        }
        $naming = [];
        foreach ($placed as $k => $result) {
            if (isset($called[$result->toolCallId])) {
                $naming[$result->toolCallId] = ($naming[$result->toolCallId] ?? 0) + 1;
            }
            $taker = $takers[$k];
            if ($taker !== null && self::repeats($requested, $calls[$taker]) && self::contradicts($calls[$taker], $result)) {
                throw self::refused($result->toolCallId, $result);
            }
        }
        foreach ($naming as $id => $count) {
            if ($count !== $called[$id]) {
                $named = array_values(array_filter($placed, static fn (ToolResult $result): bool => $result->toolCallId === $id));
                throw self::refused($id, ...$named);
            }
        }

        $out = [];
        foreach ($placed as $k => $result) {
            $out[$holders[$k]][] = [$result, $takers[$k]];
        }

        return $out;
    }

    /**
     * How often the whole request holds each id: every step's calls by their
     * id, and by their call id (their id where they carry none, the call id
     * they are sent under); and every replayed
     * stored tool_use block or function_call item no call of its message
     * holds ({@see self::items()}), by its id, and an item by its
     * call_id. An empty id is no id.
     *
     * @internal
     *
     * @param  array<int, Message>  $messages
     * @return array{ids: array<string, int>, callIds: array<string, int>}
     */
    public static function counts(array $messages): array
    {
        $ids = [];
        $callIds = [];
        foreach ($messages as $message) {
            if (! $message instanceof AssistantMessage) {
                continue;
            }
            $keys = [];
            foreach ($message->toolCalls as $call) {
                $keys[] = [$call->id, $call->resultId ?? $call->id];
            }
            foreach (self::items($message, array_values($message->toolCalls)) as $item) {
                if ($item['call'] === null) {
                    $keys[] = [$item['id'], $item['callId']];
                }
            }
            foreach ($keys as [$id, $callId]) {
                if ($id !== null && $id !== '') {
                    $ids[$id] = ($ids[$id] ?? 0) + 1;
                }
                if ($callId !== null && $callId !== '') {
                    $callIds[$callId] = ($callIds[$callId] ?? 0) + 1;
                }
            }
        }

        return ['ids' => $ids, 'callIds' => $callIds];
    }

    /**
     * Whether another call or stored item of the request shares the call's
     * id, or its call id.
     *
     * @internal
     *
     * @param  array{ids: array<string, int>, callIds: array<string, int>}  $counts  {@see self::counts()}
     */
    public static function repeats(array $counts, ToolCall $call): bool
    {
        return ($counts['ids'][$call->id] ?? 0) > 1
            || ($counts['callIds'][$call->resultId ?? $call->id] ?? 0) > 1;
    }

    /**
     * The message's replayed stored tool_use blocks and function_call items,
     * in the order they are stored, each with the call that holds it, or
     * null when none does. An item goes with its OWN call: a call not yet
     * holding one with its id (an item: or its call id as the call's call
     * id), its stored tool name and its arguments, compared canonically
     * (unusable arguments compare equal only to unusable arguments). Calls
     * equal in all three are held in their order. There is no other way to
     * hold a call: an item that matches none holds no call.
     *
     * @param  list<ToolCall>  $calls
     * @return list<array{key: string, at: array-key, id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>, call: ?int, wire: array{0: ?string, 1: ?string}}>
     */
    private static function items(AssistantMessage $message, array $calls): array
    {
        $items = [];
        foreach (['content_blocks' => 'tool_use', 'output_items' => 'function_call'] as $key => $type) {
            $list = $message->additionalContent[$key] ?? null;
            foreach (is_array($list) ? $list : [] as $at => $item) {
                if (! is_array($item) || ($item['type'] ?? null) !== $type) {
                    continue;
                }
                // The arguments as core reads them (its canonical form), or
                // null when core refuses them.
                $raw = $type === 'tool_use' ? ($item['input'] ?? null) : ($item['arguments'] ?? null);
                $probe = new ToolCall('', '', is_object($raw) ? (string) json_encode($raw) : (is_array($raw) || is_string($raw) ? $raw : (string) json_encode($raw)));
                $args = $probe->hasMalformedArguments() ? null : $probe->arguments();
                $id = is_string($item['id'] ?? null) ? $item['id'] : null;
                $callId = $type === 'function_call' && is_string($item['call_id'] ?? null) ? $item['call_id'] : null;
                $items[] = [
                    'key' => $key, 'at' => $at, 'id' => $id, 'callId' => $callId,
                    'name' => is_string($item['name'] ?? null) ? $item['name'] : '',
                    'args' => is_array($args) ? $args : null,
                    'call' => null,
                    'wire' => [$id, $callId],
                ];
            }
        }
        $held = [];
        foreach ($items as $k => $item) {
            foreach ($calls as $c => $call) {
                if (isset($held[$c])) {
                    continue;
                }
                $named = ($item['id'] !== null && $item['id'] === $call->id)
                    || ($item['callId'] !== null && $item['callId'] === $call->resultId);
                $callArgs = UnusableCalls::unusable($call) ? null : CanonicalJson::digest($call->arguments());
                $itemArgs = $item['args'] === null ? null : CanonicalJson::digest($item['args']);
                if ($named && $item['name'] === $call->name && $itemArgs === $callArgs) {
                    $held[$c] = true;
                    $items[$k]['call'] = $c;

                    break;
                }
            }
        }

        return $items;
    }

    /**
     * The refusal, naming the stored row it comes from (the first of
     * `$from` read from exactly one, {@see StoredRows}) and `$callId`, or
     * no row when none is known.
     */
    private static function refused(string $callId, object ...$from): DuplicateToolCallId
    {
        foreach ($from as $value) {
            $position = StoredRows::of($value);
            if ($position !== null) {
                return DuplicateToolCallId::ambiguous($position, $callId);
            }
        }

        return DuplicateToolCallId::ambiguous();
    }

    /**
     * Refused: a replayed item that holds no call of its message while its
     * id, or its call id, is the id or the call id of a call there. It
     * states that call with another name or other arguments, so it can be
     * neither sent beside the call nor dropped from the row without
     * deciding which of the two the model made. The name decides first: an
     * item naming a tool no call sharing its id names is unreplayable stored
     * content, whatever its arguments; an item naming the same tool with
     * other arguments is a second call under one id.
     *
     * @param  list<array{key: string, at: array-key, id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>, call: ?int, wire: array{0: ?string, 1: ?string}}>  $items
     * @param  list<ToolCall>  $calls
     *
     * @throws DuplicateToolCallId
     * @throws UnreplayableStoredContent
     */
    private static function refuseUnheldSharing(AssistantMessage $message, array $items, array $calls): void
    {
        foreach ($items as $item) {
            if ($item['call'] !== null) {
                continue;
            }
            $sharing = array_filter($calls, static fn (ToolCall $call): bool => ($item['id'] !== null && $item['id'] !== ''
                    && in_array($item['id'], [$call->id, $call->resultId], true))
                || ($item['callId'] !== null && $item['callId'] !== '' && in_array($item['callId'], [$call->id, $call->resultId], true)));
            if ($sharing === []) {
                continue;
            }
            $named = array_filter($sharing, static fn (ToolCall $call): bool => $call->name === $item['name']);
            throw $named === [] ? UnreplayableStoredContent::otherTool() : self::refused((string) ($item['id'] ?? $item['callId']), $message);
        }
    }

    /**
     * One step's results in the order they are sent (the reorder rule, the
     * same in every language). A step whose call ids are all distinct keeps
     * its row order. Otherwise a result whose id has one call in the step
     * goes to that call; where the id repeats, the results with that id and
     * the tool name they are STORED with fill the calls with that id and that
     * name in row order. A result is unplaceable when its id repeats and it
     * has no name, when no call of the step has its id, or when its (id,
     * name) group has more results than calls; then the whole step keeps its
     * row order. The results are sorted by the call each goes to, stably.
     * Arguments never place a result.
     *
     * @param  list<ToolCall>  $calls
     * @param  list<ToolResult>  $results
     * @return list<ToolResult>
     */
    private static function placed(array $calls, array $results): array
    {
        $ids = array_map(static fn (ToolCall $call): string => $call->id, $calls);
        if (count(array_unique($ids)) === count($ids)) {
            return $results;
        }
        $filled = [];
        $places = [];
        foreach ($results as $k => $result) {
            $withId = array_keys($ids, $result->toolCallId, true);
            if ($withId === [] || (count($withId) > 1 && $result->toolName === '')) {
                return $results;
            }
            $group = count($withId) === 1 ? $withId
                : array_values(array_filter($withId, static fn (int $at): bool => $calls[$at]->name === $result->toolName));
            // By id alone where the id has one call, else by id and name.
            $key = strlen($result->toolCallId).':'.$result->toolCallId.(count($withId) === 1 ? '' : ':'.$result->toolName);
            $next = $filled[$key] ?? 0;
            if ($next >= count($group)) {
                return $results;
            }
            $filled[$key] = $next + 1;
            $places[$k] = $group[$next];
        }
        $order = array_keys($results);
        usort($order, static fn (int $a, int $b): int => [$places[$a], $a] <=> [$places[$b], $b]);

        return array_map(static fn (int $k): ToolResult => $results[$k], $order);
    }

    /**
     * The call each result answers, strictly in order: the n-th result
     * naming an id answers the n-th call with that id, or none.
     *
     * @param  list<ToolCall>  $calls
     * @param  list<ToolResult>  $results
     * @return list<int|null>
     */
    private static function inOrder(array $calls, array $results): array
    {
        $taken = [];
        $out = [];
        foreach ($results as $result) {
            $id = $result->toolCallId;
            $nth = $taken[$id] = ($taken[$id] ?? 0) + 1;
            $out[] = self::nthCall($calls, $id, $nth);
        }

        return $out;
    }

    /**
     * Whether a result names a tool other than its call's (by the name it
     * was stored with, {@see ToolResultRuns::storedName()}), or carries
     * arguments other than its call's. A result with no tool name, or with
     * absent or empty arguments, makes no claim through them; nor does a
     * call whose arguments are not usable.
     */
    private static function contradicts(ToolCall $call, ToolResult $result): bool
    {
        // By the name it was stored with, not one the replay gave it.
        $name = ToolResultRuns::storedName($result);
        if ($name !== '' && $name !== $call->name) {
            return true;
        }
        if ($result->args === [] || $call->hasMalformedArguments()) {
            return false;
        }

        return CanonicalJson::digest($result->args) !== CanonicalJson::digest($call->arguments());
    }

    /**
     * The first stored item holding no call that `$result` names, by id or by
     * call id, is taken by it, and the result follows its wire ids; where that item's id or call id repeats in the
     * request, a result naming another tool or stating other arguments is
     * refused. Absent or empty arguments make no claim.
     *
     * @param  list<array{key: string, at: array-key, id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>, call: ?int, wire: array{0: ?string, 1: ?string}}>  $stored
     * @param  array{ids: array<string, int>, callIds: array<string, int>}  $requested
     * @return array{key: string, at: array-key, id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>, call: ?int, wire: array{0: ?string, 1: ?string}}|null the item the result names, if any
     *
     * @throws DuplicateToolCallId
     */
    private static function checkStored(ToolResult $result, array &$stored, array $requested): ?array
    {
        foreach ($stored as $k => $item) {
            if (! (($item['id'] !== null && $item['id'] === $result->toolCallId)
                || ($item['callId'] !== null && $item['callId'] === $result->toolCallResultId))) {
                continue;
            }
            array_splice($stored, $k, 1);
            $repeats = ($item['id'] !== null && ($requested['ids'][$item['id']] ?? 0) > 1)
                || ($item['callId'] !== null && ($requested['callIds'][$item['callId']] ?? 0) > 1);
            $name = ToolResultRuns::storedName($result);
            if ($repeats && (($name !== '' && $name !== $item['name'])
                || ($result->args !== [] && $item['args'] !== null && CanonicalJson::digest($result->args) !== CanonicalJson::digest($item['args'])))) {
                throw self::refused($result->toolCallId, $result);
            }

            return $item;
        }

        return null;
    }

    /**
     * The n-th wire id candidate for `$id` (n from 1): `<id>_<n>` when the id
     * is all [A-Za-z0-9_-] and that is at most {@see self::CAP} characters;
     * otherwise `<p>_<h>`, h the first 16 hex characters of SHA-256 over the
     * id, a line feed and n, p the id's allowed characters, at most 47 of
     * them, or `id` when none are left.
     */
    public static function candidate(string $id, int $n): string
    {
        $plain = $id.'_'.$n;
        if (preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1 && strlen($plain) <= self::CAP) {
            return $plain;
        }
        $prefix = substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $id), 0, 47);

        return ($prefix === '' ? 'id' : $prefix).'_'.substr(hash('sha256', $id."\n".$n), 0, 16);
    }

    /**
     * `$id` when the request has not used it yet, else its first unused
     * candidate. Whichever is chosen joins `$used`.
     *
     * @param  array<string, true>  $used
     */
    private static function claim(string $id, array &$used): string
    {
        $chosen = $id;
        for ($n = 1; isset($used[$chosen]); $n++) {
            $chosen = self::candidate($id, $n);
        }
        $used[$chosen] = true;

        return $chosen;
    }

    /**
     * The step's message with each call under its wire ids, and its approval
     * requests and replayed provider content naming them.
     *
     * @param  list<ToolCall>  $calls
     * @param  list<array{0: string, 1: ?string}>  $wire
     * @param  array<int, bool>  $ran  which calls the step's results answer
     * @param  list<array{key: string, at: array-key, id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>, call: ?int, wire: array{0: ?string, 1: ?string}}>  $items  {@see self::items()}, each item holding no call with its own wire ids
     */
    private static function assistant(AssistantMessage $message, array $calls, array $wire, array $ran, array $items): AssistantMessage
    {
        $content = self::content($message->additionalContent, $calls, $wire, $items);
        $renamed = $content !== $message->additionalContent;
        foreach ($calls as $at => $call) {
            $renamed = $renamed || $wire[$at][0] !== $call->id || $wire[$at][1] !== $call->resultId;
        }
        if (! $renamed) {
            return $message;
        }

        $sent = [];
        foreach ($calls as $at => $call) {
            $sent[] = $wire[$at][0] === $call->id && $wire[$at][1] === $call->resultId ? $call
                : new ToolCall($wire[$at][0], $call->name, $call->arguments, $wire[$at][1], $call->reasoningId, $call->reasoningSummary);
        }

        $requests = array_values($message->toolApprovalRequests);
        $paired = $calls === [] ? [] : CallPairing::requests(CallPairing::ofCalls($calls), array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $requests), $ran);
        foreach ($requests as $r => $request) {
            $at = $paired[$r] ?? null;
            if ($at !== null && $wire[$at][0] !== $request->toolCallId) {
                $requests[$r] = new ToolApprovalRequest($request->approvalId, $wire[$at][0], $request->argumentsFormat);
            }
        }

        $copy = new AssistantMessage($message->content, $sent, $content, $requests);
        /** @var array<string, mixed> $options */
        $options = $message->providerOptions();
        $copy->withProviderOptions($options);
        if (($stability = $message->cacheStability()) !== null) {
            $copy->withCacheHint($stability, $message->cacheTtl());
        }

        return $copy;
    }

    /**
     * Replayed provider content under wire ids: an item held by a call
     * ({@see self::items()}) under that call's, an item holding no call under
     * its own.
     *
     * @param  array<string, mixed>  $content
     * @param  list<ToolCall>  $calls
     * @param  list<array{0: string, 1: ?string}>  $wire
     * @param  list<array{key: string, at: array-key, id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>, call: ?int, wire: array{0: ?string, 1: ?string}}>  $items
     * @return array<string, mixed>
     */
    private static function content(array $content, array $calls, array $wire, array $items): array
    {
        foreach ($items as $item) {
            $stored = $content[$item['key']][$item['at']];
            if (! is_array($stored)) {
                continue;
            }
            $at = $item['call'];
            if ($at !== null) {
                if ($item['id'] !== null) {
                    $stored['id'] = $wire[$at][0];
                }
                if ($item['callId'] !== null && $calls[$at]->resultId === null) {
                    // A call with no call id is sent under its id as both.
                    $stored['call_id'] = $wire[$at][0];
                } elseif ($item['callId'] !== null && $wire[$at][1] !== null && $item['callId'] === $calls[$at]->resultId) {
                    $stored['call_id'] = $wire[$at][1];
                }
            } else {
                if ($item['id'] !== null) {
                    $stored['id'] = $item['wire'][0];
                }
                if ($item['callId'] !== null) {
                    $stored['call_id'] = $item['wire'][1];
                }
            }
            $content[$item['key']][$item['at']] = $stored;
        }

        return $content;
    }

    /** @param  list<ToolCall>  $calls */
    private static function nthCall(array $calls, string $id, int $nth): ?int
    {
        foreach ($calls as $at => $call) {
            if ($call->id === $id && --$nth === 0) {
                return $at;
            }
        }

        return null;
    }

    /**
     * Which calls of the step at `$at` its tool-result message answers (the
     * first one after it, before the next step): an approval request names a
     * call still waiting before one that ran.
     *
     * @param  list<Message>  $messages
     * @param  list<ToolCall>  $calls
     * @return array<int, bool>
     */
    private static function ranAfter(array $messages, int $at, array $calls): array
    {
        $answered = array_fill(0, count($calls), false);
        for ($i = $at + 1, $n = count($messages); $i < $n; $i++) {
            $message = $messages[$i];
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                break;
            }
            if ($message instanceof ToolResultMessage) {
                foreach (self::inOrder($calls, self::placed($calls, array_values($message->toolResults))) as $taker) {
                    if ($taker !== null) {
                        $answered[$taker] = true;
                    }
                }

                break;
            }
        }

        return $answered;
    }

    /**
     * The results with their calls' wire ids.
     *
     * @param  array{calls: list<ToolCall>, wire: list<array{0: string, 1: ?string}>}|null  $step
     * @param  list<array{0: ToolResult, 1: int|null}>|null  $answers  this message's results as its step placed them ({@see self::step()})
     * @param  array<string, true>  $used
     * @param  list<array{key: string, at: array-key, id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>, call: ?int, wire: array{0: ?string, 1: ?string}}>  $stored  stored content holding no call, each until a result names it
     * @param  array{ids: array<string, int>, callIds: array<string, int>}  $requested  {@see self::counts()}
     *
     * @throws DuplicateToolCallId
     */
    private static function results(ToolResultMessage $message, ?array $step, ?array $answers, array &$used, array &$stored, array $requested): ToolResultMessage
    {
        $given = array_values($message->toolResults);
        $calls = $step['calls'] ?? [];
        // The step's results as placed, in the places this message held;
        // before any step, its own results, answering no call.
        $answers ??= array_map(static fn (ToolResult $result): array => [$result, null], $given);
        $results = array_column($answers, 0);
        $takers = array_column($answers, 1);

        $renamed = $results !== $given;
        foreach ($results as $r => $result) {
            $at = $takers[$r];
            if ($at === null) {
                // Names no call of its step. Where it names stored content
                // holding no call, it follows that content's wire ids, and
                // where their id repeats in the request it is compared with
                // that content's name and arguments.
                $item = self::checkStored($result, $stored, $requested);
                if ($item !== null) {
                    $id = $item['id'] !== null && $result->toolCallId === $item['id'] ? (string) $item['wire'][0] : $result->toolCallId;
                    $resultId = $item['callId'] !== null && $result->toolCallResultId === $item['callId'] ? $item['wire'][1] : $result->toolCallResultId;
                    if ($id !== $result->toolCallId || $resultId !== $result->toolCallResultId) {
                        $results[$r] = new ToolResult($id, $result->toolName, $result->args, $result->result, $resultId, $result->artifacts);
                        $renamed = true;
                    }

                    continue;
                }
                // Sent under its own ids, unless the request already sent them.
                $own = array_unique(array_filter([$result->toolCallId, $result->toolCallResultId], static fn (?string $id): bool => $id !== null));
                foreach ($own as $id) {
                    if (isset($used[$id])) {
                        throw self::refused($id, $result);
                    }
                }
                foreach ($own as $id) {
                    $used[$id] = true;
                }

                continue;
            }
            [$id, $resultId] = $step['wire'][$at] ?? [$result->toolCallId, $result->toolCallResultId];
            $resultId = $calls[$at]->resultId === null ? $result->toolCallResultId : $resultId;
            if ($id !== $result->toolCallId || $resultId !== $result->toolCallResultId) {
                $results[$r] = new ToolResult($id, $result->toolName, $result->args, $result->result, $resultId, $result->artifacts);
                $renamed = true;
            }
        }
        if (! $renamed) {
            return $message;
        }

        $copy = new ToolResultMessage($results, $message->toolApprovalResponses);
        /** @var array<string, mixed> $options */
        $options = $message->providerOptions();
        $copy->withProviderOptions($options);
        if (($stability = $message->cacheStability()) !== null) {
            $copy->withCacheHint($stability, $message->cacheTtl());
        }

        return $copy;
    }
}
