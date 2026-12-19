<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap as AnthropicMessageMap;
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
            if (($provider === null || $provider === $name)
                && StoredItemKinds::refuses($list, self::entries($step, $list), static fn (array $entry): bool => self::ownsCall($step, $entry))) {
                return true;
            }
        }

        $maps = array_filter([
            'anthropic' => static fn (): array => AnthropicMessageMap::map([$step]),
            'openai' => static fn (): array => (new OpenAIMessageMap([$step], []))(),
        ], static fn (string $name): bool => $provider === null || $provider === $name, ARRAY_FILTER_USE_KEY);
        foreach ($maps as $map) {
            try {
                $map();
            } catch (Throwable $failure) {
                if ($failure instanceof PrismStoredContentRefused) {
                    return true;
                }
            }
        }

        return false;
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
     *
     * @param  array<array-key, mixed>  $entry
     */
    private static function ownsCall(AssistantMessage $step, array $entry): bool
    {
        $anthropic = ($entry['type'] ?? null) === 'tool_use';
        $arguments = self::argumentsKey(new ToolCall('', '', $anthropic ? ($entry['input'] ?? null) : ($entry['arguments'] ?? null)));
        foreach ($step->toolCalls as $call) {
            $id = $anthropic ? $call->id : ($call->resultId ?? $call->id);
            if (($entry[$anthropic ? 'id' : 'call_id'] ?? null) === $id && ($entry['name'] ?? null) === $call->name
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
    private static function canonical(mixed $value): string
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
