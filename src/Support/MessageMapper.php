<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Support\JsonMap;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\Media\Media;
use Prism\Prism\ValueObjects\Media\Text;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use stdClass;

/**
 * Turns a Prism message into a storable array and back again.
 *
 * Faithfulness here is the whole job. A thread is replayed to the model as
 * context, so anything this mapper drops does not surface as an error — it
 * surfaces as a model that has forgotten something, which is far harder to
 * trace back to its cause. Tool calls and tool results matter most: lose them
 * and a conversation interrupted mid-tool-loop cannot be resumed at all.
 */
final class MessageMapper
{
    public const TYPE_SYSTEM = 'system';

    public const TYPE_USER = 'user';

    public const TYPE_ASSISTANT = 'assistant';

    public const TYPE_TOOL_RESULT = 'tool_result';

    public static function typeOf(Message $message): string
    {
        return match (true) {
            $message instanceof SystemMessage => self::TYPE_SYSTEM,
            $message instanceof UserMessage => self::TYPE_USER,
            $message instanceof AssistantMessage => self::TYPE_ASSISTANT,
            $message instanceof ToolResultMessage => self::TYPE_TOOL_RESULT,
            default => throw UnmappableContent::unknownMessageType($message::class),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function toArray(Message $message): array
    {
        return match (true) {
            $message instanceof SystemMessage => [
                'content' => $message->content,
            ],
            $message instanceof UserMessage => [
                'content' => $message->content,
                'additional_content' => array_map(
                    ContentPartMapper::toArray(...),
                    self::authoredParts($message),
                ),
                'additional_attributes' => $message->additionalAttributes,
            ],
            $message instanceof AssistantMessage => self::assistantToArray($message),
            $message instanceof ToolResultMessage => [
                'tool_results' => array_values(array_map(fn (ToolResult $r): array => $r->toArray(), $message->toolResults)),
                'tool_approval_responses' => array_values(array_map(
                    fn (ToolApprovalResponse $r): array => $r->toArray(),
                    $message->toolApprovalResponses,
                )),
            ],
            default => throw UnmappableContent::unknownMessageType($message::class),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function assistantToArray(AssistantMessage $message): array
    {
        // Unusable argument text is never stored, on any write path: each
        // provider item's is replaced by core's marker, and the call it
        // belongs to is stored as core stores a malformed call (G-472).
        [$calls, $content] = UnusableArguments::sealed(
            // A LIST, whatever keys core gave the calls: an OpenAI step
            // whose call follows a reasoning item arrives keyed from 1,
            // and a keyed array is stored as a JSON object, which no
            // reader takes for a step's calls (G-387 round 18, N1).
            array_values($message->toolCalls),
            // Encoded, not passed through: Anthropic wraps EVERY assistant
            // reply in a MessagePartWithCitations object, and a raw array
            // here comes back as an array and TypeErrors inside the
            // provider's mapper on the next call.
            ValueObjectMapper::encode(self::withoutReplayedMarks($message->additionalContent)),
        );

        return [
            'content' => $message->content,
            'tool_calls' => $calls,
            // A MAP even when empty. A bare empty array is stored as `[]`,
            // a list, where the TypeScript and Python harnesses store `{}`;
            // prism-parity's harness-thread-rows corpus pins the shape.
            'additional_content' => JsonMap::of($content),
            'tool_approval_requests' => array_values(array_map(
                fn (ToolApprovalRequest $r): array => $r->toArray(),
                $message->toolApprovalRequests,
            )),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromArray(string $type, array $payload): Message
    {
        return match ($type) {
            self::TYPE_SYSTEM => new SystemMessage((string) ($payload['content'] ?? '')),
            self::TYPE_USER => new UserMessage(
                (string) ($payload['content'] ?? ''),
                array_map(ContentPartMapper::fromArray(...), self::arr($payload, 'additional_content')),
                self::arr($payload, 'additional_attributes'),
            ),
            self::TYPE_ASSISTANT => new AssistantMessage(
                (string) ($payload['content'] ?? ''),
                // One rule for what is a step (G-408): only the objects of a
                // tool_calls list are calls, here as for every reader.
                array_map(self::toolCall(...), StepRows::objectCalls($payload['tool_calls'] ?? null) ?? []),
                self::withoutReplayedMarks(ValueObjectMapper::decode(self::arr($payload, 'additional_content'))),
                array_map(self::approvalRequest(...), self::arr($payload, 'tool_approval_requests')),
            ),
            self::TYPE_TOOL_RESULT => new ToolResultMessage(
                array_map(self::toolResult(...), self::arr($payload, 'tool_results')),
                array_map(self::approvalResponse(...), self::arr($payload, 'tool_approval_responses')),
            ),
            default => throw UnmappableContent::unknownMessageType($type),
        };
    }

    /**
     * What the provider returned, kept for replay, can carry no cache mark.
     *
     * A cache mark is the caller's decision. `content_blocks`,
     * `thinking_blocks` and `provider_tool_results` are the provider's reply,
     * replayed as stored, so a mark in them would be a breakpoint the caller
     * never placed, on every later turn. Removed when a turn is stored, and
     * again when one is read, so rows stored before this rule are read the
     * same way.
     *
     * Only the marks core would send: each block's own `cache_control`, that
     * of each block in its `content` list, and every one inside tool output,
     * which is a block whose type ends in `_tool_result`, in `content_blocks`
     * or `provider_tool_results` alike. The key in any ASCII case is a mark.
     * Nothing else changes, byte for byte: a tool's `input` is replayed
     * exactly as the call ran, a thinking block keeps the signature its
     * provider made over it, and an object left with no keys is still an
     * object, as core sends it.
     *
     * @return array<array-key, mixed>
     */
    private static function withoutReplayedMarks(mixed $additionalContent): array
    {
        $additionalContent = is_array($additionalContent) ? $additionalContent : [];
        foreach (['content_blocks', 'thinking_blocks'] as $key) {
            if (is_array($additionalContent[$key] ?? null)) {
                $additionalContent[$key] = array_map(self::withoutBlockMark(...), $additionalContent[$key]);
            }
        }
        if (is_array($additionalContent['provider_tool_results'] ?? null)) {
            $additionalContent['provider_tool_results'] = array_map(self::withoutBlockMark(...), $additionalContent['provider_tool_results']);
        }

        return $additionalContent;
    }

    /**
     * A replayed block without its own mark, and each block in its `content`
     * list without its own (a result's blocks, whatever the result's type is
     * called); a block whose type ends in `_tool_result` without any mark at
     * all. A tool call's `input` is never read.
     */
    private static function withoutBlockMark(mixed $block): mixed
    {
        if (! is_array($block)) {
            return $block;
        }
        $type = $block['type'] ?? null;
        if (is_string($type) && str_ends_with($type, '_tool_result')) {
            return self::withoutMarks($block);
        }
        $block = self::withoutOwnMark($block);
        if (is_array($block['content'] ?? null) && array_is_list($block['content'])) {
            $block['content'] = array_map(
                static fn (mixed $inner): mixed => is_array($inner) || $inner instanceof stdClass ? self::withoutOwnMark($inner) : $inner,
                $block['content'],
            );
        }

        return $block;
    }

    /**
     * Whether `$key` is the mark key in any ASCII case (`Cache_Control` too):
     * a decoder that matches keys without regard to case reads any of them as
     * the mark, so each is removed where the mark is, as core removes it. A-Z
     * alone is folded; a key holding anything else is data.
     */
    private static function isMarkKey(int|string $key): bool
    {
        return is_string($key) && strlen($key) === 13 && strtr($key, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz') === 'cache_control';
    }

    /**
     * `$value` without its own mark keys; an object stays an object, and a
     * map whose only key was a mark is still sent as `{}`.
     *
     * @param  array<array-key, mixed>|stdClass  $value
     * @return array<array-key, mixed>|stdClass
     */
    private static function withoutOwnMark(array|stdClass $value): array|stdClass
    {
        if ($value instanceof stdClass) {
            $kept = new stdClass;
            foreach (get_object_vars($value) as $key => $child) {
                if (! self::isMarkKey($key)) {
                    $kept->{$key} = $child;
                }
            }

            return $kept;
        }
        $removed = false;
        foreach (array_keys($value) as $key) {
            if (self::isMarkKey($key)) {
                unset($value[$key]);
                $removed = true;
            }
        }

        return $removed && $value === [] ? new stdClass : $value;
    }

    /**
     * Tool output, every mark at any depth removed. An object stays an
     * object, as core keeps it: a map that loses its last key, or is left
     * keyed 0 to n, is still sent as `{...}`, never as a list.
     *
     * An object that holds itself is refused, as storing it would be.
     *
     * @param  array<array-key, mixed>|stdClass  $value
     * @param  array<int, true>  $open  the objects being walked, by id
     * @return array<array-key, mixed>|stdClass
     */
    private static function withoutMarks(array|stdClass $value, array $open = []): array|stdClass
    {
        $isObject = $value instanceof stdClass;
        if ($isObject) {
            if (isset($open[spl_object_id($value)])) {
                throw UnmappableContent::unstorableObject(stdClass::class);
            }
            $open[spl_object_id($value)] = true;
        }
        $items = $isObject ? get_object_vars($value) : $value;
        $wasList = ! $isObject && array_is_list($items);
        foreach (array_keys($items) as $key) {
            if (self::isMarkKey($key)) {
                unset($items[$key]);
            }
        }
        foreach ($items as $key => $child) {
            if (is_array($child) || $child instanceof stdClass) {
                $items[$key] = self::withoutMarks($child, $open);
            }
        }

        return $isObject || (! $wasList && array_is_list($items)) ? (object) $items : $items;
    }

    /**
     * The parts the caller actually supplied, without the one Prism adds.
     *
     * `UserMessage::__construct` appends `new Text($content)` to
     * `additionalContent` on every instantiation. Storing that copy and passing
     * it back would make the constructor append a SECOND one, and `text()`
     * concatenates parts — so a message's text would double on every
     * save/load cycle, compounding silently for as long as the thread lives.
     *
     * The appended part is always last, so dropping one trailing Text that
     * matches the content restores exactly what was passed in.
     *
     * @return array<int, Text|Media>
     */
    private static function authoredParts(UserMessage $message): array
    {
        $parts = $message->additionalContent;

        $lastKey = array_key_last($parts);

        if ($lastKey !== null) {
            $last = $parts[$lastKey];

            if ($last instanceof Text && $last->text === $message->content) {
                unset($parts[$lastKey]);
            }
        }

        return array_values($parts);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private static function arr(array $payload, string $key): array
    {
        $value = $payload[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function toolCall(array $data): ToolCall
    {
        /** @var string|array<mixed> $arguments */
        $arguments = $data['arguments'] ?? [];

        return new ToolCall(
            id: (string) ($data['id'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            arguments: $arguments,
            resultId: isset($data['result_id']) ? (string) $data['result_id'] : null,
            reasoningId: isset($data['reasoning_id']) ? (string) $data['reasoning_id'] : null,
            reasoningSummary: is_array($data['reasoning_summary'] ?? null) ? $data['reasoning_summary'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function toolResult(array $data): ToolResult
    {
        /** @var array<mixed> $args */
        $args = is_array($data['args'] ?? null) ? $data['args'] : [];

        /** @var int|float|string|array<mixed>|null $result */
        $result = $data['result'] ?? null;

        return new ToolResult(
            toolCallId: (string) ($data['tool_call_id'] ?? ''),
            toolName: (string) ($data['tool_name'] ?? ''),
            args: $args,
            result: $result,
            toolCallResultId: isset($data['tool_call_result_id']) ? (string) $data['tool_call_result_id'] : null,
            artifacts: array_map(self::artifact(...), is_array($data['artifacts'] ?? null) ? $data['artifacts'] : []),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function artifact(array $data): Artifact
    {
        return new Artifact(
            data: (string) ($data['data'] ?? ''),
            mimeType: (string) ($data['mime_type'] ?? ''),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            id: isset($data['id']) ? (string) $data['id'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function approvalRequest(array $data): ToolApprovalRequest
    {
        // fromArray() keeps core's marker. Without it, core expires an
        // approval whose call could have been stored unparsed by an earlier
        // version, so the tool could never run after a resume.
        return ToolApprovalRequest::fromArray([
            ...$data,
            'approval_id' => (string) ($data['approval_id'] ?? ''),
            'tool_call_id' => (string) ($data['tool_call_id'] ?? ''),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function approvalResponse(array $data): ToolApprovalResponse
    {
        return new ToolApprovalResponse(
            approvalId: (string) ($data['approval_id'] ?? ''),
            approved: (bool) ($data['approved'] ?? false),
            reason: isset($data['reason']) ? (string) $data['reason'] : null,
        );
    }
}
