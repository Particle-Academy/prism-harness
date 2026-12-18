<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\DuplicateToolCallId;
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
     */
    public static function messages(array $messages): array
    {
        $messages = array_values($messages);
        $requested = self::counts($messages);
        $used = [];
        /** @var list<array{id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>}> $stored the latest step's stored content holding no call, each until a result names it */
        $stored = [];
        /** @var array{calls: list<ToolCall>, wire: list<array{0: string, 1: ?string}>}|null $step */
        $step = null;
        /** @var array<int, list<array{0: ToolResult, 1: int|null}>> $answers by message index, each result of the step as placed, with the call it answers */
        $answers = [];
        $out = [];
        foreach ($messages as $at => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $calls = array_values($message->toolCalls);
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
                $step = ['calls' => $calls, 'wire' => $wire];
                $answers = self::step($messages, $at, $calls, $requested);
                $stored = self::withoutCall($message, $calls);
                $out[] = self::assistant($message, $calls, $wire, self::ranAfter($messages, $at, $calls));

                continue;
            }
            if ($message instanceof AssistantMessage && ($items = self::withoutCall($message, [])) !== []) {
                $stored = $items;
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
                throw DuplicateToolCallId::ambiguous();
            }
        }
        foreach ($naming as $id => $count) {
            if ($count !== $called[$id]) {
                throw DuplicateToolCallId::ambiguous();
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
     * id, and by their call id where they carry one; and every replayed
     * stored tool_use block or function_call item no call of its message
     * holds ({@see self::withoutCall()}), by its id, and an item by its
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
                $keys[] = [$call->id, $call->resultId];
            }
            foreach (self::withoutCall($message, array_values($message->toolCalls)) as $item) {
                $keys[] = [$item['id'], $item['callId']];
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
            || ($call->resultId !== null && ($counts['callIds'][$call->resultId] ?? 0) > 1);
    }

    /**
     * The message's replayed stored tool_use blocks and function_call items
     * that none of `$calls` holds. A call holds the first item not yet held
     * with its id (an item: or its call id) and its arguments (any, where the
     * call's or the item's are not usable).
     *
     * @param  list<ToolCall>  $calls
     * @return list<array{id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>}>
     */
    private static function withoutCall(AssistantMessage $message, array $calls): array
    {
        $items = [];
        foreach (['content_blocks' => 'tool_use', 'output_items' => 'function_call'] as $key => $type) {
            $list = $message->additionalContent[$key] ?? null;
            foreach (is_array($list) ? $list : [] as $item) {
                if (! is_array($item) || ($item['type'] ?? null) !== $type) {
                    continue;
                }
                $args = $type === 'tool_use' ? ($item['input'] ?? null) : ($item['arguments'] ?? null);
                if (is_string($args)) {
                    $args = json_decode($args, true);
                }
                $items[] = [
                    'id' => is_string($item['id'] ?? null) ? $item['id'] : null,
                    'callId' => $type === 'function_call' && is_string($item['call_id'] ?? null) ? $item['call_id'] : null,
                    'name' => is_string($item['name'] ?? null) ? $item['name'] : '',
                    'args' => is_array($args) ? $args : null,
                ];
            }
        }
        foreach ($calls as $call) {
            foreach ($items as $k => $item) {
                $named = ($item['id'] !== null && $item['id'] === $call->id)
                    || ($item['callId'] !== null && $item['callId'] === $call->resultId);
                if ($named && ($item['args'] === null || $call->hasMalformedArguments()
                    || CanonicalJson::digest($item['args']) === CanonicalJson::digest($call->arguments()))) {
                    unset($items[$k]);

                    break;
                }
            }
        }

        return array_values($items);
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
     * call id, is taken by it; where that item's id or call id repeats in the
     * request, a result naming another tool or stating other arguments is
     * refused. Absent or empty arguments make no claim.
     *
     * @param  list<array{id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>}>  $stored
     * @param  array{ids: array<string, int>, callIds: array<string, int>}  $requested
     *
     * @throws DuplicateToolCallId
     */
    private static function checkStored(ToolResult $result, array &$stored, array $requested): void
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
                throw DuplicateToolCallId::ambiguous();
            }

            return;
        }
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
     */
    private static function assistant(AssistantMessage $message, array $calls, array $wire, array $ran): AssistantMessage
    {
        $renamed = false;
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
        $paired = CallPairing::requests(CallPairing::ofCalls($calls), array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $requests), $ran);
        foreach ($requests as $r => $request) {
            $at = $paired[$r];
            if ($at !== null && $wire[$at][0] !== $request->toolCallId) {
                $requests[$r] = new ToolApprovalRequest($request->approvalId, $wire[$at][0], $request->argumentsFormat);
            }
        }

        $copy = new AssistantMessage($message->content, $sent, self::content($message->additionalContent, $calls, $wire), $requests);
        /** @var array<string, mixed> $options */
        $options = $message->providerOptions();
        $copy->withProviderOptions($options);
        if (($stability = $message->cacheStability()) !== null) {
            $copy->withCacheHint($stability, $message->cacheTtl());
        }

        return $copy;
    }

    /**
     * Replayed provider content naming each call by its wire ids: the n-th
     * tool item carrying an id is the n-th call with that id.
     *
     * @param  array<string, mixed>  $content
     * @param  list<ToolCall>  $calls
     * @param  list<array{0: string, 1: ?string}>  $wire
     * @return array<string, mixed>
     */
    private static function content(array $content, array $calls, array $wire): array
    {
        foreach (['content_blocks' => 'tool_use', 'output_items' => 'function_call'] as $key => $type) {
            if (! is_array($content[$key] ?? null)) {
                continue;
            }
            $seen = [];
            $items = $content[$key];
            foreach ($items as $k => $item) {
                if (! is_array($item) || ($item['type'] ?? null) !== $type || ! is_string($item['id'] ?? null)) {
                    continue;
                }
                $id = $item['id'];
                $nth = $seen[$id] = ($seen[$id] ?? 0) + 1;
                $at = self::nthCall($calls, $id, $nth);
                if ($at === null) {
                    continue;
                }
                $item['id'] = $wire[$at][0];
                if ($type === 'function_call' && $wire[$at][1] !== null && ($item['call_id'] ?? null) === $calls[$at]->resultId) {
                    $item['call_id'] = $wire[$at][1];
                }
                $items[$k] = $item;
            }
            $content[$key] = $items;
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
     * @param  list<array{id: ?string, callId: ?string, name: string, args: ?array<array-key, mixed>}>  $stored  stored content holding no call, each until a result names it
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
                // holding no call whose id repeats in the request, it is
                // compared with that content's name and arguments.
                self::checkStored($result, $stored, $requested);
                // Sent under its own ids, unless the request already sent them.
                $own = array_unique(array_filter([$result->toolCallId, $result->toolCallResultId], static fn (?string $id): bool => $id !== null));
                foreach ($own as $id) {
                    if (isset($used[$id])) {
                        throw DuplicateToolCallId::ambiguous();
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
