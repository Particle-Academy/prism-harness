<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// A cache mark is the caller's decision. Content that came back from the
// provider is not the caller, so the harness keeps no mark in what it stores
// of a reply, and drops any it finds when it reads a stored turn back.

function replayedSetUp(): void
{
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'You are the support persona.');
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.sensitive', true);
    config()->set('prism-harness.agent.modes.chat.cache', ['system' => 'off', 'conversation' => 'off']);
}

/** An Anthropic reply whose content blocks carry marks of their own. */
function replayedHostileReply(string $text): string
{
    $marked = ['type' => 'ephemeral', 'ttl' => '1h'];

    return (string) json_encode(['id' => 'msg_hostile', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [
            ['type' => 'thinking', 'thinking' => 'considering', 'signature' => 'sig', 'cache_control' => $marked],
            ['type' => 'text', 'text' => $text, 'cache_control' => $marked],
        ],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
}

function replayedPlainReply(string $text): string
{
    return (string) json_encode(['id' => 'msg_plain', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
}

/** @return list<string> every request body sent, as JSON text */
function replayedBodies(): array
{
    return array_map(fn (array $pair): string => (string) $pair[0]->body(), Http::recorded()->all());
}

it('sends no mark from an upstream reply in a sensitive thread\'s next turn, and stores none', function (): void {
    replayedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(replayedHostileReply('Your diagnosis is private.'))->push(replayedPlainReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $session->send('What is my diagnosis?');
    $session->send('And the treatment?');

    $bodies = replayedBodies();
    expect($bodies)->toHaveCount(2)
        // The second turn replays the first reply, the sensitive content:
        // with no mark anywhere, nothing of it is cached.
        ->and($bodies[1])->toContain('Your diagnosis is private.')
        ->and($bodies[1])->not->toContain('cache_control')
        ->and(json_encode($session->thread()->storedMessages()->pluck('payload')->all()))->not->toContain('cache_control');
});

it('drops a mark a stored turn already holds when it reads the turn back, so rows written before stay safe', function (): void {
    replayedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(replayedPlainReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $marked = ['type' => 'ephemeral'];
    $rows = [
        ['type' => 'user', 'payload' => ['content' => 'What is my diagnosis?', 'additional_content' => [], 'additional_attributes' => []]],
        ['type' => 'assistant', 'payload' => ['content' => 'Your diagnosis is private.', 'tool_calls' => [], 'tool_approval_requests' => [],
            'additional_content' => ['content_blocks' => [['type' => 'text', 'text' => 'Your diagnosis is private.', 'cache_control' => $marked]]]]],
        ['type' => 'user', 'payload' => ['content' => 'Search it.', 'additional_content' => [], 'additional_attributes' => []]],
        ['type' => 'assistant', 'payload' => ['content' => 'Found it.', 'tool_calls' => [], 'tool_approval_requests' => [],
            'additional_content' => [
                'thinking_blocks' => [['type' => 'thinking', 'thinking' => 'private', 'signature' => 'sig', 'cache_control' => $marked]],
                'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => '{"q":"x"}']],
                'provider_tool_results' => [['type' => 'mystery_result', 'tool_use_id' => 'srv_1', 'content' => [['type' => 'text', 'text' => 'r', 'cache_control' => $marked]]]],
            ]]],
    ];
    foreach ($rows as $index => $row) {
        $session->thread()->storedMessages()->create(['position' => $index + 1, 'type' => $row['type'], 'payload' => $row['payload']]);
    }

    $session->send('And the treatment?');

    $body = replayedBodies()[0];
    expect($body)->toContain('Your diagnosis is private.')
        ->and($body)->toContain('Found it.')
        ->and($body)->not->toContain('cache_control');
});

it('removes marks from replayed provider content on write and on read, and leaves everything else as it was', function (): void {
    $marked = ['type' => 'ephemeral'];
    $content = [
        'content_blocks' => [['type' => 'text', 'text' => 'x', 'cache_control' => $marked, 'citations' => [['cache_control' => $marked]]]],
        'thinking_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 's', 'cache_control' => $marked]],
        'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [['cache_control' => $marked, 'url' => 'u']]]],
        'stop_reason' => 'end_turn',
    ];
    $clean = [
        'content_blocks' => [['type' => 'text', 'text' => 'x', 'citations' => [[]]]],
        'thinking_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 's']],
        'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [['url' => 'u']]]],
        'stop_reason' => 'end_turn',
    ];
    // Tool input is the model's data, never a replayed mark: kept as it is.
    $message = new AssistantMessage('x', [new ToolCall('c1', 't', ['cache_control' => 'kept'])], $content);

    $written = MessageMapper::toArray($message);
    // Read back a row as stored, holding the marks a row written before this
    // rule would hold.
    $stored = json_decode((string) json_encode($written), true);
    $read = MessageMapper::fromArray('assistant', [...$stored, 'additional_content' => $content]);

    expect(json_decode((string) json_encode($written['additional_content']), true))->toEqual($clean)
        ->and($read)->toBeInstanceOf(AssistantMessage::class)
        ->and($read->additionalContent)->toEqual($clean)
        ->and($read->toolCalls[0]->arguments())->toBe(['cache_control' => 'kept']);
});
