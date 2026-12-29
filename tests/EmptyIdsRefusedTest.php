<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// An empty id (no characters, or only characters from the fixed set) is
// refused with invalid_tool_call_id wherever the harness judges a step: on a
// call, on a provider-run tool use and on its result, when a step is
// received and when a stored one is sent. So is a call without a visible name
// in a reply that came whole. Nothing of a refused turn runs or is stored.
// A received call without an id is no such call here: Prism gives it an id of
// its own before the harness judges the step.
// Every assertion reads the refusal code, the request bodies or the stored
// rows.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.tools', ['one']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('one')->for('One.')->withStringParameter('q', 'Query')->using(fn (string $q): string => 'found'),
    ]);
    $this->requests = [];
    $this->replies = [];
    $requests = &$this->requests;
    $replies = &$this->replies;
    Http::fake(function (Request $request) use (&$requests, &$replies) {
        $requests[] = json_decode((string) $request->body(), true);

        return Http::response(array_shift($replies) ?? emptyIdsReply([['type' => 'text', 'text' => 'Done.']], 'end_turn'));
    });
});

/** @param list<array<string, mixed>> $content */
function emptyIdsReply(array $content, string $stop): array
{
    return ['id' => 'msg_e', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
}

function emptyIdsSend(string $prompt = 'q'): ?string
{
    app()->forgetInstance(PrismHarness::class);
    try {
        app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->send($prompt);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : 'raw:'.$failure::class;
    }

    return null;
}

dataset('received steps with an empty id or name', [
    'a call with an empty name' => [[['type' => 'tool_use', 'id' => 'toolu_1', 'name' => '', 'input' => ['q' => 'x']]], 'tool_use', 'invalid_tool_call_id'],
    'a provider-run tool use with an empty id' => [[
        ['type' => 'server_tool_use', 'id' => '', 'name' => 'web_search', 'input' => ['query' => 'x']],
        ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
        ['type' => 'text', 'text' => 'Found.'],
    ], 'end_turn', 'invalid_tool_call_id'],
    'a provider-run tool result with an empty id' => [[
        ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
        ['type' => 'web_search_tool_result', 'tool_use_id' => ' ', 'content' => []],
        ['type' => 'text', 'text' => 'Found.'],
    ], 'end_turn', 'invalid_tool_call_id'],
]);

it('refuses a received step with an empty id or name with its code, and stores nothing', function (array $content, string $stop, string $code): void {
    $this->replies = [emptyIdsReply($content, $stop)];

    expect(emptyIdsSend())->toBe($code)
        ->and(DB::table('harness_thread_messages')->count())->toBe(0)
        ->and(emptyIdsSend('again'))->toBeNull();
})->with('received steps with an empty id or name');

it('runs a received call without an id once, under an id of its own, and the next turn is sent', function (string $id): void {
    $ran = 0;
    app(ToolRegistry::class)->register((new Tool)->as('one')->for('One.')->withStringParameter('q', 'Query')->using(function (string $q) use (&$ran): string {
        $ran++;

        return 'found';
    }));
    $this->replies = [emptyIdsReply([['type' => 'tool_use', 'id' => $id, 'name' => 'one', 'input' => ['q' => 'x']]], 'tool_use')];

    // "On Anthropic and on the Chat Completions formats Prism gives such a call
    // an id of its own before the harness sees it, and the step is kept."
    expect(emptyIdsSend())->toBeNull()
        ->and($ran)->toBe(1)
        ->and($this->requests)->toHaveCount(2)
        ->and(DB::table('harness_thread_messages')->where('type', 'assistant')->count())->toBeGreaterThan(0);

    $called = [];
    $answered = [];
    foreach ($this->requests[1]['messages'] as $message) {
        $blocks = is_array($message['content']) ? $message['content'] : [];
        array_push($called, ...array_column($blocks, 'id'));
        array_push($answered, ...array_column($blocks, 'tool_use_id'));
    }
    expect($called)->toHaveCount(1)
        ->and(preg_match('/^[A-Za-z0-9_-]+$/', $called[0]))->toBe(1)
        ->and($answered)->toBe($called)
        ->and(emptyIdsSend('again'))->toBeNull()
        ->and($ran)->toBe(1);
})->with(['no characters' => [''], 'U+200B' => ["\u{200B}"]]);

it('runs no call of a received step in which another call has no visible name', function (string $name, bool $first): void {
    $ran = 0;
    app(ToolRegistry::class)->register((new Tool)->as('one')->for('One.')->withStringParameter('q', 'Query')->using(function (string $q) use (&$ran): string {
        $ran++;

        return 'found';
    }));
    $nameless = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => $name, 'input' => ['q' => 'x']];
    $named = ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'one', 'input' => ['q' => 'x']];
    $this->replies = [emptyIdsReply($first ? [$nameless, $named] : [$named, $nameless], 'tool_use')];

    expect(emptyIdsSend())->toBe('invalid_tool_call_id')
        ->and($ran)->toBe(0)
        ->and($this->requests)->toHaveCount(1)
        ->and(DB::table('harness_thread_messages')->count())->toBe(0);
})->with(['no characters' => [''], 'U+200B' => ["\u{200B}"]])->with(['before it' => [true], 'behind it' => [false]]);

dataset('stored provider-run blocks with an empty id', [
    'the tool use' => [[
        ['type' => 'server_tool_use', 'id' => '', 'name' => 'web_search', 'input' => ['query' => 'x']],
        ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
        ['type' => 'text', 'text' => 'Found.'],
    ]],
    'its result' => [[
        ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
        ['type' => 'web_search_tool_result', 'tool_use_id' => "\u{FEFF}", 'content' => []],
        ['type' => 'text', 'text' => 'Found.'],
    ]],
]);

it('refuses with invalid_tool_call_id and sends nothing for a stored step whose provider-run block has an empty id', function (array $blocks): void {
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $rows = [
        ['user', ['content' => 'q', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', ['content' => 'Found.', 'tool_calls' => [], 'additional_content' => ['content_blocks' => $blocks, 'stop_reason' => 'end_turn'], 'tool_approval_requests' => []]],
    ];
    foreach ($rows as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(emptyIdsSend('next'))->toBe('invalid_tool_call_id')
        ->and($this->requests)->toBe([]);
})->with('stored provider-run blocks with an empty id');

it('never leaves a session stuck on a stored step with an empty id: recovery marks it, and the next send is sent without it', function (array $payload): void {
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $rows = [
        ['user', ['content' => 'q', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', $payload],
    ];
    foreach ($rows as $i => [$type, $row]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($row, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(emptyIdsSend('next'))->toBe('invalid_tool_call_id')
        ->and(array_column(app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail()), 'position'))->toBe([2])
        ->and(emptyIdsSend('after'))->toBeNull()
        ->and($this->requests)->toHaveCount(1);
})->with([
    'a call' => [['content' => '', 'tool_calls' => [['id' => '', 'name' => 'one', 'arguments' => ['q' => 'x'], 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null]],
        'additional_content' => [], 'tool_approval_requests' => []]],
    'a provider-run tool result' => [['content' => 'Found.', 'tool_calls' => [], 'additional_content' => ['content_blocks' => [
        ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'x']],
        ['type' => 'web_search_tool_result', 'tool_use_id' => '', 'content' => []],
        ['type' => 'text', 'text' => 'Found.'],
    ], 'stop_reason' => 'end_turn'], 'tool_approval_requests' => []]],
]);
