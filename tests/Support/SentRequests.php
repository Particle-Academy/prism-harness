<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\Tools\CanonicalJson;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap as AnthropicMap;
use Prism\Prism\Providers\OpenAI\Maps\ChatCompletionsMessageMap;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap as ResponsesMap;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;

/**
 * What is wrong with the provider requests a test actually SENT (G-387
 * round 17): read from the faked HTTP, never from the stored rows, because a
 * replay that answers every call somewhere in a segment can still send a
 * request no provider accepts.
 *
 * The rule every provider shares: a run of tool calls is followed AT ONCE by
 * exactly one output per call (a multiset), before any other item, and
 * every call and output carries a provider-valid id. Shapes read: OpenAI
 * Responses (`input` items), OpenAI Chat Completions (`messages`, `role:
 * tool`) and Anthropic Messages (`tool_use` / `tool_result` blocks).
 *
 * An OpenAI Responses call item goes without its `id` only when the call has
 * none of the provider's own (core leaves it out then). Which calls those are
 * is read from the stored calls and from what the faked provider answered,
 * never from the request itself.
 */
final class SentRequests
{
    /**
     * @param  array<array-key, mixed>  $request  a decoded request body
     * @param  bool  $ids  whether ids are checked too (false: only the pairing, for ids a test generates empty)
     * @param  array<string, true>  $withoutOwnId  the call ids of the calls with no item id of the provider's own
     * @return list<string> empty when the request is valid
     */
    public static function problems(array $request, bool $ids = true, array $withoutOwnId = []): array
    {
        $problems = self::shapes($request, $withoutOwnId);

        return $ids ? $problems : array_values(array_filter($problems, fn (string $problem): bool => ! str_contains($problem, ' id')));
    }

    /**
     * @param  array<array-key, mixed>  $request
     * @param  array<string, true>  $withoutOwnId
     * @return list<string>
     */
    private static function shapes(array $request, array $withoutOwnId): array
    {
        if (is_array($request['input'] ?? null)) {
            return self::responses(array_values($request['input']), $withoutOwnId);
        }
        if (is_array($request['messages'] ?? null)) {
            $messages = array_values($request['messages']);
            foreach ($messages as $message) {
                foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                    if (in_array($block['type'] ?? null, ['tool_use', 'tool_result'], true)) {
                        return self::anthropic($messages);
                    }
                }
            }

            return self::chat($messages);
        }

