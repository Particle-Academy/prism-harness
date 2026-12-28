<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// A call recovery recorded as denied stays denied, whatever the thread is
// later sent with: approving it afterwards runs nothing, under another
// provider or API format as under the one it was recovered with.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['wire']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['wire']);
    $this->ran = 0;
    $this->bodies = [];
    $ran = &$this->ran;
    $bodies = &$this->bodies;
    app(ToolRegistry::class)->register((new Tool)->as('wire')->for('Wire money.')->withStringParameter('to', 'To')
        ->using(function (string $to) use (&$ran): string {
            $ran++;

            return 'WIRE_SENT';
        }));
    Http::fake(function (Request $request) use (&$bodies) {
        $bodies[] = (string) $request->body();
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                'content' => [['type' => 'text', 'text' => 'Done.']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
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

dataset('sent later with', [
    'the Chat Completions format' => [fn () => config()->set('prism.providers.openai.api_format', 'chat_completions')],
    'another provider' => [function (): void {
        config()->set('prism-harness.agent.provider', 'anthropic');
        config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    }],
    'another provider and format' => [function (): void {
        config()->set('prism.providers.openai.api_format', 'chat_completions');
        config()->set('prism-harness.agent.provider', 'anthropic');
        config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    }],
]);

it('runs nothing when a call recovery denied is approved after the thread moves to another provider or format', function (Closure $later): void {
    // A step pending approval of one call, whose other call is answered
    // under another call id: on OpenAI's Responses format it cannot be
    // replayed, and recovery denies the pending call.
    $step = new AssistantMessage('', [
        new ToolCall('fc_1', 'wire', ['to' => 'acct-1'], 'call_1'),
        new ToolCall('fc_2', 'wire', ['to' => 'acct-2'], 'call_2'),
    ], [], [new ToolApprovalRequest('apr_1', 'fc_1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    foreach ([['user', ['content' => 'Pay them.', 'additional_content' => []]],
        ['assistant', [...MessageMapper::toArray($step), 'harness_tool_names' => ['wire']]],
        ['tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_2', 'wire', ['to' => 'acct-2'], 'earlier', 'call_9')]))]] as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->forgetInstance(PrismHarness::class);
    $marked = app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail());
    expect($marked)->toHaveCount(1);

    $later();
    $fresh = function () {
        app()->forgetInstance(AgentRuntime::class);
        app()->forgetInstance(PrismHarness::class);

        return app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat');
    };
    foreach ([fn () => $fresh()->approve('apr_1'), fn () => $fresh()->send('Again?')] as $attempt) {
        try {
            $attempt();
        } catch (Throwable) {
        }
    }

    expect($this->ran)->toBe(0);
    foreach ($this->bodies as $body) {
        expect($body)->not->toContain('WIRE_SENT');
    }
})->with('sent later with');
