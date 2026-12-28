<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;

/**
 * A step's calls, judged from its raw stored Anthropic blocks: a call is the
 * step's when a tool_use after the last fallback names its id. A call whose
 * only tool_use sits before the last fallback was made by a model the
 * provider fell back from; it is dropped, so it is never run, stored as a
 * call or sent, and so is its question, which nobody has to answer any more.
 * A call no tool_use names at all is not the step's, and the
 * step is refused. A step with no stored blocks is left as it is.
 *
 * @internal
 */
final class FallbackCalls
{
    /** The step with only its own calls; null when a call has no tool_use in its blocks. */
    public static function served(AssistantMessage $step): ?AssistantMessage
    {
        $blocks = $step->additionalContent['content_blocks'] ?? null;
        if (! is_array($blocks) || ! array_is_list($blocks) || $step->toolCalls === []) {
            return $step;
        }
        $lastFallback = null;
        foreach ($blocks as $position => $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'fallback') {
                $lastFallback = $position;
            }
        }
        $served = [];
        $before = [];
        foreach ($blocks as $position => $block) {
            if (! is_array($block) || ($block['type'] ?? null) !== 'tool_use' || ! is_string($block['id'] ?? null)) {
                continue;
            }
            if ($lastFallback !== null && $position < $lastFallback) {
                $before[$block['id']] = true;
            } else {
                $served[$block['id']] = true;
            }
        }
        $calls = [];
        foreach ($step->toolCalls as $call) {
            if (isset($served[$call->id])) {
                $calls[] = $call;
            } elseif (! isset($before[$call->id])) {
                return null;
            }
        }
        $asks = array_values(array_filter($step->toolApprovalRequests,
            static fn (ToolApprovalRequest $request): bool => isset($served[$request->toolCallId]) || ! isset($before[$request->toolCallId])));
        if (count($calls) === count($step->toolCalls) && count($asks) === count($step->toolApprovalRequests)) {
            return $step;
        }

        $kept = new AssistantMessage($step->content, $calls, $step->additionalContent, $asks);
        /** @var array<string, mixed> $options */
        $options = $step->providerOptions();
        $kept->withProviderOptions($options);
        if (($stability = $step->cacheStability()) !== null) {
            $kept->withCacheHint($stability, $step->cacheTtl());
        }

        return $kept;
    }
}