        return [];
    }

    /**
     * The provider item ids a request carries more than once (G-418): OpenAI
     * Responses input item ids and function_call call_ids, Chat Completions
     * tool call ids, Anthropic tool_use ids. Empty and missing ids are not
     * ids. Each value with how many times it was carried.
     *
     * @param  array<array-key, mixed>  $request  a decoded request body
     * @return array<string, int>
     */
    public static function duplicateIds(array $request): array
    {
        $ids = [];
        // Each kind of id is its own namespace: an item id may equal a
        // call_id (a provider may use one value for both).
        $add = function (mixed $id, string $kind = '') use (&$ids): void {
            if (is_string($id) && $id !== '') {
                $ids[$kind.$id] = ($ids[$kind.$id] ?? 0) + 1;
            }
        };
        if (is_array($request['input'] ?? null)) {
            foreach ($request['input'] as $item) {
                $add($item['id'] ?? null);
                if (($item['type'] ?? null) === 'function_call') {
                    $add($item['call_id'] ?? null, 'call_id:');
                }
            }
        }
        foreach (is_array($request['messages'] ?? null) ? $request['messages'] : [] as $message) {
            foreach (is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [] as $call) {
                $add($call['id'] ?? null);
            }
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_use') {
                    $add($block['id'] ?? null);
                }
            }
        }

        return array_filter($ids, fn (int $count): bool => $count > 1);
    }

    /** A call's key: id, tool name and canonical arguments (a JSON string decoded). */
    public static function callKey(mixed $id, mixed $name, mixed $arguments): string
    {
        $arguments = is_string($arguments) ? json_decode($arguments, true) : $arguments;
        $arguments = is_array($arguments) ? CanonicalJson::digest($arguments) : 'x';

        return json_encode([is_scalar($id) ? (string) $id : '', is_string($name) ? $name : '', $arguments]);
    }

    /**
     * The calls of one request sent again while an earlier occurrence of
     * the same call (non-empty id, tool, canonical arguments) is still in
     * flight: no answer to it was sent before the repeat (G-418's property
     * form, round 18). A call may appear again only after an answer to its
     * earlier occurrence; identical calls of ONE step (one run of calls)
     * are calls. Read from the output only. OpenAI Responses `input`.
     *
     * @param  array<array-key, mixed>  $request  a decoded request body
     * @return list<string>
     */
    public static function inFlightRepeats(array $request): array
    {
        $out = [];
        // By call id: the keys of earlier steps' occurrences with no answer yet.
        $open = [];
        $run = [];
        $close = function () use (&$open, &$run): void {
            foreach ($run as [$id, $key]) {
                $open[$id][] = $key;
            }
            $run = [];
        };
        foreach (is_array($request['input'] ?? null) ? array_values($request['input']) : [] as $item) {
            $type = $item['type'] ?? null;
            if ($type === 'function_call') {
                $id = is_scalar($item['call_id'] ?? null) ? (string) $item['call_id'] : '';
                $key = self::callKey($id, $item['name'] ?? null, $item['arguments'] ?? null);
                if ($id !== '' && in_array($key, $open[$id] ?? [], true)) {
                    $out[] = $key;
                }
                $run[] = [$id, $key];

                continue;
            }
            $close();
            if ($type === 'function_call_output') {
                $id = is_scalar($item['call_id'] ?? null) ? (string) $item['call_id'] : '';
                array_shift($open[$id]);
            }
        }

        return $out;
    }

    /** @return list<string> every in-flight repeat ({@see self::inFlightRepeats()}) of every request recorded from the `$from`-th on */
    public static function inFlightRepeatsSince(int $from = 0): array
    {
        $out = [];
        foreach (Http::recorded() as $k => [$request]) {
            if ($k >= $from) {
                foreach (self::inFlightRepeats((array) json_decode((string) $request->body(), true)) as $key) {
                    $out[] = "request {$k}: {$key}";
                }
            }
        }

        return $out;
    }

    /** @return list<string> every duplicate provider item id of every request recorded from the `$from`-th on, each with its number */
    public static function duplicatesSince(int $from = 0): array
    {
        $out = [];
        foreach (Http::recorded() as $k => [$request]) {
            if ($k >= $from) {
                foreach (self::duplicateIds((array) json_decode((string) $request->body(), true)) as $id => $count) {
                    $out[] = "request {$k}: {$id} x{$count}";
                }
            }
        }

        return $out;
    }

    /**
     * The duplicate provider item ids of a replay under every provider map.
     *
     * @param  iterable<Message>  $messages
     * @return list<string>
     */
    public static function duplicatesOfReplay(iterable $messages): array
    {
        $out = [];
        foreach (self::mapped($messages) as $map => $request) {
            foreach (self::duplicateIds($request) as $id => $count) {
                $out[] = "{$map}: {$id} x{$count}";
            }
        }

        return $out;
    }

    /** @return list<string> the problems of every request recorded from the `$from`-th (0-based) on, each with its number */
    public static function since(int $from = 0, bool $ids = true): array
    {
        $problems = [];
        $withoutOwnId = self::withoutOwnId();
        foreach (Http::recorded() as $k => [$request]) {
            if ($k >= $from) {
                foreach (self::problems((array) json_decode((string) $request->body(), true), $ids, $withoutOwnId) as $problem) {
                    $problems[] = "request {$k}: {$problem}";
                }
            }
        }

        return $problems;
    }

    /**
     * A replay as each provider map would send it: OpenAI Responses, OpenAI
     * Chat Completions and Anthropic Messages (which takes system messages
     * only as its system prompt, so they are left out of its array).
     *
     * @param  iterable<Message>  $messages
     * @return array<string, array<string, mixed>>
     */
    public static function mapped(iterable $messages): array
    {
        $messages = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        $anthropic = array_values(array_filter($messages, fn (Message $message): bool => ! $message instanceof SystemMessage));

        return [
            'openai responses' => ['input' => (new ResponsesMap($messages, []))()],
            'openai chat' => ['messages' => (new ChatCompletionsMessageMap($messages, []))()],
            'anthropic' => ['messages' => AnthropicMap::map($anthropic)],
        ];
    }

    /**
     * @param  iterable<Message>  $messages
     * @return list<string> the problems of a replay under every provider map, each with the map's name
     */
    public static function ofReplay(iterable $messages): array
    {
        $messages = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        $problems = [];
        $calls = [];
        foreach ($messages as $message) {
            foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $call) {
                $calls[] = [$call->id, $call->resultId];
            }
        }
        $withoutOwnId = array_filter(self::callsWithoutOwnId($calls));
        foreach (self::mapped($messages) as $map => $request) {
            foreach (self::problems($request, withoutOwnId: $withoutOwnId) as $problem) {
                $problems[] = "{$map}: {$problem}";
            }
        }

        return $problems;
    }

    /** @return list<int> the numbers of the requests recorded from the `$from`-th on that have a problem */
    public static function invalid(int $from = 0, bool $ids = true): array
    {
        $out = [];
        $withoutOwnId = self::withoutOwnId();
        foreach (Http::recorded() as $k => [$request]) {
            if ($k >= $from && self::problems((array) json_decode((string) $request->body(), true), $ids, $withoutOwnId) !== []) {
                $out[] = $k;
            }
        }

        return $out;
    }

    /** A one-line outline of the n-th request sent (0-based): each item's kind and id, for a failure report. */
    public static function outline(int $index): string
    {
        $recorded = Http::recorded();
        if (! isset($recorded[$index])) {
            return '';
        }
        $request = (array) json_decode((string) $recorded[$index][0]->body(), true);
        $out = [];
        foreach ($request['input'] ?? $request['messages'] ?? [] as $item) {
            $out[] = ($item['type'] ?? $item['role'] ?? '?').(isset($item['call_id']) ? ':'.$item['call_id'] : '')
                .(($item['type'] ?? null) === 'message' ? ':'.($item['role'] ?? '') : '');
        }

        return implode(' ', $out);
    }

    public static function count(): int
    {
        return count(Http::recorded());
    }

    /**
     * @param  list<array<array-key, mixed>>  $items
     * @param  array<string, true>  $withoutOwnId
     * @return list<string>
     */
    private static function responses(array $items, array $withoutOwnId): array
    {
        $problems = [];
        $n = count($items);
        $i = 0;
        while ($i < $n) {
            $type = $items[$i]['type'] ?? 'message';
            if ($type === 'function_call_output') {
                $problems[] = 'an output with no call run before it at '.$i.' ('.json_encode($items[$i]['call_id'] ?? null).')';
                $i++;

                continue;
            }
            if ($type !== 'function_call') {
                $i++;

                continue;
            }
            $calls = [];
            while ($i < $n && ($items[$i]['type'] ?? null) === 'function_call') {
                if (! self::id($items[$i]['call_id'] ?? null)) {
                    $problems[] = 'a call with no provider call id at '.$i;
                }
                $callId = $items[$i]['call_id'] ?? null;
                $leftOut = ! array_key_exists('id', $items[$i]) && is_string($callId) && isset($withoutOwnId[$callId]);
                if (! $leftOut && ! self::id($items[$i]['id'] ?? null)) {
                    $problems[] = 'a call item with no id at '.$i;
                }
                $calls[] = self::key($items[$i]['call_id'] ?? null);
                $i++;
            }
            $outputs = [];
            while ($i < $n && ($items[$i]['type'] ?? null) === 'function_call_output') {
                $outputs[] = self::key($items[$i]['call_id'] ?? null);
                $i++;
            }
            $problems = [...$problems, ...self::compare($calls, $outputs, $i)];
        }

        return $problems;
    }

    /**
     * @param  list<array<array-key, mixed>>  $messages
     * @return list<string>
     */
    private static function chat(array $messages): array
    {
        $problems = [];
        $n = count($messages);
        $i = 0;
        while ($i < $n) {
            $message = $messages[$i];
            $i++;
            if (($message['role'] ?? null) === 'tool') {
                $problems[] = 'a tool message with no call before it at '.($i - 1);

                continue;
            }
            if (($message['role'] ?? null) !== 'assistant' || ! is_array($message['tool_calls'] ?? null) || $message['tool_calls'] === []) {
                continue;
            }
            $calls = [];
            foreach ($message['tool_calls'] as $call) {
                if (! self::id($call['id'] ?? null)) {
                    $problems[] = 'a call with no id at '.($i - 1);
                }
                $calls[] = self::key($call['id'] ?? null);
            }
            $outputs = [];
            while ($i < $n && ($messages[$i]['role'] ?? null) === 'tool') {
                $outputs[] = self::key($messages[$i]['tool_call_id'] ?? null);
                $i++;
            }
            $problems = [...$problems, ...self::compare($calls, $outputs, $i)];
        }

        return $problems;
    }

    /**
     * @param  list<array<array-key, mixed>>  $messages
     * @return list<string>
     */
    private static function anthropic(array $messages): array
    {
        $problems = [];
        foreach ($messages as $i => $message) {
            $blocks = is_array($message['content'] ?? null) ? $message['content'] : [];
            $uses = [];
            foreach ($blocks as $block) {
                if (($block['type'] ?? null) === 'tool_use') {
                    if (! is_string($block['id'] ?? null) || preg_match('/^[a-zA-Z0-9_-]+$/', $block['id']) !== 1) {
                        $problems[] = 'a tool_use with an id no provider accepts at '.$i.' ('.json_encode($block['id'] ?? null).')';
                    }
                    $uses[] = self::key($block['id'] ?? null);
                }
            }
            if ($uses !== []) {
                $results = [];
                foreach (is_array($messages[$i + 1]['content'] ?? null) ? $messages[$i + 1]['content'] : [] as $block) {
                    if (($block['type'] ?? null) === 'tool_result') {
                        $results[] = self::key($block['tool_use_id'] ?? null);
                    }
                }
                $problems = [...$problems, ...self::compare($uses, $results, $i + 1)];
            }
            $previous = [];
            foreach ($i > 0 && is_array($messages[$i - 1]['content'] ?? null) ? $messages[$i - 1]['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_use') {
                    $previous[] = $block['id'] ?? null;
                }
            }
            foreach ($blocks as $block) {
                if (($block['type'] ?? null) === 'tool_result' && ! in_array($block['tool_use_id'] ?? null, $previous, true)) {
                    $problems[] = 'a tool_result not answering the message before it at '.$i;
                }
            }
        }

        return $problems;
    }

    /**
     * The call ids of the calls, stored or answered by the faked provider, with
     * no item id of the provider's own.
     * One the provider answered with an item id of its own is not among
     * them, also when no stored call has that id any more.
     *
     * @return array<string, true>
     */
    private static function withoutOwnId(): array
    {
        $calls = [];
        if (Schema::hasTable('harness_thread_messages')) {
            foreach (DB::table('harness_thread_messages')->where('type', 'assistant')->pluck('payload') as $payload) {
                $stored = is_string($payload) ? (json_decode($payload, true)['tool_calls'] ?? null) : null;
                foreach (is_array($stored) ? $stored : [] as $call) {
                    if (is_array($call)) {
                        $calls[] = [$call['id'] ?? null, $call['result_id'] ?? null];
                    }
                }
            }
        }
        foreach (Http::recorded() as [, $response]) {
            foreach (self::answeredCalls((string) $response?->body()) as $call) {
                $calls[] = [$call['id'] ?? null, $call['call_id'] ?? null];
            }
        }

        return array_filter(self::callsWithoutOwnId($calls));
    }

    /**
     * By call id: whether no call with it has an item id of the provider's
     * own. An id equal to the call id is none, nor is one core made up.
     *
     * @param  list<array{0: mixed, 1: mixed}>  $calls  each call's id and call id
     * @return array<string, bool>
     */
    private static function callsWithoutOwnId(array $calls): array
    {
        $without = [];
        foreach ($calls as [$id, $callId]) {
            $callId ??= $id;
            if (is_string($callId) && $callId !== '') {
                $own = is_string($id) && $id !== '' && $id !== $callId && ! str_starts_with($id, 'openai_');
                $without[$callId] = ! $own && ($without[$callId] ?? true);
            }
        }

        return $without;
    }

    /**
     * The call items of a faked OpenAI Responses answer, plain or streamed.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function answeredCalls(string $body): array
    {
        $decoded = [json_decode($body, true)];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (str_starts_with($line, 'data:')) {
                $decoded[] = json_decode(trim(substr($line, 5)), true);
            }
        }
        $calls = [];
        foreach ($decoded as $part) {
            $items = is_array($part) ? [$part['item'] ?? null, ...array_values((array) ($part['output'] ?? [])), ...array_values((array) ($part['response']['output'] ?? []))] : [];
            foreach ($items as $item) {
                if (is_array($item) && ($item['type'] ?? null) === 'function_call') {
                    $calls[] = $item;
                }
            }
        }

        return $calls;
    }

    /** An id as compared: a missing and an empty id are the same (no id; the id check reports it). */
    private static function key(mixed $id): string
    {
        return $id === null || $id === '' ? '-' : (string) json_encode($id);
    }

    private static function id(mixed $id): bool
    {
        return is_string($id) && $id !== '';
    }

    /**
     * @param  list<string>  $calls
     * @param  list<string>  $outputs
     * @return list<string>
     */
    private static function compare(array $calls, array $outputs, int $at): array
    {
        sort($calls);
        sort($outputs);

        return $calls === $outputs ? [] : ['calls ['.implode(',', $calls).'] answered by ['.implode(',', $outputs).'] before item '.$at];
    }
}
