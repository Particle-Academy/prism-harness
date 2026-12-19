<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\Contracts\Message;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Step as TextStep;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use ReflectionException;
use ReflectionProperty;

/**
 * A request's conversation as the run holds it, not as core sends it.
 *
 * Core reads a request's messages as a provider may be sent them: a call
 * whose arguments it refuses, once answered, goes out with no arguments, on
 * a copy of the step made on every read. A step's messages are that read. A
 * run that kept the copy would store the step again as if it were new, or
 * store the call without its refused marker and flag, and send it again
 * beside the step it was copied from.
 *
 * So what core read is put back, POSITION BY POSITION, to the messages the
 * request holds: each message the run gave it, in its place. The read keeps
 * the request's order and length, so each position is the message it was
 * read from. A position is taken only when it is that same message, or the
 * same kind of message naming the same calls (or answering the same calls)
 * in the same order; when any position is not, nothing is put back and the
 * read is returned as core gave it.
 *
 * Only what the run keeps changes. What a provider is sent is read from the
 * request again, by core, at send time.
 *
 * @internal
 */
final class CallerMessages
{
    /**
     * The request's messages as the run gave them. Core's own read runs
     * first, so every check core makes on reading them still applies.
     *
     * @return list<Message>
     */
    public static function of(TextRequest|StructuredRequest $request): array
    {
        $read = array_values($request->messages());
        $held = self::held($request);

        return $held === null ? $read : self::restore($read, $held);
    }

    /**
     * The request's messages as it holds them, or null when they cannot be
     * read.
     *
     * @return list<Message>|null
     */
    public static function held(TextRequest|StructuredRequest $request): ?array
    {
        try {
            $messages = (new ReflectionProperty($request, 'messages'))->getValue($request);
        } catch (ReflectionException) {
            return null;
        }
        if (! is_array($messages)) {
            return null;
        }
        $held = [];
        foreach ($messages as $message) {
            if (! $message instanceof Message) {
                return null;
            }
            $held[] = $message;
        }

        return $held;
    }

    /**
     * `$read` with each of its first positions put back to the message
     * `$held` has there; positions after them are left as they are.
     *
     * @param  array<int, Message>  $read
     * @param  list<Message>  $held
     * @return list<Message>
     */
    public static function restore(array $read, array $held): array
    {
        $read = array_values($read);
        if (count($read) < count($held)) {
            return $read;
        }
        foreach ($held as $at => $message) {
            if (! self::samePlace($read[$at], $message)) {
                return $read;
            }
        }

        return [...$held, ...array_slice($read, count($held))];
    }

    /**
     * A text step whose messages are put back to `$held`; the step itself
     * when nothing changes.
     *
     * @param  list<Message>|null  $held
     */
    public static function textStep(TextStep $step, ?array $held): TextStep
    {
        $messages = $held === null ? $step->messages : self::restore($step->messages, $held);
        if ($messages === array_values($step->messages)) {
            return $step;
        }

        return new TextStep($step->text, $step->finishReason, $step->toolCalls, $step->toolResults, $step->providerToolCalls,
            $step->usage, $step->meta, $messages, $step->systemPrompts, $step->additionalContent, $step->raw,
            $step->toolApprovalRequests);
    }

    /**
     * A structured step whose messages are put back to `$held`; the step
     * itself when nothing changes.
     *
     * @param  list<Message>|null  $held
     */
    public static function structuredStep(StructuredStep $step, ?array $held): StructuredStep
    {
        $messages = $held === null ? $step->messages : self::restore($step->messages, $held);
        if ($messages === array_values($step->messages)) {
            return $step;
        }

        return new StructuredStep(text: $step->text, finishReason: $step->finishReason, usage: $step->usage, meta: $step->meta,
            messages: $messages, systemPrompts: $step->systemPrompts, additionalContent: $step->additionalContent,
            structured: $step->structured, toolCalls: $step->toolCalls, providerToolCalls: $step->providerToolCalls,
            toolResults: $step->toolResults, raw: $step->raw, toolApprovalRequests: $step->toolApprovalRequests);
    }

    private static function samePlace(Message $read, Message $held): bool
    {
        if ($read === $held) {
            return true;
        }
        if ($read instanceof AssistantMessage && $held instanceof AssistantMessage) {
            return self::callIds($read->toolCalls) === self::callIds($held->toolCalls);
        }
        if ($read instanceof ToolResultMessage && $held instanceof ToolResultMessage) {
            return self::resultIds($read->toolResults) === self::resultIds($held->toolResults);
        }

        return false;
    }

    /**
     * @param  array<int, ToolCall>  $calls
     * @return list<array{string, string}>
     */
    private static function callIds(array $calls): array
    {
        return array_values(array_map(static fn (ToolCall $call): array => [$call->id, $call->name], $calls));
    }

    /**
     * @param  array<int, ToolResult>  $results
     * @return list<string>
     */
    private static function resultIds(array $results): array
    {
        return array_values(array_map(static fn (ToolResult $result): string => $result->toolCallId, $results));
    }
}
