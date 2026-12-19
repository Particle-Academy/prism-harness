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
}
