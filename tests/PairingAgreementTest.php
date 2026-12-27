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
use Prism\Prism\ValueObjects\Messages\UserMessage;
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
        if (str_contains($request->url(), 'chat/completions')) {
            return Http::response(['id' => 'c2', 'object' => 'chat.completion', 'model' => 'gpt-4o',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Done.'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
        }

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

dataset('stored as', [
    'with its output items' => [true],
    'without output items' => [false],
]);

it('refuses a stored step exactly where core will not pair it, and core pairs every step the harness sends', function (?string $resultId, ?string $itemCallId, ?string $answeredAs, bool $withItems): void {
    $call = new ToolCall('fc_1', 'weather', ['city' => 'Paris'], $resultId);
    $item = ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'name' => 'weather'];
    if ($itemCallId !== null) {
        $item['call_id'] = $itemCallId;
    }
    $step = new AssistantMessage('', [$call], $withItems ? ['output_items' => [$item]] : []);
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
            ->and($pairs[0])->not->toBe('function_call:none')
            ->and(substr($pairs[0], strlen('function_call:')))->toBe(substr($pairs[1], strlen('function_call_output:')));
    }
})->with('pairing shapes', 'stored as');

it('sends on Chat Completions every stored step whose result answers its call, as core pairs it there by the call id', function (?string $resultId, ?string $itemCallId, ?string $answeredAs): void {
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    foreach ([['user', ['content' => 'Weather?', 'additional_content' => []]],
        ['assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_1', 'weather', ['city' => 'Paris'], $resultId)]))],
        ['tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'Sunny', $answeredAs)]))]] as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->forgetInstance(PrismHarness::class);

    app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('Again?');

    $called = [];
    $answered = [];
    foreach ($this->requests[0]['messages'] ?? [] as $wire) {
        foreach ($wire['tool_calls'] ?? [] as $toolCall) {
            $called[] = $toolCall['id'];
        }
        if (($wire['role'] ?? null) === 'tool') {
            $answered[] = $wire['tool_call_id'];
        }
    }
    expect($this->ran)->toBe(0)->and($called)->toBe(['fc_1'])->and($answered)->toBe(['fc_1']);
})->with('pairing shapes');

// The last value is whether the step is refused, written out from the
// pairing rule rather than read from the harness: the key core pairs a call's
// result by is its provider call id, or its id when the step is sent with its
// output items; a step with no key, or a result naming another, is refused.
// A step with a text and no output items is sent with items made from its text
// and its calls. The release notes of the core say of such a call: "On the
// OpenAI Responses API, a stored tool call without a call id (`resultId`) is
// now sent with its own `id` as `call_id`, in the call and in its result." How
// a provider answers that is not tested here.
dataset('host rows', [
    'its own items, the call with no call id' => ['own', null, 'fc_1', false],
    'its own items, the call with a call id' => ['own', 'call_1', 'call_1', false],
    'items with text not its own, the call with no call id' => ['text', null, 'fc_1', true],
    'items with text not its own, the call with a call id' => ['text', 'call_1', 'call_1', false],
    'items carrying reasoning, the call with no call id' => ['reasoning', null, 'fc_1', true],
    'items carrying reasoning, the call with a call id' => ['reasoning', 'call_1', 'call_1', false],
    'items naming another call, the call with a call id' => ['other', 'call_1', 'call_1', false],
    'no items and text, the call with no call id, answered' => ['none', null, 'fc_1', false],
    'no items and text, the call with no call id, unanswered' => ['none', null, false, false],
    'no items and text, the call with a call id, answered' => ['none', 'call_1', 'call_1', false],
    'no items and text, the call with a call id, answered under another' => ['none', 'call_1', 'call_9', true],
]);

it('refuses a step a host recorded exactly where core will not pair it as replay sends it, and sends every other paired', function (string $items, ?string $resultId, string|false|null $answeredAs, bool $refused): void {
    $call = new ToolCall('fc_1', 'weather', ['city' => 'Paris'], $resultId);
    $own = ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'name' => 'weather', 'call_id' => $resultId ?? 'fc_1'];
    $content = match ($items) {
        'own' => ['output_items' => [$own]],
        'text' => ['output_items' => [['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Not the row.']]], $own]],
        'reasoning' => ['output_items' => [['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []], $own]],
        'other' => ['output_items' => [['id' => 'fc_9', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Rome"}', 'name' => 'weather', 'call_id' => 'call_9']]],
        default => [],
    };
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $recordRefused = null;
    try {
        $session->thread()->record(array_values(array_filter([
            new UserMessage('Weather?'),
            new AssistantMessage($items === 'none' ? 'Let me check.' : '', [$call], $content),
            $answeredAs === false ? null : new ToolResultMessage([new ToolResult('fc_1', 'weather', ['city' => 'Paris'], 'Sunny', $answeredAs)]),
        ], static fn (?object $message): bool => $message !== null)));
    } catch (HasErrorCode $failure) {
        $recordRefused = $failure->code();
    }
    app()->forgetInstance(PrismHarness::class);
    if ($answeredAs === 'call_9') {
        // A result whose call id names another call answers no call: the
        // record is refused whole, nothing is stored, and the next request
        // carries nothing of it.
        $code = null;
        try {
            app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('Again?');
        } catch (HasErrorCode $failure) {
            $code = $failure->code();
        }
        $types = array_column($this->requests[0]['input'] ?? [], 'type');
        expect($recordRefused)->toBe('unresolved_tool_result')
            ->and($code)->toBeNull()
            ->and($this->ran)->toBe(0)
            ->and($types)->not->toContain('function_call')
            ->and($types)->not->toContain('function_call_output')
            ->and(json_encode($this->requests))->not->toContain('Sunny');

        return;
    }
    expect($recordRefused)->toBeNull();

    $harnessRefuses = app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail(), dryRun: true) !== [];
    $outcome = 'sent';
    try {
        app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('Again?');
    } catch (Throwable $failure) {
        $outcome = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }
    $calls = [];
    $outputs = [];
    foreach ($this->requests[0]['input'] ?? [] as $wire) {
        if (($wire['type'] ?? null) === 'function_call') {
            $calls[] = $wire['call_id'] ?? null;
        } elseif (($wire['type'] ?? null) === 'function_call_output') {
            $outputs[] = $wire['call_id'] ?? null;
        }
    }
    expect($this->ran)->toBe(0)->and($harnessRefuses)->toBe($refused);
    if ($refused) {
        expect($outcome)->toBe('unreplayable_stored_content')->and($this->requests)->toBe([]);
    } else {
        // Sent, the call under its call id, or under its own id when it has
        // none, and its one result under the same.
        expect($outcome)->toBe('sent')
            ->and($calls)->toBe([$resultId ?? 'fc_1'])
            ->and($outputs)->toBe($calls);
    }
})->with('host rows');
