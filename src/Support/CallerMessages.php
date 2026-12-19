<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\UnmappableContent;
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
 * read from. A position is taken only when it is that same message, one of
 * the same class holding the same values, or the same kind of message naming
 * the same calls (or answering the same calls) in the same order. When any position is not, or the request's own
 * messages cannot be read, which message is the run's could only be guessed:
 * the request is refused (`unmappable_content`), and nothing of it is kept,
 * run or sent. Each request is checked before it is sent, so a refusal comes
 * before anything happens.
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
        $held = self::held($request);

        return self::restore($request->messages(), $held);
    }

    /**
     * Refuses a request whose messages do not line up with the run's own,
     * before it is sent.
     */
    public static function check(TextRequest|StructuredRequest $request): void
    {
        self::of($request);
    }

    /**
     * The request's messages as it holds them: a list of messages, or the
     * request is refused.
     *
     * @return list<Message>
     */
    public static function held(TextRequest|StructuredRequest $request): array
    {
        try {
            $messages = (new ReflectionProperty($request, 'messages'))->getValue($request);
        } catch (ReflectionException) {
            throw UnmappableContent::unalignedRequest();
        }
        if (! is_array($messages) || ! array_is_list($messages)) {
            throw UnmappableContent::unalignedRequest();
        }
        foreach ($messages as $message) {
            if (! $message instanceof Message) {
                throw UnmappableContent::unalignedRequest();
            }
        }

        return $messages;
    }

    /**
     * `$read` with each of its first positions put back to the message
     * `$held` has there; positions after them are left as they are. Refused
     * when `$read` is not a list, is shorter than `$held`, or any of those
     * positions is not the message `$held` has there.
     *
     * @param  array<int, Message>  $read
     * @param  list<Message>  $held
     * @return list<Message>
     */
    public static function restore(array $read, array $held): array
    {
        if (! array_is_list($read) || count($read) < count($held)) {
            throw UnmappableContent::unalignedRequest();
        }
        foreach ($held as $at => $message) {
            if (! self::samePlace($read[$at], $message)) {
                throw UnmappableContent::unalignedRequest();
            }
        }

        return [...$held, ...array_slice($read, count($held))];
    }

    /**
     * A text step whose messages are put back to `$held`; the step itself
     * when nothing changes.
     *
     * @param  list<Message>  $held
     */
    public static function textStep(TextStep $step, array $held): TextStep
    {
        $messages = self::restore($step->messages, $held);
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
     * @param  list<Message>  $held
     */
    public static function structuredStep(StructuredStep $step, array $held): StructuredStep
    {
        $messages = self::restore($step->messages, $held);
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
        // The same message, or one of the same class holding the same values,
        // compared strictly: a value that only compares loosely equal is a
        // different value.
        if ($read === $held || ($read::class === $held::class && self::exported($read) === self::exported($held))) {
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
     * Every value `$value` holds, at any depth, with each object's class:
     * what two messages are compared by. Deeper than a message can hold,
     * the request is refused.
     */
    private static function exported(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 64) {
            throw UnmappableContent::unalignedRequest();
        }
        if ($value instanceof \Closure) {
            return [\Closure::class, spl_object_id($value)];
        }
        if ($value instanceof \UnitEnum) {
            return [$value::class, $value->name];
        }
        if (is_object($value)) {
            $out = ["\0class" => $value::class];
            foreach ((array) $value as $key => $inner) {
                $out[$key] = self::exported($inner, $depth + 1);
            }

            return $out;
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $inner): mixed => self::exported($inner, $depth + 1), $value);
        }

        return $value;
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
