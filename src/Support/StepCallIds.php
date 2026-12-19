<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Exceptions\UnreplayableStoredContent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * Whether one step's tool calls repeat an id within the step: their ids,
 * their result ids (the call id a provider pairs results by, where it has
 * one), the call ids their approval requests name, or those requests'
 * approval ids. An empty id is an id. Ids are compared exactly.
 *
 * @internal
 */
final class StepCallIds
{
    public static function repeat(AssistantMessage $step): bool
    {
        return self::repeatCalls($step->toolCalls)
            || self::repeats(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $step->toolApprovalRequests))
            || self::repeats(array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId, $step->toolApprovalRequests));
    }

    /** @param array<array-key, ToolCall> $calls */
    public static function repeatCalls(array $calls): bool
    {
        return self::repeats(array_map(static fn (ToolCall $call): string => $call->id, $calls))
            || self::repeats(array_values(array_filter(array_map(static fn (ToolCall $call): ?string => $call->resultId, $calls), static fn (?string $id): bool => $id !== null)));
    }

    /**
     * Refuse the streamed step at the first call whose id or result id an
     * earlier call of the same step already used. Core yields every call of
     * a streamed step before it runs any of them, so a consumer that stops
     * here leaves every call of the step unrun. `$seen` is the step's ids so
     * far; a step boundary clears it.
     *
     * @param  array<string, true>  $seen
     *
     * @throws DuplicateToolCallId
     */
    public static function observe(StreamEvent $event, array &$seen): void
    {
        if ($event instanceof StepStartEvent || $event instanceof StepFinishEvent) {
            $seen = [];

            return;
        }
        if (! $event instanceof ToolCallEvent) {
            return;
        }
        $keys = ['id:'.$event->toolCall->id];
        if ($event->toolCall->resultId !== null) {
            $keys[] = 'result:'.$event->toolCall->resultId;
        }
        foreach ($keys as $key) {
            if (isset($seen[$key])) {
                throw DuplicateToolCallId::inStep();
            }
        }
        foreach ($keys as $key) {
            $seen[$key] = true;
        }
    }

    /**
     * Refuse messages a provider step produced when one of their steps
     * repeats an id, before any of them is stored.
     *
     * With `$gatedTools` (a provider that gives parallel calls one id), a
     * step whose calls only share their ids, none of them naming a gated
     * tool and the step asking no approval, is kept.
     *
     * @param  iterable<mixed>  $messages
     * @param  list<string>|null  $gatedTools
     *
     * @throws DuplicateToolCallId
     */
    public static function assertDistinct(iterable $messages, ?array $gatedTools = null): void
    {
        foreach ($messages as $message) {
            if (! $message instanceof AssistantMessage || $message->toolCalls === [] || ! self::repeat($message)) {
                continue;
            }
            if ($gatedTools !== null && self::sharedIdsOnly($message, $gatedTools)) {
                continue;
            }

            throw DuplicateToolCallId::inStep();
        }
    }

    /**
     * Refuse messages a provider step produced when core would refuse to
     * send one of them back as it is: its provider content names calls
     * other than its own (see StoredStepCheck), before any of them is stored.
     *
     * @param  iterable<mixed>  $messages
     *
     * @throws UnreplayableStoredContent
     */
    public static function assertReplayable(iterable $messages, string $provider): void
    {
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage && StoredStepCheck::refused($message, $provider)) {
                throw UnreplayableStoredContent::atReceipt();
            }
        }
    }

    /** @param list<string> $gatedTools */
    private static function sharedIdsOnly(AssistantMessage $step, array $gatedTools): bool
    {
        if ($step->toolApprovalRequests !== []) {
            return false;
        }
        foreach ($step->toolCalls as $call) {
            if ($call->resultId !== null || in_array($call->name, $gatedTools, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $ids */
    private static function repeats(array $ids): bool
    {
        return count($ids) !== count(array_unique($ids, SORT_STRING));
    }
}
