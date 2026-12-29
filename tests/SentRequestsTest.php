<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;
use Tests\Support\SentRequests;

// The reader of sent requests, on requests written here by hand. Core leaves
// the item id of a call out only when the call has none of the provider's
// own. Every other call without one is a problem.

/**
 * What the reader says about one request holding the call `call_1` and its output.
 *
 * @param  array<string, mixed>  $item  what the sent call carries beside its call id
 * @param  array<string, mixed>|null  $stored  the id and result_id of the stored call; null when none is stored
 * @param  string|null  $given  the item id the provider gave the call in its answer; null when it gave no such call
 * @return list<string>
 */
function sentCallProblems(array $item, ?array $stored, ?string $given = null, bool $streamed = false): array
{
    if ($stored !== null) {
        $thread = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->thread()->getKey();
        foreach ([
            'assistant' => ['content' => '', 'additional_content' => [], 'tool_calls' => [['name' => 'weather', 'arguments' => ['city' => 'Paris'], ...$stored]]],
            'tool_result' => ['tool_results' => [['tool_call_id' => $stored['id'], 'tool_name' => 'weather', 'args' => ['city' => 'Paris'],
                'result' => 'Sunny', 'tool_call_result_id' => $stored['result_id']]]],
        ] as $type => $payload) {
            DB::table('harness_thread_messages')->insert(['thread_id' => $thread, 'position' => $type === 'assistant' ? 1 : 2, 'type' => $type,
                'payload' => json_encode($payload), 'created_at' => now(), 'updated_at' => now()]);
        }
    }
    $output = $given === null ? [] : [['type' => 'function_call', 'id' => $given, 'call_id' => 'call_1', 'name' => 'weather', 'arguments' => '{"city":"Paris"}']];
    Http::fake(['*' => Http::response($streamed
        ? 'data: '.json_encode(['type' => 'response.output_item.done', 'item' => $output[0]])."\n\ndata: [DONE]\n\n"
        : ['id' => 'resp_1', 'output' => $output])]);
    Http::post('https://provider.test/v1/responses', ['input' => [
        ['type' => 'function_call', 'call_id' => 'call_1', 'name' => 'weather', 'arguments' => '{"city":"Paris"}', ...$item],
        ['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'Sunny'],
    ]]);

    return SentRequests::since();
}

beforeEach(fn () => config()->set('prism-harness.agent.provider', 'anthropic'));

it('accepts a call sent without an item id when it has none of the provider\'s own', function (array $stored): void {
    expect(sentCallProblems([], $stored))->toBe([]);
})->with([
    'the call id is its id' => [['id' => 'call_1', 'result_id' => 'call_1']],
    'stored without a call id of its own' => [['id' => 'call_1', 'result_id' => null]],
    'an id core made up' => [['id' => 'openai_1', 'result_id' => 'call_1']],
]);

it('accepts a call sent with its item id', function (): void {
    expect(sentCallProblems(['id' => 'fc_1'], ['id' => 'fc_1', 'result_id' => 'call_1'], 'fc_1'))->toBe([]);
});

it('reports a call sent without the item id the provider gave it', function (?array $stored, ?string $given, bool $streamed): void {
    expect(sentCallProblems([], $stored, $given, $streamed))->toBe(['request 0: a call item with no id at 0']);
})->with([
    'the stored call has it' => [['id' => 'fc_1', 'result_id' => 'call_1'], null, false],
    'the stored call lost it' => [['id' => 'call_1', 'result_id' => 'call_1'], 'fc_1', false],
    'the stored call lost it, streamed' => [['id' => 'call_1', 'result_id' => 'call_1'], 'fc_1', true],
    'no such call is stored' => [null, null, false],
]);

it('reports an empty item id, also on a call that has none of its own', function (?string $id): void {
    expect(sentCallProblems(['id' => $id], ['id' => 'call_1', 'result_id' => 'call_1']))->toBe(['request 0: a call item with no id at 0']);
})->with(['empty' => [''], 'null' => [null]]);

it('reads a replay by the calls it holds', function (string $id): void {
    $messages = [
        new AssistantMessage('', [new ToolCall($id, 'weather', ['city' => 'Paris'], 'call_1')]),
        new ToolResultMessage([new ToolResult($id, 'weather', ['city' => 'Paris'], 'Sunny', 'call_1')]),
    ];

    expect(array_values(array_filter(SentRequests::ofReplay($messages), fn (string $problem): bool => str_starts_with($problem, 'openai responses'))))->toBe([]);
})->with(['the provider\'s own id' => ['fc_1'], 'none of its own' => ['call_1']]);
