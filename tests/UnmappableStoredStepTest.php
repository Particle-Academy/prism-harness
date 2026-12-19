<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Tests\Fixtures\Participant;

// A stored step whose arguments are not JSON is read back with empty
// arguments, so core writes it into a Responses request paired with its
// result, and recovery leaves it alone.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', []);
    $this->requests = [];
    $requests = &$this->requests;
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = json_decode((string) $request->body(), true);

        return Http::response(['id' => 'resp_n', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => [['id' => 'msg_n', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]]]);
    });
});

it('sends a stored step whose arguments are not JSON with empty arguments, paired with its result, and recovery leaves it alone', function (): void {
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $rows = [
        ['user', ['content' => 'Weather?', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', ['content' => '', 'tool_calls' => [['id' => 'fc_1', 'name' => 'weather', 'arguments' => '{"city": ', 'result_id' => 'call_1', 'reasoning_id' => null, 'reasoning_summary' => null]],
            'additional_content' => [], 'tool_approval_requests' => []]],
        ['tool_result', ['tool_results' => [['tool_call_id' => 'fc_1', 'tool_name' => 'weather', 'args' => [], 'result' => 'Sunny', 'tool_call_result_id' => 'call_1', 'artifacts' => []]], 'tool_approval_responses' => []]],
    ];
    foreach ($rows as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->forgetInstance(PrismHarness::class);

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail(), dryRun: true))->toBe([]);

    $outcome = 'sent';
    try {
        app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('Again?');
    } catch (Throwable $failure) {
        $outcome = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }
    $wire = array_values(array_filter($this->requests[0]['input'] ?? [], fn (array $item): bool => in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true)));

    expect($outcome)->toBe('sent')
        ->and(array_map(fn (array $item): string => $item['type'].':'.$item['call_id'].':'.($item['arguments'] ?? $item['output']), $wire))
        ->toBe(['function_call:call_1:{}', 'function_call_output:call_1:Sunny']);
});
