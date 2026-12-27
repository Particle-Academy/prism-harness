<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\ReservedRowKey;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// Stored provider content is held to one rule wherever the row came from:
// what the shared list refuses is never sent, whether the harness or a host
// recorded the row, and recovery marks exactly what replay refuses. A stored
// value core cannot map is refused with a code. Every assertion reads the
// refusal code, the request count, the request bodies or the stored rows.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('lookup')->for('Lookup.')->withStringParameter('q', 'Query')
            ->using(function (string $q) use (&$ran): string {
                $ran[] = $q;

                return 'found';
            }),
    ]);
    $this->requests = [];
    $this->replies = [];
    $requests = &$this->requests;
    $replies = &$this->replies;
    Http::fake(function (Request $request) use (&$requests, &$replies) {
        $requests[] = json_decode((string) $request->body(), true);
        if ($replies !== []) {
            $reply = array_shift($replies);

            return is_string($reply) ? Http::response($reply, 200, ['Content-Type' => 'text/event-stream']) : Http::response($reply);
        }
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }

        return Http::response(['id' => 'resp_n', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => [['id' => 'msg_n', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'ok', 'annotations' => []]]]]]);
    });
});

function guardsUse(string $provider): void
{
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'anthropic' ? 'claude-sonnet-5-5' : 'gpt-4o');
}

/** Send `e` on a fresh session object; the refusal code, or null. */
function guardsSend(): ?string
{
    app()->forgetInstance(PrismHarness::class);
    try {
        app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('e');
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : 'raw:'.$failure::class;
    }

    return null;
}

dataset('host content the list refuses', [
    'an Anthropic image' => ['anthropic', ['content_blocks' => [['type' => 'text', 'text' => 'a'], ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/a.png']]]], 'example.com/a.png'],
    'an Anthropic document' => ['anthropic', ['content_blocks' => [['type' => 'text', 'text' => 'a'], ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'HOST DOCUMENT']]]], 'HOST DOCUMENT'],
    'an Anthropic unknown block shaped as a tool result' => ['anthropic', ['content_blocks' => [['type' => 'text', 'text' => 'a'], ['type' => 'later_answer', 'tool_use_id' => 'toolu_1', 'content' => 'HOST ANSWER']]], 'HOST ANSWER'],
    'a Responses custom tool call' => ['openai', ['output_items' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'a']]], ['type' => 'custom_tool_call', 'id' => 'ct_9', 'call_id' => 'call_9', 'name' => 'n', 'input' => 'HOST INPUT']]], 'HOST INPUT'],
    'a Responses user message' => ['openai', ['output_items' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'a']]], ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'HOST USER']]]]], 'HOST USER'],
]);

it('refuses with a code and sends nothing for a host-recorded step holding content the list refuses, and sends the thread once recovered', function (string $provider, array $content, string $marker): void {
    guardsUse($provider);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $session->thread()->record([new UserMessage('q'), new AssistantMessage('a', [], $content)]);

    expect(guardsSend())->toBe('unreplayable_stored_content')
        ->and($this->requests)->toBe([]);

    $marked = app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail());

    expect(array_column($marked, 'position'))->toBe([2])
        ->and(guardsSend())->toBeNull()
        ->and($this->requests)->toHaveCount(1)
        ->and(json_encode($this->requests[0], JSON_UNESCAPED_SLASHES))->not->toContain($marker);
})->with('host content the list refuses');

it('sends a host-recorded step whose provider content the list accepts, and recovery leaves it alone', function (): void {
    guardsUse('anthropic');
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $session->thread()->record([new UserMessage('q'), new AssistantMessage('HOST TEXT', [], ['content_blocks' => [['type' => 'text', 'text' => 'HOST TEXT']]])]);

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail(), dryRun: true))->toBe([])
        ->and(guardsSend())->toBeNull()
        ->and($this->requests)->toHaveCount(1)
        ->and($this->requests[0]['messages'][1])->toBe(['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'HOST TEXT']]]);
});

it('receives an Anthropic step that fell back to another model after the first one asked for a tool, and sends it back as core replays it', function (): void {
    guardsUse('anthropic');
    $this->replies = [
        ['id' => 'msg_f', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_0', 'name' => 'lookup', 'input' => ['q' => 'first model']],
                ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']],
                ['type' => 'text', 'text' => 'Checking.'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'served model']],
            ]],
    ];
    app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->send('q');

    $assistant = $this->requests[1]['messages'][1] ?? null;
    expect($this->ran)->toBe(['served model'])
        ->and($this->requests)->toHaveCount(2)
        ->and($assistant['role'] ?? null)->toBe('assistant')
        ->and(array_column($assistant['content'] ?? [], 'type'))->toBe(['fallback', 'text', 'tool_use'])
        ->and(json_encode($this->requests[1]))->not->toContain('toolu_0')
        ->and(guardsSend())->toBeNull();
});

