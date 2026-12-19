<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Providers\Anthropic\Maps\MessageMap as AnthropicMessageMap;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap as OpenAIMessageMap;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Throwable;

/**
 * Whether core refuses to send a stored step back as it is stored: its
 * stored provider content does not match its calls. Asked of core's own
 * request maps for the providers that keep such content (Anthropic's content
 * blocks, OpenAI's output items), so the answer is core's, never a copy of
 * its rule. A core that refuses nothing answers false.
 *
 * One clause is the harness's own, as core does not ask it: a stored output
 * item must name the item id of a call it answers to (the same call id),
 * wherever both carry one.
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
     * Whether a stored output item names an item id that no call with its
     * call id carries (each call carrying an item id of its own).
     */
    private static function itemIdsDiffer(AssistantMessage $step): bool
    {
        $items = $step->additionalContent['output_items'] ?? null;
        if (! is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if (! is_array($item) || ($item['type'] ?? null) !== 'function_call' || ! is_string($item['id'] ?? null)) {
                continue;
            }
            $ids = [];
            foreach ($step->toolCalls as $call) {
                if ($call->resultId !== null && $call->resultId === ($item['call_id'] ?? null)) {
                    $ids[] = $call->id;
                }
            }
            if ($ids !== [] && ! in_array($item['id'], $ids, true)) {
                return true;
            }
        }

        return false;
    }
}
