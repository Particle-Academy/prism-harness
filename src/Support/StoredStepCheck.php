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
    public static function refused(AssistantMessage $step): bool
    {
        $maps = [
            static fn (): array => AnthropicMessageMap::map([$step]),
            static fn (): array => (new OpenAIMessageMap([$step], []))(),
        ];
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