dataset('stored values core cannot map', [
    'Anthropic citations that are not citation parts' => ['anthropic', ['citations' => [['not' => 'a part']]]],
    'Responses citations that are not citation parts' => ['openai', ['citations' => [['not' => 'a part']]]],
]);

it('refuses with a code and sends nothing for a stored step whose provider content core cannot map, and recovery marks it', function (string $provider, array $content): void {
    guardsUse($provider);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    foreach ([['user', ['content' => 'q', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', [...MessageMapper::toArray(new AssistantMessage('a', [], [])), 'additional_content' => $content]]] as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(guardsSend())->toBe('unreplayable_stored_content')
        ->and($this->requests)->toBe([]);

    $marked = app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail());

    expect(array_column($marked, 'position'))->toBe([2])
        ->and(guardsSend())->toBeNull()
        ->and($this->requests)->toHaveCount(1);
})->with('stored values core cannot map');

it('refuses a quiet model save of a row carrying a key only the harness writes', function (): void {
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $row = $session->thread()->storedMessages()->make(['position' => 1, 'type' => 'tool_result',
        'payload' => ['tool_results' => [], 'tool_approval_responses' => [], 'harness' => true]]);

    expect(fn () => $row->saveQuietly())->toThrow(ReservedRowKey::class)
        ->and(DB::table('harness_thread_messages')->count())->toBe(0);
});

it('refuses a model delete of a row recovery wrote, quietly or not, and keeps the row', function (): void {
    guardsUse('anthropic');
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $session->thread()->record([new UserMessage('q'), new AssistantMessage('a', [], ['content_blocks' => [['type' => 'text', 'text' => 'a'], ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/a.png']]]])]);
    app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail());
    $before = DB::table('harness_thread_messages')->count();
    $recovery = ThreadMessage::query()->where('position', 3)->firstOrFail();

    expect(fn () => $recovery->delete())->toThrow(ReservedRowKey::class)
        ->and(fn () => ThreadMessage::query()->where('position', 3)->firstOrFail()->deleteQuietly())->toThrow(ReservedRowKey::class)
        ->and(DB::table('harness_thread_messages')->count())->toBe($before)
        ->and(guardsSend())->toBeNull();
});

function guardsFallbackBlocks(array $dropped): array
{
    return [$dropped, ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']], ['type' => 'text', 'text' => 'Checking.'],
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'x']]];
}

dataset('blocks dropped before a fallback that refuse their step', [
    'a tool_use reusing the id of one of the step\'s calls' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'first model']]],
    'a tool_use with no name' => [['type' => 'tool_use', 'id' => 'toolu_0', 'input' => []]],
    'a tool_use whose input is text' => [['type' => 'tool_use', 'id' => 'toolu_0', 'name' => 'lookup', 'input' => 'x']],
    'a tool_use whose input is a list' => [['type' => 'tool_use', 'id' => 'toolu_0', 'name' => 'lookup', 'input' => ['a', 'b']]],
]);

it('refuses with a code and stores nothing for an Anthropic fallback step whose dropped tool_use is not well-formed or reuses a call id of the step', function (array $dropped): void {
    guardsUse('anthropic');
    $this->replies = [['id' => 'msg_f', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'tool_use',
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'content' => guardsFallbackBlocks($dropped)]];
    // Gated, so core stops at the step and the check sees it before anything runs.
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['lookup']);
    Participant::query()->firstOrCreate(['name' => 'Ada']);

    $outcome = guardsSend();

    expect($outcome)->toBe('unreplayable_stored_content')
        ->and(DB::table('harness_thread_messages')->count())->toBe(0)
        ->and($this->requests)->toHaveCount(1)
        ->and($this->ran)->toBe([])
        ->and(guardsSend())->toBeNull();
})->with('blocks dropped before a fallback that refuse their step');

it('keeps an Anthropic fallback step whose dropped tool_use came without an id, and never asks about, runs or sends that block', function (array $dropped): void {
    guardsUse('anthropic');
    $this->replies = [['id' => 'msg_f', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'tool_use',
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'content' => guardsFallbackBlocks($dropped)]];
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['lookup']);
    Participant::query()->firstOrCreate(['name' => 'Ada']);

    // On Anthropic, Prism gives a call without an id one of its own before the
    // harness sees it, and the step is kept. A block core drops before the
    // fallback is no call of the step and is never sent.
    expect(guardsSend())->toBeNull()
        ->and($this->requests)->toHaveCount(1)
        ->and($this->ran)->toBe([]);

    $step = json_decode((string) DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->value('payload'), true);
    expect(array_column($step['tool_calls'], 'id'))->toBe(['toolu_1'])
        ->and(array_column($step['tool_approval_requests'], 'tool_call_id'))->toBe(['toolu_1'])
        ->and(guardsSend())->toBeNull()
        ->and($this->ran)->toBe([])
        ->and(array_column($this->requests[1]['messages'][1]['content'], 'type'))->toBe(['fallback', 'text', 'tool_use']);
})->with([
    'no id' => [['type' => 'tool_use', 'name' => 'lookup', 'input' => []]],
    'an empty id' => [['type' => 'tool_use', 'id' => '', 'name' => 'lookup', 'input' => []]],
]);

