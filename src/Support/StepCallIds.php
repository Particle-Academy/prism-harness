<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Exceptions\UnreplayableStoredContent;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * Whether one step's tool calls repeat an id within the step: their ids,
 * their result ids (the call id a provider pairs results by, where it has
 * one), the keys their results are paired by (the result id, else the id),
 * the call ids their approval requests name, or those requests' approval
 * ids. An empty id is an id. Ids are compared exactly.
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
            || self::repeats(array_values(array_filter(array_map(static fn (ToolCall $call): ?string => $call->resultId, $calls), static fn (?string $id): bool => $id !== null)))
            // The key each call's result is paired by: its result id when it
            // has one, its id otherwise.
            || self::repeats(array_map(static fn (ToolCall $call): string => $call->resultId ?? $call->id, $calls));
    }

    /**
     * Refuse the streamed step at the first call whose id, result id or pairing key an
     * earlier call of the same step already used. Core yields every call of
     * a streamed step before it runs any of them, so a consumer that stops
     * here leaves every call of the step unrun. `$seen` is the step's ids so
     * far; a step boundary clears it.
     *
     * With `$gatedTools` (see assertDistinct()), calls that only share their
     * ids are kept while none of the step's calls names a gated tool or
     * carries a result id; the step is refused at the first call that does.
     *
     * @param  array<string, true>  $seen
     * @param  list<string>|null  $gatedTools
     *
     * @throws DuplicateToolCallId
     */
    public static function observe(StreamEvent $event, array &$seen, ?array $gatedTools = null): void
    {
        if ($event instanceof StepStartEvent || $event instanceof StepFinishEvent) {
            $seen = [];

            return;
        }
        if (! $event instanceof ToolCallEvent) {
            return;
        }
        $call = $event->toolCall;
        $keys = ['id:'.$call->id, 'pair:'.($call->resultId ?? $call->id)];
        if ($call->resultId !== null) {
            $keys[] = 'result:'.$call->resultId;
        }
        if ($gatedTools !== null && ($call->resultId !== null || in_array($call->name, $gatedTools, true))) {
            $seen["\0gated"] = true;
        }
        $repeats = isset($seen["\0repeats"]);
        foreach ($keys as $key) {
            $repeats = $repeats || isset($seen[$key]);
        }
        if ($repeats && ($gatedTools === null || isset($seen["\0gated"]))) {
            throw DuplicateToolCallId::inStep();
        }
        if ($repeats) {
            $seen["\0repeats"] = true;
        }
        foreach ($keys as $key) {
            $seen[$key] = true;
        }
    }

    /**
     * The gated tool names a streamed step of `$generation` is observed with
     * (see observe()): only on xAI, which gives parallel calls one id; null
     * (every repeat refused) on every other provider.
     *
     * @return list<string>|null
     */
    public static function exemptionFor(TextPending|StructuredPending $generation): ?array
    {
        if ($generation->providerKey() !== Provider::XAI->value) {
            return null;
        }

        return array_values(array_map(
            static fn (Tool $tool): string => $tool->name(),
            array_filter($generation->toRequest()->tools(), static fn (Tool $tool): bool => $tool->hasApprovalConfigured()),
        ));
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
