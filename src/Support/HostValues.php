<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use JsonException;
use Prism\Harness\Exceptions\InconsistentHostValue;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Support\Json;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use stdClass;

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
 * Nothing is mapped or sealed here: the write stores the plain values once,
 * as it always has. User and system rows carry no call or decision and are
 * passed through.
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

        return $message;
    }

    /**
     * Refuse a host's tool result holding a value JSON cannot carry, in any
     * field (its result, its arguments, its artifacts), and any message
     * whose stored row could not be read back (one nested deeper than the
     * reader takes, measured in the row, not in the value alone), before
     * anything is written. A host's result is the host's value, not a tool's
     * return: only a tool's own return, in a run, is recorded as the tool
     * failing ({@see UnserialisableResult}).
     *
     * @param  list<Message>  $messages
     *
     * @throws UnmappableContent unserialisable_value
     */
    public static function assertSerialisable(array $messages): void
    {
        foreach ($messages as $message) {
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    if (json_encode($result->toArray()) === false) {
                        throw UnmappableContent::unserialisableValue();
                    }
                }
            }
            if (! StoredPayload::fits(MessageMapper::toArray($message))) {
                throw UnmappableContent::unserialisableValue();
            }
        }
    }

    /**
     * Refuse a host's tool call whose arguments, stored, would be sent back
     * to a provider as something else, before anything is written, and pass
     * each call on with its arguments as that one checked encoding read back,
     * so what was checked is what is stored. A call is stored as the object
     * it runs with, and core decodes the stored text for the wire folding
     * every populated object into an array, so an object keyed `0`, `1`, ...
     * in order nested in arguments given as an array would be stored as that
     * object and sent as a list. A model's arguments from a built-in provider
     * are decoded from provider text with that fold already, so they cannot
     * hold one; a custom provider's, given as an array, could.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     *
     * @throws InconsistentHostValue
     */
    public static function replayable(array $messages): array
    {
        return array_map(static fn (Message $message): Message => $message instanceof AssistantMessage && $message->toolCalls !== []
            ? new AssistantMessage(
                $message->content,
                array_map(self::replayableCall(...), $message->toolCalls),
                $message->additionalContent,
                $message->toolApprovalRequests,
            )
            : $message, $messages);
    }

    /**
     * The call, with arguments given as an array replaced by its stored
     * encoding read back as plain data, when that encoding is sent as itself
     * once read back. Arguments core refuses are stored as its marker, so
     * they are passed on as they are; a row JSON cannot write or read back is
     * refused as unserialisable after this, so any other failure here refuses
     * the call.
     *
     * @throws InconsistentHostValue
     */
    private static function replayableCall(ToolCall $call): ToolCall
    {
        if ($call->hasMalformedArguments()) {
            return $call;
        }
        try {
            $stored = json_encode($call->argumentsAsObject(), JSON_THROW_ON_ERROR);

            // A populated map encodes as the object it was: core refuses
            // arguments keyed by integers, so the top level is never a list.
            $replayed = json_encode(Json::decode($stored, preservingContainerTypes: true), JSON_THROW_ON_ERROR) === $stored;
            $read = is_array($call->arguments) ? json_decode($stored, false, 512, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $replayed = false;
        }
        if (! $replayed) {
            throw InconsistentHostValue::of('tool call');
        }

        return $read instanceof stdClass
            ? new ToolCall($call->id, $call->name, get_object_vars($read), $call->resultId, $call->reasoningId, $call->reasoningSummary)
            : $call;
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
        return self::same('tool call', $call, new ToolCall($call->id, $call->name, $call->arguments, $call->resultId, $call->reasoningId, $call->reasoningSummary), ['arguments_malformed']);
    }

    /**
     * The plain result carries its artifacts' metadata as their plain copy,
     * resolved once ({@see JsonCarried}), so nothing after this asks a
     * JsonSerializable in it again. Metadata JSON does not carry as itself
     * is refused here, before anything is written.
     *
     * @throws InconsistentHostValue
     * @throws UnmappableContent unserialisable_value
     */
    private static function result(ToolResult $result): ToolResult
    {
        $artifacts = JsonCarried::artifacts($result->artifacts);
        if ($artifacts === null) {
            throw UnmappableContent::unserialisableValue();
        }
        self::artifacts($result->artifacts, $artifacts);

        return self::same('tool result', $result, new ToolResult($result->toolCallId, $result->toolName, $result->args, $result->result, $result->toolCallResultId, $artifacts));
    }

    /**
     * Each artifact as given checked against its plain copy, in order: an
     * artifact subclass whose serialised form says other than its properties
     * is refused, as the tool result that holds it. The plain copies are what
     * is sent and stored, so a disagreeing artifact would otherwise be stored
     * as its properties, whatever its own serialised form says.
     *
     * @param  array<array-key, mixed>  $artifacts  the artifacts as given
     * @param  list<Artifact>  $plain  their plain copies ({@see JsonCarried::artifacts()})
     *
     * @throws InconsistentHostValue
     */
    public static function artifacts(array $artifacts, array $plain): void
    {
        foreach (array_values($artifacts) as $at => $artifact) {
            if ($artifact instanceof Artifact && isset($plain[$at])) {
                self::same('tool result', $artifact, $plain[$at]);
            }
        }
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