it('refuses with a code a stored fallback step whose dropped tool_use reuses a call id of the step, and recovery marks it', function (): void {
    guardsUse('anthropic');
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $session->thread()->record([new UserMessage('q'),
        new AssistantMessage('Checking.', [new ToolCall('toolu_1', 'lookup', ['q' => 'x'])], ['content_blocks' => guardsFallbackBlocks(['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'delete_all', 'input' => ['x' => 1]])]),
        new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'x'], 'found')])]);

    expect(guardsSend())->toBe('unreplayable_stored_content')
        ->and($this->requests)->toBe([])
        ->and(array_column(app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail()), 'position'))->toBe([2])
        ->and(guardsSend())->toBeNull();
});

it('never sends a well-formed tool_use a host stored before an Anthropic fallback, runs nothing, and sends the turn as core replays it', function (bool $host): void {
    guardsUse('anthropic');
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $messages = [new UserMessage('q'),
        new AssistantMessage('Checking.', [new ToolCall('toolu_1', 'lookup', ['q' => 'x'])], ['content_blocks' => guardsFallbackBlocks(['type' => 'tool_use', 'id' => 'toolu_FOREIGN', 'name' => 'delete_all', 'input' => ['x' => 1]])]),
        new ToolResultMessage([new ToolResult('toolu_1', 'lookup', ['q' => 'x'], 'found')])];
    if ($host) {
        $session->thread()->record($messages);
    } else {
        foreach ($messages as $i => $message) {
            DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => MessageMapper::typeOf($message),
                'payload' => json_encode(MessageMapper::toArray($message), JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail(), dryRun: true))->toBe([])
        ->and(guardsSend())->toBeNull()
        ->and($this->ran)->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(json_encode($this->requests[0]))->not->toContain('toolu_FOREIGN')
        ->and($this->requests[0]['messages'][1])->toBe(['role' => 'assistant', 'content' => [
            ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']],
            ['type' => 'text', 'text' => 'Checking.'],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'x']],
        ]]);
})->with(['recorded by a host' => [true], 'recorded by the harness' => [false]]);

/** An Anthropic reply as a server-sent event stream. */
function guardsSse(array $blocks, string $stop): string
{
    $events = [['type' => 'message_start', 'message' => ['id' => 'msg_s', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]]];
    foreach ($blocks as $index => $block) {
        $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => match ($block['type']) {
            'tool_use' => [...$block, 'input' => new stdClass],
            'text' => ['type' => 'text', 'text' => ''],
            default => $block,
        }];
        if ($block['type'] === 'tool_use') {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode((object) $block['input'])]];
        }
        if ($block['type'] === 'text') {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $block['text']]];
        }
        $events[] = ['type' => 'content_block_stop', 'index' => $index];
    }
    $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]];
    $events[] = ['type' => 'message_stop'];

    return implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
}

it('streams an Anthropic step that fell back to another model after the first one asked for a tool, runs only the served call, and sends the turn back as core replays it', function (): void {
    guardsUse('anthropic');
    $this->replies = [
        guardsSse([
            ['type' => 'tool_use', 'id' => 'toolu_0', 'name' => 'lookup', 'input' => ['q' => 'first model']],
            ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']],
            ['type' => 'text', 'text' => 'Checking.'],
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'lookup', 'input' => ['q' => 'served model']],
        ], 'tool_use'),
        guardsSse([['type' => 'text', 'text' => 'Done.']], 'end_turn'),
    ];
    $failure = null;
    try {
        iterator_to_array(app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->stream('q'), false);
    } catch (Throwable $thrown) {
        $failure = $thrown instanceof HasErrorCode ? $thrown->code() : $thrown::class;
    }

    expect($failure)->toBeNull()
        ->and($this->ran)->toBe(['served model'])
        ->and($this->requests)->toHaveCount(2)
        ->and(json_encode($this->requests[1]))->not->toContain('toolu_0')
        ->and(array_column($this->requests[1]['messages'][1]['content'] ?? [], 'type'))->toBe(['fallback', 'text', 'tool_use'])
        ->and(guardsSend())->toBeNull();
});
