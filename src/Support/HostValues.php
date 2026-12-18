<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\InconsistentHostValue;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The value objects a host hands the harness, checked against their own
 * serialised form and passed on as plain core values, before anything
 * checks, announces or writes them.
 *
 * Every check reads properties, while every write stores `toArray()`. A
 * subclass can make the two disagree, and then a check would pass on one
 * value while another is stored and later read. Each tool call, approval
 * request, tool result and decision is compared with a plain core copy built
 * from its properties, on the fields core defines (a subclass may add its
 * own): when they differ it is refused ({@see InconsistentHostValue}), before
 * anything happens; when they agree the plain copy goes on, so nothing
 * downstream reads the subclass again.
 *
 * A value a host hands in that holds an object of its own (a call's
 * arguments, a result's arguments or value, a user row's attributes) is read
 * ONCE, as the JSON it encodes to, and that copy goes on: an object that
 * answers differently each time it is read cannot pass one value to the
 * checks and store another.
 *
 * Nothing else is mapped or sealed here: the write stores the plain values
 * once, as it always has. System rows carry nothing of the host's but text
 * and are passed through.
 *
 * @internal
 */
final class HostValues
{
    /**
     * @param  list<Message>  $messages
     * @return list<Message>
     *
     * @throws InconsistentHostValue
     */
    public static function messages(array $messages): array
    {
        return array_map(self::message(...), $messages);
    }

    /** @throws InconsistentHostValue */
    public static function message(Message $message): Message
    {
        if ($message instanceof AssistantMessage) {
            return new AssistantMessage(
                $message->content,
                array_map(self::call(...), $message->toolCalls),
                $message->additionalContent,
                array_map(self::request(...), $message->toolApprovalRequests),
            );
        }
        if ($message instanceof ToolResultMessage) {
            return new ToolResultMessage(
                array_map(self::result(...), $message->toolResults),
                self::decisions($message->toolApprovalResponses),
            );
        }
        if ($message instanceof UserMessage && ! UnusableArguments::isPlain($message->additionalAttributes)) {
            // Its stored form, read back: what the write stores and every reader reads.
            $row = self::snapshot(MessageMapper::toArray($message));

            return MessageMapper::fromArray(MessageMapper::TYPE_USER, is_array($row) ? $row : []);
        }

        return $message;
    }

    /**
     * Refuse a host's tool result holding a value JSON cannot carry, in any
     * field (its result, its arguments, its artifacts), before anything is
     * written. A host's result is the host's value, not a tool's return:
     * only a tool's own return, in a run, is recorded as the tool failing
     * ({@see UnserialisableResult}).
     *
     * @param  list<Message>  $messages
     *
     * @throws UnmappableContent unserialisable_value
     */
    public static function assertSerialisable(array $messages): void
    {
        foreach ($messages as $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }
            foreach ($message->toolResults as $result) {
                if (json_encode($result->toArray()) === false) {
                    throw UnmappableContent::unserialisableValue();
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $decisions
     * @return list<ToolApprovalResponse>
     *
     * @throws InconsistentHostValue
     */
    public static function decisions(array $decisions): array
    {
        $plain = [];
        foreach ($decisions as $decision) {
            if (! $decision instanceof ToolApprovalResponse) {
                throw new \InvalidArgumentException('A decision must be a '.ToolApprovalResponse::class.'.');
            }
            $plain[] = self::same('decision', $decision, new ToolApprovalResponse($decision->approvalId, $decision->approved, $decision->reason));
        }

        return $plain;
    }

    /** @throws InconsistentHostValue */
    public static function request(ToolApprovalRequest $request): ToolApprovalRequest
    {
        return self::same('approval request', $request, new ToolApprovalRequest($request->approvalId, $request->toolCallId, $request->argumentsFormat), ['arguments_format']);
    }

    /** @throws InconsistentHostValue */
    private static function call(ToolCall $call): ToolCall
    {
        $plain = self::same('tool call', $call, new ToolCall($call->id, $call->name, $call->arguments, $call->resultId, $call->reasoningId, $call->reasoningSummary), ['arguments_malformed']);

        return UnusableArguments::plainCall($plain);
    }

    /** @throws InconsistentHostValue */
    private static function result(ToolResult $result): ToolResult
    {
        $plain = self::same('tool result', $result, new ToolResult($result->toolCallId, $result->toolName, $result->args, $result->result, $result->toolCallResultId, $result->artifacts));
        if (UnusableArguments::isPlain($plain->args) && UnusableArguments::isPlain($plain->result)) {
            return $plain;
        }
        $args = self::snapshot($plain->args);
        $value = self::snapshot($plain->result);

        return new ToolResult($plain->toolCallId, $plain->toolName, is_array($args) ? $args : [], is_array($value) || is_scalar($value) || $value === null ? $value : null, $plain->toolCallResultId, $plain->artifacts);
    }

    /**
     * `$value` as its JSON reads back, read once.
     *
     * @throws UnmappableContent unserialisable_value
     */
    private static function snapshot(mixed $value): mixed
    {
        $json = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw UnmappableContent::unserialisableValue();
        }

        return json_decode($json, true);
    }

    /**
     * `$plain` when `$value` serialises as it does on every field core
     * defines: those of `$plain`'s own serialised form, and the fields core
     * writes only for some values (`$conditional`), which must be absent
     * from both or equal in both.
     *
     * @template T of object
     *
     * @param  'tool call'|'approval request'|'tool result'|'decision'  $kind
     * @param  T  $plain
     * @param  list<string>  $conditional
     * @return T
     *
     * @throws InconsistentHostValue
     */
    private static function same(string $kind, object $value, object $plain, array $conditional = []): object
    {
        if ($value::class === $plain::class) {
            return $plain;
        }
        $expected = self::serialised($plain);
        $actual = self::serialised($value);
        if ($expected === null || $actual === null) {
            throw InconsistentHostValue::of($kind);
        }
        foreach ($expected as $field => $form) {
            if (! array_key_exists($field, $actual) || $actual[$field] !== $form) {
                throw InconsistentHostValue::of($kind);
            }
        }
        foreach ($conditional as $field) {
            if (array_key_exists($field, $actual) !== array_key_exists($field, $expected)) {
                throw InconsistentHostValue::of($kind);
            }
        }

        return $plain;
    }

    /** @return array<array-key, mixed>|null the value's toArray() as JSON reads it back */
    private static function serialised(object $value): ?array
    {
        if (! method_exists($value, 'toArray')) {
            return null;
        }
        $json = json_encode($value->toArray());
        $read = $json === false ? null : json_decode($json, true);

        return is_array($read) ? $read : null;
    }
}
