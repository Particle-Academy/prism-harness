<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The messages of a turn that ended with an error after one of its tools was
 * started, in a form every later request can send. A step keeps its text, its
 * calls and their results. Provider content of it that cannot be sent back is
 * left out, first what the provider ran itself, then the reply's own items.
 *
 * @internal
 */
final class LeftOutContent
{
    /** The stored key naming the provider content a step was stored without. Never sent. */
    public const MARK = 'harness_left_out';

    /** What is left out, each more than the one before. */
    private const STAGES = [
        [],
        ['provider_tool_calls', 'provider_tool_results'],
        ['provider_tool_calls', 'provider_tool_results', 'output_items', 'content_blocks'],
    ];

    /**
     * A step that cannot be sent without them either ends the list: its calls
     * cannot be told apart. Core starts none of them. Those a provider class
     * of the application started are stored without this (see
     * RunningStep::alone()). A call that waits
     * for a person reads that it did not run: the turn is over, and nobody is
     * asked about it any more.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public static function sendable(array $messages, string $provider): array
    {
        $sendable = [];
        $named = false;
        $waiting = [];
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                $message = self::step($message, $provider);
                if ($message === null) {
                    break;
                }
                $named = self::namesCallsByItem($message, $provider);
                $message = $named ? $message->withToolCalls(array_map(static fn (ToolCall $call): ToolCall => $call->resultId !== null ? $call
                    : new ToolCall($call->id, $call->name, $call->arguments, $call->id, $call->reasoningId, $call->reasoningSummary), $message->toolCalls)) : $message;
                $asked = array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $message->toolApprovalRequests);
                $waiting = array_filter($message->toolCalls, static fn (ToolCall $call): bool => in_array($call->id, $asked, true));
                $message = $asked === [] ? $message : new AssistantMessage($message->content, $message->toolCalls, $message->additionalContent);
            } elseif ($message instanceof ToolResultMessage && $named) {
                $message = new ToolResultMessage(array_map(static fn (ToolResult $result): ToolResult => $result->toolCallResultId !== null ? $result
                    : new ToolResult($result->toolCallId, $result->toolName, $result->args, $result->result, $result->toolCallId, $result->artifacts), $message->toolResults),
                    $message->toolApprovalResponses);
            }
            $sendable[] = $message;
        }

        return $waiting === [] ? $sendable : [...$sendable, new ToolResultMessage(array_values(array_map(static fn (ToolCall $call): ToolResult => new ToolResult(
            $call->id, $call->name, $call->argumentsForResult(), RunningStep::NOT_STARTED, $call->resultId), $waiting)))];
    }

    /** The step with as much of its provider content as can be sent; null when it cannot be sent at all. */
    private static function step(AssistantMessage $step, string $provider): ?AssistantMessage
    {
        foreach (self::STAGES as $keys) {
            $left = array_values(array_filter($keys, static fn (string $key): bool => ! empty($step->additionalContent[$key])));
            $kept = $left === [] ? $step : new AssistantMessage($step->content, $step->toolCalls,
                [...array_diff_key($step->additionalContent, array_flip($left)), self::MARK => $left], $step->toolApprovalRequests);
            $kept = FallbackCalls::served($kept);
            if ($kept !== null && ($left === [] || ! self::reasoningStandsAlone($kept)) && StepCallIds::unreplayable($kept, $provider) === null) {
                return $kept;
            }
        }

        return null;
    }

    /** Whether an item of reasoning is not followed by what it led to: that was left out, and the provider refuses the one without the other. */
    private static function reasoningStandsAlone(AssistantMessage $step): bool
    {
        $items = $step->additionalContent['output_items'] ?? null;
        $items = is_array($items) ? array_values($items) : [];
        foreach ($items as $index => $item) {
            if (is_array($item) && ($item['type'] ?? null) === 'reasoning'
                && ! in_array(is_array($items[$index + 1] ?? null) ? ($items[$index + 1]['type'] ?? null) : null, ['message', 'function_call'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the calls of the step go by the id of their item where they have
     * no call id: on OpenAI's Responses format, once the items themselves are
     * not there to say so.
     */
    private static function namesCallsByItem(AssistantMessage $step, string $provider): bool
    {
        return $provider === 'openai' && (config('prism.providers.openai.api_format') ?? 'responses') === 'responses'
            && empty($step->additionalContent['output_items']);
    }
}
