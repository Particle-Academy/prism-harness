<?php

declare(strict_types=1);

use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Support\WireIds;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The shared wire-id vectors from `prism-parity` (harness-wire-ids-v1), byte
 * for byte, pinned by hash: what each request sends, and which it refuses.
 * Vendored from prism-parity 91ab26c,
 * tools/harness-wire-ids/wire-id-vectors.json. The `responses`, `mistral`
 * and `core` sections are core's (its own maps), not the harness's request
 * view; the `core` vectors of the whole-request contradiction check are also
 * run through the harness's view, which refuses them before core sees them.
 */
const WIRE_ID_VECTORS_SHA256 = '0fafe87014c7c8cf02a7b4dbccd1e3c54d82b612d954ee083b1e22603343d60c';

/**
 * The `core` vectors of the whole-request contradiction check: a call id
 * repeated in another step, or by replayed stored content that holds no call.
 */
const WIRE_ID_WHOLE_REQUEST = [
    'core-repeated-id-across-steps-contradiction-anthropic',
    'core-repeated-id-across-steps-contradiction-openai-chat',
    'core-stored-block-without-call-repeats-id-contradiction-later-step',
    'core-stored-block-without-call-repeats-id-contradiction-own-step',
    'core-stored-item-without-call-repeats-call-id-contradiction',
];

function wireIdVectors(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/wire-id-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * A vector's abstract messages as Prism messages; a user message is its
 * text, and an assistant message keeps its stored content_blocks and
 * output_items. A Responses call's result names it by its call id; a harness
 * result carries both. A result's tool name, arguments and call id are
 * carried when the vector gives them: no name is the empty name, no
 * arguments are none.
 *
 * @return list<Message>
 */
function wireIdMessages(array $messages): array
{
    $out = [];
    $calls = [];
    foreach ($messages as $message) {
        if ($message['role'] === 'user') {
            $out[] = new UserMessage($message['content']);

            continue;
        }
        if ($message['role'] === 'assistant') {
            $calls = array_map(static fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], $call['arguments'], $call['call_id'] ?? null), $message['tool_calls']);
            $out[] = new AssistantMessage('', $calls, array_intersect_key($message, ['content_blocks' => true, 'output_items' => true]));

            continue;
        }
        $out[] = new ToolResultMessage(array_map(static function (array $result) use ($calls): ToolResult {
            foreach ($calls as $call) {
                if ($call->resultId !== null && $call->resultId !== $call->id && $call->resultId === $result['id']) {
                    return new ToolResult($call->id, $result['name'] ?? '', $result['arguments'] ?? [], $result['content'], $call->resultId);
                }
            }

            return new ToolResult($result['id'], $result['name'] ?? '', $result['arguments'] ?? [], $result['content'], $result['call_id'] ?? null);
        }, $message['results']));
    }

    return $out;
}

/** The messages as a vector's `expected.sent` writes them. */
function wireIdSent(array $messages): array
{
    $sent = [];
    foreach ($messages as $message) {
        if ($message instanceof AssistantMessage) {
            $row = ['role' => 'assistant', 'tool_calls' => array_map(static fn (ToolCall $call): array => ['id' => $call->id, ...($call->resultId === null ? [] : ['call_id' => $call->resultId])], $message->toolCalls)];
            if (isset($message->additionalContent['content_blocks'])) {
                $row['content_blocks'] = array_map(static fn (array $block): array => ['id' => $block['id']], $message->additionalContent['content_blocks']);
            }
            $sent[] = $row;

            continue;
        }
        if ($message instanceof ToolResultMessage) {
            $sent[] = ['role' => 'tool_results', 'results' => array_map(static fn (ToolResult $result): array => [
                'id' => $result->toolCallId, ...($result->toolCallResultId === null ? [] : ['call_id' => $result->toolCallResultId]), 'content' => $result->result,
            ], $message->toolResults)];
        }
    }

    return $sent;
}

it('reads the vectors pinned to the parity commit, byte for byte', function (): void {
    expect(hash_file('sha256', __DIR__.'/../Fixtures/wire-id-vectors.json'))->toBe(WIRE_ID_VECTORS_SHA256)
        ->and(wireIdVectors()['format'])->toBe('harness-wire-ids-v1');
});

it('is every vector, not a subset someone trimmed to green', function (): void {
    expect(wireIdVectors()['vectors'])->toHaveCount(21);
});

it('sends or refuses each request as the vector records', function (array $vector): void {
    $messages = wireIdMessages($vector['messages']);
    if (isset($vector['expected']['refused'])) {
        $refused = null;
        try {
            WireIds::messages($messages);
        } catch (DuplicateToolCallId $e) {
            $refused = $e;
        }
        expect($refused?->code())->toBe($vector['expected']['refused'])
            ->and($refused?->getMessage())->toBe('A tool result in this request cannot be paired with exactly one call, so the request was not sent.');

        return;
    }

    expect(wireIdSent(WireIds::messages($messages)))->toBe($vector['expected']['sent']);
})->with(fn (): array => array_combine(
    array_column(wireIdVectors()['vectors'], 'id'),
    array_map(static fn (array $vector): array => [$vector], wireIdVectors()['vectors']),
));

it('refuses, in the request view, a core vector whose result contradicts a call or stored item whose id repeats in the request', function (array $vector): void {
    $messages = wireIdMessages($vector['messages']);
    $refused = null;
    try {
        WireIds::messages($messages);
    } catch (DuplicateToolCallId $e) {
        $refused = $e;
    }

    expect($vector['expected'])->toBe(['refused' => 'duplicate_tool_call_id'])
        ->and($refused?->code())->toBe($vector['expected']['refused']);
})->with(function (): array {
    $vectors = array_values(array_filter(wireIdVectors()['core']['vectors'], static fn (array $vector): bool => in_array($vector['id'], WIRE_ID_WHOLE_REQUEST, true)));
    expect(array_column($vectors, 'id'))->toBe(WIRE_ID_WHOLE_REQUEST);

    return array_combine(array_column($vectors, 'id'), array_map(static fn (array $vector): array => [$vector], $vectors));
});

it('returns a message nothing renames as the same object', function (): void {
    $messages = wireIdMessages(wireIdVectors()['vectors'][1]['messages']);
    $sent = WireIds::messages($messages);

    expect($sent[0])->toBe($messages[0])
        ->and($sent[1])->toBe($messages[1])
        ->and($sent[2])->not->toBe($messages[2]);
});

it('keeps a renamed message\'s provider options and cache hint', function (): void {
    $first = new AssistantMessage('', [new ToolCall('c1', 'weather', ['city' => 'Paris'])]);
    $second = (new AssistantMessage('', [new ToolCall('c1', 'weather', ['city' => 'Rome'])]))->withProviderOptions(['cacheType' => 'ephemeral']);
    $second->withCacheHint(CacheStability::Stable, '1h');

    $sent = WireIds::messages([$first, $second])[1];

    expect($sent)->toBeInstanceOf(AssistantMessage::class)
        ->and($sent->toolCalls[0]->id)->toBe('c1_1')
        ->and($sent->providerOptions())->toBe(['cacheType' => 'ephemeral'])
        ->and([$sent->cacheStability(), $sent->cacheTtl()])->toBe([$second->cacheStability(), $second->cacheTtl()]);
});
