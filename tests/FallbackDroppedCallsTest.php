<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// A step's calls are the tool_use blocks after the last Anthropic fallback in
// the step's raw stored blocks. A call whose only tool_use sits before it is
// dropped: never run, never stored as a call, never sent. A call with no
// tool_use in the raw blocks at all is refused with a code. Every assertion
// reads the refusal code, the calls that ran, the request bodies or the
// stored rows.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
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
        $reply = array_shift($replies) ?? ['id' => 'msg_d', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => 'Done.']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];

        return is_string($reply) ? Http::response($reply, 200, ['Content-Type' => 'text/event-stream']) : Http::response($reply);
    });
});

/** @param list<array<string, mixed>> $blocks */
function droppedSse(array $blocks, string $stop): string
{
    $events = [['type' => 'message_start', 'message' => ['id' => 'msg_f', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]]]];
    foreach ($blocks as $index => $block) {
        $events[] = ['type' => 'content_block_start', 'index' => $index, 'content_block' => match ($block['type']) {
            'tool_use' => [...$block, 'input' => new stdClass],
            'text' => ['type' => 'text', 'text' => ''],
            'thinking' => ['type' => 'thinking', 'thinking' => '', 'signature' => ''],
            default => $block,
        }];
        if ($block['type'] === 'tool_use') {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'input_json_delta', 'partial_json' => json_encode((object) $block['input'])]];
        }
        if ($block['type'] === 'text') {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'text_delta', 'text' => $block['text']]];
        }
        if ($block['type'] === 'thinking') {
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'thinking_delta', 'thinking' => $block['thinking']]];
            $events[] = ['type' => 'content_block_delta', 'index' => $index, 'delta' => ['type' => 'signature_delta', 'signature' => $block['signature']]];
        }
        $events[] = ['type' => 'content_block_stop', 'index' => $index];
    }
    $events[] = ['type' => 'message_delta', 'delta' => ['stop_reason' => $stop, 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]];
    $events[] = ['type' => 'message_stop'];

    return implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
}

/** @return list<array<string, mixed>> */
function droppedBlocks(): array
{
    return [
        ['type' => 'thinking', 'thinking' => 'hm', 'signature' => 'sig1'],
        ['type' => 'tool_use', 'id' => 'toolu_t1', 'name' => 'lookup', 'input' => ['q' => 't1']],
        ['type' => 'fallback', 'from' => ['model' => 'a'], 'to' => ['model' => 'b']],
        ['type' => 'text', 'text' => 'Checking.'],
        ['type' => 'tool_use', 'id' => 'toolu_t2', 'name' => 'lookup', 'input' => ['q' => 't2']],
    ];
}

function droppedTurn(bool $stream, string $prompt = 'q'): ?string
{
    app()->forgetInstance(PrismHarness::class);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    try {
        $stream ? iterator_to_array($session->stream($prompt), false) : $session->send($prompt);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : 'raw:'.$failure::class;
    }

    return null;
}

/** @return list<string> the stored assistant rows' call ids, in order */
function droppedStoredCalls(): array
{
    return DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->pluck('payload')
        ->flatMap(fn (string $payload): array => array_column(json_decode($payload, true)['tool_calls'] ?? [], 'id'))->values()->all();
}

it('runs only the call after the last fallback, once, stores only it as a call, and never sends the dropped one', function (bool $stream): void {
    $this->replies = [$stream ? droppedSse(droppedBlocks(), 'tool_use')
        : ['id' => 'msg_f', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => droppedBlocks(), 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]];
    if ($stream) {
        $this->replies[] = droppedSse([['type' => 'text', 'text' => 'Done.']], 'end_turn');
    }

    expect(droppedTurn($stream))->toBeNull()
        ->and($this->ran)->toBe(['t2'])
        ->and(droppedStoredCalls())->toBe(['toolu_t2'])
        ->and($this->requests)->toHaveCount(2)
        ->and(json_encode($this->requests[1]))->not->toContain('toolu_t1')
        ->and(droppedTurn(false, 'next'))->toBeNull()
        ->and(json_encode($this->requests[2]))->not->toContain('toolu_t1')
        ->and($this->ran)->toBe(['t2']);
})->with(['send' => false, 'stream' => true]);

it('runs nothing again for a step an earlier release stored with the dropped call among its calls, never sends that call, and the turn continues', function (): void {
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    // The rows the previous release wrote for a streamed fallback step.
    $rows = [
        ['user', ['content' => 'q', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', ['content' => 'Checking.', 'tool_calls' => [
            ['id' => 'toolu_t1', 'name' => 'lookup', 'arguments' => ['q' => 't1'], 'result_id' => null, 'reasoning_id' => 'evt_1', 'reasoning_summary' => null],
            ['id' => 'toolu_t2', 'name' => 'lookup', 'arguments' => ['q' => 't2'], 'result_id' => null, 'reasoning_id' => 'evt_1', 'reasoning_summary' => null],
        ], 'additional_content' => ['content_blocks' => droppedBlocks(), 'stop_reason' => 'tool_use', 'fallbacks' => [['from' => 'a', 'to' => 'b']]], 'tool_approval_requests' => []]],
        ['tool_result', ['tool_results' => [['tool_call_id' => 'toolu_t2', 'tool_name' => 'lookup', 'args' => ['q' => 't2'], 'result' => 'found', 'tool_call_result_id' => null, 'artifacts' => []]],
            'tool_approval_responses' => [], 'harness_answers_step' => ['position' => 2]]],
        ['assistant', ['content' => 'Done.', 'tool_calls' => [], 'additional_content' => ['content_blocks' => [['type' => 'text', 'text' => 'Done.']], 'stop_reason' => 'end_turn'], 'tool_approval_requests' => []]],
    ];
    foreach ($rows as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(droppedTurn(false, 'next'))->toBeNull()
        ->and($this->ran)->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(json_encode($this->requests[0]))->not->toContain('toolu_t1')
        ->and(json_encode($this->requests[0]))->toContain('toolu_t2')
        ->and(DB::table('harness_thread_messages')->count())->toBe(6);
});

it('refuses with a code and sends nothing for a stored Anthropic step holding a call with no tool_use in its raw blocks', function (): void {
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $blocks = [['type' => 'text', 'text' => 'Checking.'], ['type' => 'tool_use', 'id' => 'toolu_t2', 'name' => 'lookup', 'input' => ['q' => 't2']]];
    $rows = [
        ['user', ['content' => 'q', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', ['content' => 'Checking.', 'tool_calls' => [
            ['id' => 'toolu_x', 'name' => 'lookup', 'arguments' => ['q' => 'x'], 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null],
            ['id' => 'toolu_t2', 'name' => 'lookup', 'arguments' => ['q' => 't2'], 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null],
        ], 'additional_content' => ['content_blocks' => $blocks, 'stop_reason' => 'tool_use'], 'tool_approval_requests' => []]],
        ['tool_result', ['tool_results' => [
            ['tool_call_id' => 'toolu_x', 'tool_name' => 'lookup', 'args' => ['q' => 'x'], 'result' => 'found', 'tool_call_result_id' => null, 'artifacts' => []],
            ['tool_call_id' => 'toolu_t2', 'tool_name' => 'lookup', 'args' => ['q' => 't2'], 'result' => 'found', 'tool_call_result_id' => null, 'artifacts' => []],
        ], 'tool_approval_responses' => []]],
    ];
    foreach ($rows as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(droppedTurn(false, 'next'))->toBe('unreplayable_stored_content')
        ->and($this->requests)->toBe([])
        ->and($this->ran)->toBe([]);
});
