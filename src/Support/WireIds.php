<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\DuplicateToolCallId;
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
 * not change which), the way the readers pair a row ({@see CallPairing}):
 * same-id results answer that id's calls in order. A tool-result message
 * that answers some but not all of the calls sharing an id, or more of them
 * than there are, or that names no call of its step under an id the request
 * already used, is refused before anything is sent
 * ({@see DuplicateToolCallId}). A result naming no call of its step under an
 * unused id is sent under its own id, which joins USED.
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
        $used = [];
        /** @var array{calls: list<ToolCall>, wire: list<array{0: string, 1: ?string}>}|null $step */
        $step = null;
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
                $out[] = self::assistant($message, $calls, $wire, self::ranAfter($messages, $at, $calls));

                continue;
            }
            if ($message instanceof ToolResultMessage) {
                $out[] = self::results($message, $step, $used);

                continue;
            }
            $out[] = $message;
        }

        return $out;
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
                CallPairing::assignRow(CallPairing::ofCalls($calls), CallPairing::ofResults(array_values($message->toolResults)), $answered);

                break;
            }
        }

        return $answered;
    }

    /**
     * The results with their calls' wire ids.
     *
     * @param  array{calls: list<ToolCall>, wire: list<array{0: string, 1: ?string}>}|null  $step
     * @param  array<string, true>  $used
     *
     * @throws DuplicateToolCallId
     */
    private static function results(ToolResultMessage $message, ?array $step, array &$used): ToolResultMessage
    {
        $results = array_values($message->toolResults);
        $calls = $step['calls'] ?? [];
        $answered = array_fill(0, count($calls), false);
        $takers = CallPairing::assignRow(CallPairing::ofCalls($calls), CallPairing::ofResults($results), $answered);

        $called = [];
        foreach ($calls as $call) {
            $called[$call->id] = ($called[$call->id] ?? 0) + 1;
        }
        $naming = [];
        foreach ($results as $result) {
            if (isset($called[$result->toolCallId])) {
                $naming[$result->toolCallId] = ($naming[$result->toolCallId] ?? 0) + 1;
            }
        }
        foreach ($naming as $id => $count) {
            if ($count !== $called[$id]) {
                throw DuplicateToolCallId::ambiguous();
            }
        }

        $renamed = false;
        foreach ($results as $r => $result) {
            $at = $takers[$r];
            if ($at === null) {
                // Names no call of its step: sent under its own ids, unless
                // the request already sent them.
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
