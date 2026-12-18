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
                'tool_results' => array_values(array_map(self::storableToolResult(...), $message->toolResults)),
                'tool_approval_responses' => array_values(array_map(
                    fn (ToolApprovalResponse $r): array => $r->toArray(),
                    $message->toolApprovalResponses,
                )),
            ],
            default => throw UnmappableContent::unknownMessageType($message::class),
        };
    }

    /**
     * A tool result as stored, its artifacts' metadata as their plain copy
     * ({@see JsonCarried}). Metadata JSON would write as something else (a
     * closure, an enum, a private property as `{}`) is refused with the code,
     * so nothing of the write happens; a tool the harness wraps has already
     * been made the tool failing before it reaches here.
     *
     * @return array<string, mixed>
     */
    private static function storableToolResult(ToolResult $result): array
    {
        $artifacts = JsonCarried::artifacts($result->artifacts);
        if ($artifacts === null) {
            throw UnmappableContent::unserialisableValue();
        }

        return [...$result->toArray(), 'artifacts' => array_map(static fn (Artifact $artifact): array => $artifact->toArray(), $artifacts)];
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
            self::storableAdditionalContent($message->additionalContent),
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
                self::storedAdditionalContent(self::arr($payload, 'additional_content')),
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
     * An assistant turn's additional content, encoded for storage. Its
     * `citations` and `provider_tool_calls` are read back exactly as
     * {@see self::storedAdditionalContent()} will read them, so a list that
     * names anything its position cannot hold is refused now, before anything
     * is written, not on a later read.
     *
     * @param  array<array-key, mixed>  $content
     */
    private static function storableAdditionalContent(array $content): mixed
    {
        $encoded = ValueObjectMapper::encode($content);
        if (is_array($encoded)) {
            // Each is a list core builds, and an object keyed 0, 1, ... in
            // order there is that list, stored as one. What core cannot read
            // there is refused, so no later call replays it: core indexes
            // `citations` as a list, and iterates `provider_tool_calls`,
            // which it builds keyed from 1 after a reasoning item itself.
            foreach (['citations' => 'a list', 'provider_tool_calls' => 'an array'] as $key => $required) {
                $value = $encoded[$key] ?? null;
                if ($value instanceof stdClass && array_is_list(get_object_vars($value))) {
                    $encoded[$key] = $value = get_object_vars($value);
                }
                $readable = $key === 'citations' ? is_array($value) && array_is_list($value) : is_array($value) || $value instanceof stdClass;
                if ($value !== null && ! $readable) {
                    throw UnmappableContent::unreadableShape($key, $required);
                }
            }
            self::storedAdditionalContent($encoded);
        }

        return $encoded;
    }

    /**
     * An assistant turn's additional content, read back. The harness stores
     * value objects at two positions, each a list core builds from a reply:
     * `citations` (citation parts) and `provider_tool_calls` (the provider's
     * own tool calls); each element is rebuilt there. Every other key is the
     * provider's own content, returned as data however its maps are keyed.
     *
     * @param  array<array-key, mixed>  $content
     * @return array<array-key, mixed>
     */
    private static function storedAdditionalContent(array $content): array
    {
        if (is_array($content['citations'] ?? null) && array_is_list($content['citations'])) {
            $content['citations'] = array_map(ValueObjectMapper::decodeCitationPart(...), $content['citations']);
        }
        if (is_array($content['provider_tool_calls'] ?? null) && array_is_list($content['provider_tool_calls'])) {
            $content['provider_tool_calls'] = array_map(ValueObjectMapper::decodeProviderToolCall(...), $content['provider_tool_calls']);
        }

        return $content;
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
