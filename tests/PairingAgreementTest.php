<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// The harness accepts a stored OpenAI step only where core pairs its call
// and result the same way: on each shape below, a step recovery would mark
// is never sent, and a step it would leave is sent with its result paired
// to its call.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    $this->ran = 0;
    $this->requests = [];
    $ran = &$this->ran;
    $requests = &$this->requests;
    app(ToolRegistry::class)->registerMany([(new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran++;

            return 'Sunny';
        })]);
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = json_decode((string) $request->body(), true);

        return Http::response(['id' => 'resp_n', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => [['id' => 'msg_n', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]]]);
    });
});

dataset('pairing shapes', [
    'a call paired by its own id, its item and result naming it' => [null, 'fc_1', 'fc_1'],
    'a call paired by its own id, its item naming no call id' => [null, null, 'fc_1'],
    'a call paired by its own id, its result naming no call id' => [null, 'fc_1', null],
    'a call paired by its own id, its result naming another call id' => [null, 'fc_1', 'call_9'],
    'a call paired by its own id, its item naming another call id' => [null, 'call_9', 'fc_1'],
    'a call paired by its call id, its item and result naming it' => ['call_1', 'call_1', 'call_1'],
    'a call paired by its call id, its result naming another call id' => ['call_1', 'call_1', 'call_9'],
]);

it('refuses a stored step exactly where core will not pair it, and core pairs every step the harness sends', function (?string $resultId, ?string $itemCallId, ?string $answeredAs): void {
    $call = new ToolCall('fc_1', 'weather', ['city' => 'Paris'], $resultId);
    $item = ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'name' => 'weather'];
    if ($itemCallId !== null) {
        $item['call_id'] = $itemCallId;
    }
    $step = new AssistantMessage('', [$call], ['output_items' => [$item]]);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    foreach ([['user', ['content' => 'Weather?', 'additional_content' => []]],
        ['assistant', MessageMapper::toArray($step)],
        ['tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'Sunny', $answeredAs)]))]] as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->forgetInstance(PrismHarness::class);

    // The harness's verdict on the stored step: whether recovery marks it.
    $harnessRefuses = app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail(), dryRun: true) !== [];
    $outcome = 'sent';
    try {
        app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('Again?');
    } catch (Throwable $failure) {
        $outcome = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }
    $pairs = [];
    foreach ($this->requests[0]['input'] ?? [] as $wire) {
        if (in_array($wire['type'] ?? null, ['function_call', 'function_call_output'], true)) {
            $pairs[] = $wire['type'].':'.($wire['call_id'] ?? 'none');
        }
    }
    expect($this->ran)->toBe(0);
    if ($harnessRefuses) {
        expect($outcome)->toBe('unreplayable_stored_content')->and($this->requests)->toBe([]);
    } else {
        expect($outcome)->toBe('sent')
            ->and(count($pairs))->toBe(2)
            ->and(substr($pairs[0], strlen('function_call:')))->toBe(substr($pairs[1], strlen('function_call_output:')));
    }
})->with('pairing shapes');
