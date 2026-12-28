<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Providers\Anthropic\Maps\MessageMap as AnthropicMessageMap;
use Prism\Prism\Providers\OpenAI\Maps\ChatCompletionsMessageMap;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap as OpenAIMessageMap;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ProviderToolCall;
use Prism\Prism\ValueObjects\ToolCall;
use Throwable;

/**
 * Whether core refuses to send a stored step back as it is stored: its
 * stored provider content does not match its calls. Asked of core's own
 * request maps for the providers that keep such content (Anthropic's content
 * blocks, OpenAI's output items), so the answer is core's, never a copy of
 * its rule. A core that refuses nothing answers false.
 *
 * One clause is the harness's own, as core does not ask all of it: a stored
 * output item carrying a call id must pair with a call by the key core pairs
 * results by, and name that call's item id where it carries one.
 *
 * @internal
 */
final class StoredStepCheck
{
    /**
     * With `$provider`, only that provider's map is asked (a provider without
     * one refuses nothing); without, both are.
     */
    public static function refused(AssistantMessage $step, ?string $provider = null): bool
    {
        if (self::itemIdsDiffer($step)) {
            return true;
        }
        foreach (['anthropic' => 'anthropic', 'openai' => 'openai_responses'] as $name => $list) {
            $owns = static fn (array $entry): bool => self::ownsCall($step, $entry);
            if (($provider === null || $provider === $name)
                && (self::droppedBlocksRefuse($step, $list, self::entries($step, $list))
                    || StoredItemKinds::refuses($list, self::servedEntries($list, self::entries($step, $list), $owns), $owns))) {
                return true;
            }
        }

        // Mapped as core sends the step once its calls are answered: a call
        // whose arguments are unusable goes with none.
        $sent = $step->withToolCalls(array_map(static fn (ToolCall $call): ToolCall => $call->withoutMalformedArguments(), $step->toolCalls));
        $maps = array_filter([
            'anthropic' => static fn (): array => AnthropicMessageMap::map([$sent]),
            // The map of the format the step is sent in: Chat Completions
            // pairs a result by the call's id and sends no output items.
            'openai' => (config('prism.providers.openai.api_format') ?? 'responses') === 'chat_completions'
                ? static fn (): array => (new ChatCompletionsMessageMap([$sent], []))()
                : static fn (): array => (new OpenAIMessageMap([$sent], []))(),
        ], static fn (string $name): bool => $provider === null || $provider === $name, ARRAY_FILTER_USE_KEY);
        foreach ($maps as $map) {
            try {
                $map();
            } catch (Throwable) {
                // Core refused the content, or could not map it at all:
                // either way it cannot be sent, so it is refused with a code.
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a tool_use block before the last Anthropic fallback block
     * refuses its step: core never sends such a block, but it must be
     * well-formed (a non-empty id and name, an object input) and may not
     * reuse the id of one of the step's calls.
     */
    private static function droppedBlocksRefuse(AssistantMessage $step, string $list, mixed $entries): bool
    {
        if ($list !== 'anthropic' || ! is_array($entries) || ! array_is_list($entries)) {
            return false;
        }
        $last = null;
        foreach ($entries as $index => $entry) {
            if (is_array($entry) && ($entry['type'] ?? null) === 'fallback') {
                $last = $index;
            }
        }
        $ids = array_map(static fn (ToolCall $call): string => $call->id, $step->toolCalls);
        foreach ($entries as $index => $entry) {
            if ($last === null || $index >= $last || ! is_array($entry) || ($entry['type'] ?? null) !== 'tool_use') {
                continue;
            }
            $input = $entry['input'] ?? null;
            if (! is_string($entry['id'] ?? null) || $entry['id'] === '' || ! is_string($entry['name'] ?? null) || $entry['name'] === ''
                || ! is_array($input) || ($input !== [] && array_is_list($input)) || in_array($entry['id'], $ids, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The entries the list classifies by kind: on Anthropic, a tool_use
     * block before the last fallback block is left out, as core leaves it
     * out of what it sends (that model's calls are not the step's). Such a
     * block that is malformed still refuses the step: the malformed rule
     * applies to every entry. Anything else is returned as is.
     *
     * @param  callable(array<array-key, mixed>): bool  $owns
     */
    private static function servedEntries(string $list, mixed $entries, callable $owns): mixed
    {
        if ($list !== 'anthropic' || ! is_array($entries) || ! array_is_list($entries)) {
            return $entries;
        }
        $last = null;
        foreach ($entries as $index => $entry) {
            if (is_array($entry) && ($entry['type'] ?? null) === 'fallback') {
                $last = $index;
            }
        }
        if ($last === null) {
            return $entries;
        }
        $served = [];
        foreach ($entries as $index => $entry) {
            if ($index < $last && is_array($entry) && ($entry['type'] ?? null) === 'tool_use'
                && StoredItemKinds::classify($list, $entry, $entries, $owns) !== 'malformed_refused') {
                continue;
            }
            $served[] = $entry;
        }

        return $served;
    }

    /**
     * The step's stored provider content as the shared list classifies it:
     * its content blocks or output items, and the provider tool calls and
     * results core keeps beside them (each as the provider gave it). Null
     * when it holds none; a field that is not a list is returned as is.
     */
    private static function entries(AssistantMessage $step, string $list): mixed
    {
        $content = $step->additionalContent;
        $field = $content[StoredItemKinds::FIELDS[$list]] ?? null;
        $kept = [];
        foreach ($list === 'anthropic' ? ['provider_tool_calls', 'provider_tool_results'] : ['provider_tool_calls'] as $key) {
            $value = $content[$key] ?? null;
            if ($value === null) {
                continue;
            }
            if (! is_array($value)) {
                return $value;
            }
            foreach ($value as $entry) {
                if ($entry instanceof ProviderToolCall) {
                    $entry = $list === 'anthropic' ? $entry->toArray() : $entry->data;
                }
                // OpenAI is never sent this field, so what Anthropic itself
                // ran in an earlier turn does not refuse the step there.
                if ($list === 'openai_responses' && in_array(StoredItemKinds::classify('anthropic', $entry, [$entry], static fn (): bool => false),
                    ['provider_run_replayed', 'provider_run_not_sent'], true)) {
                    continue;
                }
                // An Anthropic entry with no type is server tool use, as core reads it.
                $kept[] = $list === 'anthropic' && $key === 'provider_tool_calls' && is_array($entry) && ! array_key_exists('type', $entry)
                    ? [...$entry, 'type' => 'server_tool_use'] : $entry;
            }
        }
        if ($kept === []) {
            return $field;
        }
        if ($field !== null && (! is_array($field) || ! array_is_list($field))) {
            return $field;
        }

        return [...($field ?? []), ...$kept];
    }

    /**
     * Whether a stored entry is one of the step's tool calls: an Anthropic
     * tool_use with a call's id, name and input, or an OpenAI function_call
     * with the call id a call's result is paired by, its name and arguments.
     * An OpenAI item without a call id (none, or null) goes by its own id, as
     * core reads it, and is then the call that goes by that id alone.
     *
     * @param  array<array-key, mixed>  $entry
     */
    private static function ownsCall(AssistantMessage $step, array $entry): bool
    {
        $anthropic = ($entry['type'] ?? null) === 'tool_use';
        $byItemId = ! $anthropic && ! isset($entry['call_id']);
        $key = $entry[$anthropic || $byItemId ? 'id' : 'call_id'] ?? null;
        $arguments = self::argumentsKey(new ToolCall('', '', $anthropic ? ($entry['input'] ?? null) : ($entry['arguments'] ?? null)));
        foreach ($step->toolCalls as $call) {
            $id = $anthropic ? $call->id : ($call->resultId ?? $call->id);
            if ($key === $id && (! $byItemId || $call->id === $id) && ($entry['name'] ?? null) === $call->name
                && $arguments === self::argumentsKey($call)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A call's arguments as core sends them back: decoded and in key order,
     * and none at all when they are unusable, so that a stored entry and the
     * call it records compare as the provider would receive them.
     */
    private static function argumentsKey(ToolCall $call): string
    {
        return self::canonical($call->argumentsForResult());
    }

    /** `$value` as one string, its object keys in order; an empty list reads as an empty object. */
    public static function canonical(mixed $value): string
    {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if ($value === []) {
                return new \stdClass;
            }
            $value = array_map($sort, $value);
            if (! array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            return $value;
        };

        return (string) json_encode($sort($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Whether a stored output item does not pair with a call as core pairs
     * them, by the key a call's result is paired by (its result id, else its
     * id): an item carrying a call id that is no call's key, or naming an
     * item id that no call with that key carries.
     */
    private static function itemIdsDiffer(AssistantMessage $step): bool
    {
        $items = $step->additionalContent['output_items'] ?? null;
        if (! is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'function_call' || ! is_string($item['call_id'] ?? null)) {
                continue;
            }
            $ids = [];
            foreach ($step->toolCalls as $call) {
                if (($call->resultId ?? $call->id) === $item['call_id']) {
                    $ids[] = $call->id;
                }
            }
            if ($ids === [] || (is_string($item['id'] ?? null) && ! in_array($item['id'], $ids, true))) {
                return true;
            }
        }

        return false;
    }
}
