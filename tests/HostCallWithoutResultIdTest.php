<?php

declare(strict_types=1);

// A host-recorded call with no result id is sent with a call id on the wire:
// on OpenAI Responses its function_call and its function_call_output both
// carry the call's wire id as `call_id`, never null. Anthropic and Chat
// Completions pair by the call's id, and are sent as before. Output-only
// checks: the request body the provider received, entered through a session
// turn.

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\WireIds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

beforeEach(function (): void {
    Http::preventStrayRequests();
    foreach (['openai', 'anthropic', 'openrouter'] as $provider) {
        config()->set("prism.providers.{$provider}.api_key", 'sk-test');
    }
    config()->set('prism-harness.agent.modes.chat.tools', []);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class] as $class) {
        app()->forgetInstance($class);
    }
});

/**
 * Every request body, each answered with a closing text in the provider's shape.
 *
 * @param  list<array<array-key, mixed>>  $requests
 */
function noResultIdProvider(string $provider, array &$requests): void
{
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', match ($provider) {
        'openai' => 'gpt-4o',
        'anthropic' => 'claude-sonnet-5-5',
        default => 'router-model',
    });
    Http::fake(function (Request $request) use ($provider, &$requests) {
        $requests[] = json_decode((string) $request->body(), true);
        $n = count($requests);

        return Http::response(match ($provider) {
            'anthropic' => ['id' => 'm'.$n, 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => [['type' => 'text', 'text' => 'Done.']],
                'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
            'openai' => ['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
                'output' => [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]],
                'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]],
            default => ['id' => 'gen_'.$n, 'model' => 'router-model', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Done.'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        });
    });
}

function noResultIdSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** The host's step: calls with no result id, each answered; two of them share an id. */
function noResultIdRecord(): void
{
    noResultIdSession()->thread()->record([
        new UserMessage('Look these up.'),
        new AssistantMessage('', [new ToolCall('h1', 'lookup', ['q' => 'a']), new ToolCall('h2', 'lookup', ['q' => 'b']), new ToolCall('h2', 'lookup', ['q' => 'c'])]),
        new ToolResultMessage([
            new ToolResult('h1', 'lookup', ['q' => 'a'], 'A-OUT'),
            new ToolResult('h2', 'lookup', ['q' => 'b'], 'B-OUT'),
            new ToolResult('h2', 'lookup', ['q' => 'c'], 'C-OUT'),
        ]),
    ]);
}

it('sends a host call with no result id on Responses under its wire id as its call id, on the call and on its result', function (): void {
    $requests = [];
    noResultIdProvider('openai', $requests);
    noResultIdRecord();
    noResultIdSession()->send('And?');
    $input = end($requests)['input'];
    $calls = array_values(array_filter($input, fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));
    $outputs = array_values(array_filter($input, fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'));

    expect(array_map(fn (array $item): array => [$item['call_id'] ?? null, json_decode($item['arguments'], true)['q']], $calls))
        ->toBe([['h1', 'a'], ['h2', 'b'], ['h2_1', 'c']])
        ->and(array_map(fn (array $item): array => [$item['call_id'] ?? null, $item['output']], $outputs))
        ->toBe([['h1', 'A-OUT'], ['h2', 'B-OUT'], ['h2_1', 'C-OUT']]);
});

it('sends a host call with no result id on Anthropic paired by its wire id, as before', function (): void {
    $requests = [];
    noResultIdProvider('anthropic', $requests);
    noResultIdRecord();
    noResultIdSession()->send('And?');
    $uses = [];
    $results = [];
    foreach (end($requests)['messages'] as $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_use') {
                $uses[] = [$block['id'], $block['input']['q']];
            }
            if (($block['type'] ?? null) === 'tool_result') {
                $results[] = [$block['tool_use_id'], $block['content']];
            }
        }
    }

    expect($uses)->toBe([['h1', 'a'], ['h2', 'b'], ['h2_1', 'c']])
        ->and($results)->toBe([['h1', 'A-OUT'], ['h2', 'B-OUT'], ['h2_1', 'C-OUT']])
        ->and(json_encode(end($requests)))->not->toContain('"call_id"');
});

it('sends a host call with no result id on Chat Completions paired by its wire id, as before', function (): void {
    $requests = [];
    noResultIdProvider('openrouter', $requests);
    noResultIdRecord();
    noResultIdSession()->send('And?');
    $calls = [];
    $results = [];
    foreach (end($requests)['messages'] as $message) {
        foreach ($message['tool_calls'] ?? [] as $call) {
            $calls[] = [$call['id'], json_decode($call['function']['arguments'], true)['q']];
        }
        if (($message['role'] ?? null) === 'tool') {
            $results[] = [$message['tool_call_id'], $message['content']];
        }
    }

    expect($calls)->toBe([['h1', 'a'], ['h2', 'b'], ['h2_1', 'c']])
        ->and($results)->toBe([['h1', 'A-OUT'], ['h2', 'B-OUT'], ['h2_1', 'C-OUT']])
        ->and(json_encode(end($requests)))->not->toContain('"call_id"');
});

it('gives a call with no call id its wire id as one in the messages a provider is sent, and its result the same', function (): void {
    $sent = WireIds::sent([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('h1', 'lookup', ['q' => 'a']), new ToolCall('h1', 'lookup', ['q' => 'b'])]),
        new ToolResultMessage([new ToolResult('h1', 'lookup', ['q' => 'a'], 'A-OUT'), new ToolResult('h1', 'lookup', ['q' => 'b'], 'B-OUT')]),
    ]);

    expect(array_map(fn (ToolCall $call): array => [$call->id, $call->resultId], $sent[1]->toolCalls))->toBe([['h1', 'h1'], ['h1_1', 'h1_1']])
        ->and(array_map(fn (ToolResult $result): array => [$result->toolCallId, $result->toolCallResultId], $sent[2]->toolResults))
        ->toBe([['h1', 'h1'], ['h1_1', 'h1_1']]);
});
