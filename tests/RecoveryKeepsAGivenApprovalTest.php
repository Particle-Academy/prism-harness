<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\UnreplayableStoredContent;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// A step that cannot be sent back is recovered. What a person decided about
// its calls before that stays stored as it was given, and none of them runs.

const KEPT_ANSWER = ['content' => [['type' => 'text', 'text' => 'Done.']]];

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['wire']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['wire']);
    $this->ran = 0;
    $ran = &$this->ran;
    app(ToolRegistry::class)->register((new Tool)->as('wire')->for('Wire money.')->withStringParameter('to', 'To')
        ->using(function (string $to) use (&$ran): string {
            $ran++;

            return 'sent';
        }));
    Http::fake(function (Request $request) {
        $usage = ['input_tokens' => 1, 'output_tokens' => 1, 'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response([...KEPT_ANSWER, 'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'usage' => $usage]);
        }

        return Http::response(['id' => 'c2', 'object' => 'chat.completion', 'model' => 'gpt-4o', 'usage' => $usage,
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Done.'], 'finish_reason' => 'stop']]]);
    });
});

function keptSession(): Session
{
    app()->forgetInstance(AgentRuntime::class);
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** A step waiting for one approval, whose other call is answered under another call id, so it cannot be sent back. */
function keptConversation(): void
{
    $step = new AssistantMessage('', [
        new ToolCall('fc_1', 'wire', ['to' => 'acct-1'], 'call_1'),
        new ToolCall('fc_2', 'wire', ['to' => 'acct-2'], 'call_2'),
    ], [], [new ToolApprovalRequest('apr_1', 'fc_1', ToolApprovalRequest::ARGUMENTS_AS_SENT)]);
    foreach ([['user', ['content' => 'Pay them.', 'additional_content' => []]],
        ['assistant', [...MessageMapper::toArray($step), 'harness_tool_names' => ['wire'], 'harness_records_starts' => true]],
        ['tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_2', 'wire', ['to' => 'acct-2'], 'earlier', 'call_9')]))]] as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => keptSession()->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** @return list<array{string, bool, ?string}> every stored decision, in order: approval id, answer, reason */
function keptDecisions(): array
{
    $decisions = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['tool_approval_responses'] ?? [] as $response) {
            $decisions[] = [$response['approval_id'], $response['approved'], $response['reason'] ?? null];
        }
    }

    return $decisions;
}

dataset('later sent with', [
    'the same provider' => [fn () => null],
    'the Chat Completions format' => [fn () => config()->set('prism.providers.openai.api_format', 'chat_completions')],
    'another provider' => [function (): void {
        config()->set('prism-harness.agent.provider', 'anthropic');
        config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    }],
]);

it('keeps the answer a person gave as it was stored when the step is recovered, and runs none of its calls', function (bool $approved, Closure $later): void {
    keptConversation();
    expect(fn () => keptSession()->approve('apr_1', $approved, $approved ? null : 'Not today.'))->toThrow(UnreplayableStoredContent::class);
    $given = [['apr_1', $approved, $approved ? null : 'Not today.']];
    expect(keptDecisions())->toBe($given);

    app()->forgetInstance(PrismHarness::class);
    expect(app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail()))->toHaveCount(1)
        ->and(keptDecisions())->toBe($given);

    $later();
    try {
        // Refused, or taken without a trace: either way it changes nothing.
        keptSession()->approve('apr_1');
    } catch (ApprovalNotPending) {
    }
    keptSession()->send('Go on.');
    keptSession()->send('And now?');

    expect(keptDecisions())->toBe($given)
        ->and($this->ran)->toBe(0);
})->with(['a yes' => [true], 'a no' => [false]])->with('later sent with');

it('denies an approval nobody answered when the step is recovered', function (): void {
    keptConversation();
    app()->forgetInstance(PrismHarness::class);
    app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail());

    expect(array_map(fn (array $decision): array => array_slice($decision, 0, 2), keptDecisions()))->toBe([['apr_1', false]]);
});
