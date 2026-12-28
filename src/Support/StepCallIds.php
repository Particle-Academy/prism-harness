<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;
use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Exceptions\InvalidToolCallId;
use Prism\Harness\Exceptions\UnavailableToolCall;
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
use Prism\Prism\ValueObjects\ProviderToolCall;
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
            || self::repeats(array_map(static fn (ToolApprovalRequest $request): string => self::callNamed($request->toolCallId, $step->toolCalls), $step->toolApprovalRequests))
            || self::repeats(array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId, $step->toolApprovalRequests));
    }

    /**
     * The own id of the call of `$calls` that `$id` names: the one that has it
     * as its id, else the one that has it as its call id. `$id` when none has.
     *
     * @param  array<array-key, ToolCall>  $calls
     */
    public static function callNamed(string $id, array $calls): string
    {
        $ids = array_map(static fn (ToolCall $call): string => $call->id, $calls);
        foreach (in_array($id, $ids, true) ? [] : $calls as $call) {
            if ($call->resultId === $id) {
                return $call->id;
            }
        }

        return $id;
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
     * With `$offered`, the names of the tools the turn offers, a call with an
     * empty id is refused with `invalid_tool_call_id` (see EmptyCallId), and
     * a call with an empty name with `tool_not_available`, both before any
     * call of the step runs. A call naming a tool not offered refuses the
     * step through `$gate`: none of its calls runs, each is answered, and the
     * run continues. Without a gate it is refused with `tool_not_available`.
     *
     * With `$byName` (see PairingFormat), the step's ids are not judged: a
     * call with an empty name is refused with `invalid_tool_call_id`.
     *
     * @param  array<string, true>  $seen
     * @param  list<string>|null  $offered
     *
     * @throws DuplicateToolCallId
     * @throws InvalidToolCallId
     * @throws UnavailableToolCall
     */
    public static function observe(StreamEvent $event, array &$seen, ?array $offered = null, ?StepGate $gate = null, bool $byName = false): void
    {
        if ($event instanceof StepStartEvent || $event instanceof StepFinishEvent) {
            $seen = [];
            if ($gate !== null) {
                $gate->refused = false;
            }

            return;
        }
        if (! $event instanceof ToolCallEvent) {
            return;
        }
        $call = $event->toolCall;
        if ($byName) {
            // Paired by name: the name is the key, and ids are not judged.
            if (EmptyCallId::is($call->name)) {
                throw InvalidToolCallId::inStep();
            }
            if ($offered !== null && ! in_array($call->name, $offered, true)) {
                if ($gate === null) {
                    throw UnavailableToolCall::inStep();
                }
                $gate->refused = true;
            }

            return;
        }
        if ($offered !== null) {
            if (EmptyCallId::is($call->id) || ($call->resultId !== null && EmptyCallId::is($call->resultId))) {
                throw InvalidToolCallId::inStep();
            }
            if ($call->name === '') {
                throw UnavailableToolCall::inStep();
            }
            if (! in_array($call->name, $offered, true)) {
                if ($gate === null) {
                    throw UnavailableToolCall::inStep();
                }
                // None of the step's calls runs; core answers this one as a
                // tool it does not have, and the gate answers the rest.
                $gate->refused = true;
            }
        }
        $keys = ['id:'.$call->id, 'pair:'.($call->resultId ?? $call->id)];
        if ($call->resultId !== null) {
            $keys[] = 'result:'.$call->resultId;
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
     * The names of the tools `$generation` offers, which a streamed call is
     * admitted against (see observe()).
     *
     * @return list<string>
     */
    public static function offeredBy(TextPending|StructuredPending $generation): array
    {
        return array_values(array_map(static fn (Tool $tool): string => $tool->name(), $generation->toRequest()->tools()));
    }

    /**
     * Why a step cannot be replayed, asked the same way of a step when it is
     * received and of a stored step when a thread is recovered: its calls
     * repeat an id (`repeated_call_id`), its stored content does not match
     * its calls (`stored_content_mismatch`, see StoredStepCheck), or it holds
     * an empty id (`empty_call_id`, see EmptyCallId). Null when it can be.
     * On a format that pairs results by name (see PairingFormat), its ids
     * are not judged, and a call with an empty name is `empty_call_id`. Every provider is held to this, xAI included.
     */
    public static function unreplayable(AssistantMessage $step, ?string $provider): ?string
    {
        if (PairingFormat::byName($provider)) {
            if (! self::named($step)) {
                return 'empty_call_id';
            }
        } else {
            if (! self::identified(fn () => self::assertCallsIdentified($step, InvalidToolCallId::stored(...)))) {
                return 'empty_call_id';
            }
            if ($step->toolCalls !== [] && self::repeat($step)) {
                return 'repeated_call_id';
            }
        }
        if (StoredStepCheck::refused($step, $provider)) {
            return 'stored_content_mismatch';
        }

        return self::identified(fn () => self::assertProviderRunIdentified($step, InvalidToolCallId::stored(...))) ? null : 'empty_call_id';
    }

    /**
     * Refuse messages a provider step produced, before any of them is
     * stored, when one of their steps cannot be replayed (see
     * unreplayable()): with `duplicate_tool_call_id` when its calls repeat
     * an id, otherwise with `unreplayable_stored_content`.
     *
     * @param  iterable<mixed>  $messages
     *
     * A step with an empty id is refused first, with
     * `invalid_tool_call_id`, and one with a call of an empty name with
     * `tool_not_available`.
     *
     * @throws DuplicateToolCallId
     * @throws InvalidToolCallId
     * @throws UnavailableToolCall
     * @throws UnreplayableStoredContent
     */
    public static function assertReceivable(iterable $messages, ?string $provider): void
    {
        $byName = PairingFormat::byName($provider);
        foreach ($messages as $message) {
            if (! $message instanceof AssistantMessage) {
                continue;
            }
            if ($byName) {
                if (! self::named($message)) {
                    throw InvalidToolCallId::inStep();
                }

                continue;
            }
            self::assertCallsIdentified($message, InvalidToolCallId::inStep(...));
            foreach ($message->toolCalls as $call) {
                if ($call->name === '') {
                    throw UnavailableToolCall::inStep();
                }
            }
        }
        $reasons = [];
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                $reasons[] = self::unreplayable($message, $provider);
            }
        }
        if (in_array('repeated_call_id', $reasons, true)) {
            throw DuplicateToolCallId::inStep();
        }
        if (in_array('stored_content_mismatch', $reasons, true)) {
            throw UnreplayableStoredContent::atReceipt();
        }
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage) {
                self::assertProviderRunIdentified($message, InvalidToolCallId::inStep(...));
            }
        }
    }

    /**
     * Refuse with `$refusal` a step holding an empty id (see EmptyCallId): a
     * call's id or result id, a provider-run call's id, or the id of a
     * provider-run tool use or of its result in the step's stored blocks.
     *
     * @param  Closure(): InvalidToolCallId  $refusal
     *
     * @throws InvalidToolCallId
     */
    public static function assertIdentified(AssistantMessage $step, Closure $refusal): void
    {
        self::assertCallsIdentified($step, $refusal);
        self::assertProviderRunIdentified($step, $refusal);
    }

    /**
     * @param  Closure(): InvalidToolCallId  $refusal
     *
     * @throws InvalidToolCallId
     */
    public static function assertCallsIdentified(AssistantMessage $step, Closure $refusal): void
    {
        foreach ($step->toolCalls as $call) {
            if (EmptyCallId::is($call->id) || ($call->resultId !== null && EmptyCallId::is($call->resultId))) {
                throw $refusal();
            }
        }
    }

    /**
     * Judged after the step's stored content is held to the shared list, so
     * a kind the list refuses is refused as that.
     *
     * @param  Closure(): InvalidToolCallId  $refusal
     *
     * @throws InvalidToolCallId
     */
    public static function assertProviderRunIdentified(AssistantMessage $step, Closure $refusal): void
    {
        $calls = $step->additionalContent['provider_tool_calls'] ?? null;
        foreach (is_array($calls) ? $calls : [] as $call) {
            // A provider-run call as core holds it, or as it is stored.
            $id = match (true) {
                $call instanceof ProviderToolCall => $call->id,
                is_array($call) && is_array($call['__prism_props'] ?? null) => $call['__prism_props']['id'] ?? null,
                is_array($call) => $call['id'] ?? null,
                default => null,
            };
            if (EmptyCallId::is($id)) {
                throw $refusal();
            }
        }
        $blocks = [
            ...(is_array($step->additionalContent['content_blocks'] ?? null) ? $step->additionalContent['content_blocks'] : []),
            ...(is_array($step->additionalContent['provider_tool_results'] ?? null) ? $step->additionalContent['provider_tool_results'] : []),
        ];
        foreach ($blocks as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if (! is_string($type)) {
                continue;
            }
            if ($type !== 'tool_use' && str_ends_with($type, '_tool_use') && EmptyCallId::is($block['id'] ?? null)) {
                throw $refusal();
            }
            if ($type !== 'tool_result' && str_ends_with($type, '_tool_result') && EmptyCallId::is($block['tool_use_id'] ?? null)) {
                throw $refusal();
            }
        }
    }

    /** Whether every call of the step has a name that is not empty (see EmptyCallId). */
    private static function named(AssistantMessage $step): bool
    {
        foreach ($step->toolCalls as $call) {
            if (EmptyCallId::is($call->name)) {
                return false;
            }
        }

        return true;
    }

    /** @param  callable(): void  $check */
    private static function identified(callable $check): bool
    {
        try {
            $check();
        } catch (InvalidToolCallId) {
            return false;
        }

        return true;
    }

    /** @param list<string> $ids */
    private static function repeats(array $ids): bool
    {
        return count($ids) !== count(array_unique($ids, SORT_STRING));
    }
}
