<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// Two calls of one reply arrive with an empty id, and both need approval. In
// a new reply each gets an id of its own, so an approval of the first runs
// only the first. In a step an earlier version stored, the ids stay empty:
// nothing says which call an approval means, so none of them runs. The tool
// counts its own runs.

/** A session of its own for every use, as another request would have. */
function bareIdsSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/**
 * A provider whose first reply holds two calls of `pay` with an empty id, for
 * ALICE and BOB, and whose later replies are a text.
 */
function bareIdsUse(object $test, string $format, bool $asks): void
{
    $provider = $format === 'chat completions' ? 'openai' : $format;
    config()->set("prism.providers.{$provider}.api_key", 'sk-test');
    config()->set('prism.providers.openai.api_format', 'chat_completions');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', 'a-model');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use ($test): string {
        $test->paid[] = $to;

        return "PAID {$to}";
    }));
    Http::fake(function (Request $request) use ($test, $format, $asks) {
        $test->requests[] = json_decode((string) $request->body(), true);
        $calls = $asks && count($test->requests) === 1;
        if ($format === 'anthropic') {
            $content = $calls ? array_map(static fn (string $to): array => ['type' => 'tool_use', 'id' => '', 'name' => 'pay', 'input' => ['to' => $to]], ['ALICE', 'BOB'])
                : [['type' => 'text', 'text' => 'done']];

            return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'a-model', 'content' => $content,
                'stop_reason' => $calls ? 'tool_use' : 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
        $message = ['role' => 'assistant', 'content' => $calls ? '' : 'done'];
        if ($calls) {
            $message['tool_calls'] = array_map(static fn (string $to): array => ['id' => '', 'type' => 'function',
                'function' => ['name' => 'pay', 'arguments' => json_encode(['to' => $to])]], ['ALICE', 'BOB']);
        }

        return Http::response(['id' => 'c1', 'object' => 'chat.completion', 'created' => 1, 'model' => 'a-model',
            'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $calls ? 'tool_calls' : 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
    });
}

/** @return array<string, string> what the last request tells the model of each call, by call id */
function bareIdsTold(object $test, string $format): array
{
    $messages = end($test->requests)['messages'];
    if ($format === 'anthropic') {
        $blocks = array_merge(...array_map(static fn (array $message): array => is_array($message['content']) ? $message['content'] : [], $messages));

        return array_column(array_filter($blocks, static fn (array $block): bool => $block['type'] === 'tool_result'), 'content', 'tool_use_id');
    }

    return array_column(array_filter($messages, static fn (array $message): bool => $message['role'] === 'tool'), 'content', 'tool_call_id');
}

/** The error of an approval of `$id`, or null. */
function bareIdsApprove(string $id): ?Throwable
{
    try {
        bareIdsSession()->decide([new ToolApprovalResponse($id, true)]);
    } catch (Throwable $told) {
        return $told;
    }

    return null;
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->paid = [];
    $this->requests = [];
});

dataset('formats that pair by id', ['chat completions', 'mistral', 'anthropic']);

it('runs only the approved one of two calls that arrived without an id', function (string $format): void {
    bareIdsUse($this, $format, asks: true);
    $questions = bareIdsSession()->send('go')->pendingApprovals();
    expect($questions)->toHaveCount(2);
    [$alice, $bob] = $questions;

    // Each question names a call of its own.
    expect(array_filter(array_map(static fn (ToolApprovalRequest $question): string => trim($question->toolCallId), $questions)))->toHaveCount(2)
        ->and($alice->toolCallId)->not->toBe($bob->toolCallId)
        ->and($alice->approvalId)->not->toBe($bob->approvalId)
        ->and($this->paid)->toBe([]);

    expect(bareIdsApprove($alice->approvalId))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and($this->requests)->toHaveCount(2)
        ->and(bareIdsTold($this, $format))->toEqual([$alice->toolCallId => 'PAID ALICE', $bob->toolCallId => 'No approval response provided']);

    $late = bareIdsApprove($bob->approvalId);

    expect($late)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($late->notRecorded)->toBe([$bob->approvalId => 'call_answered'])
        ->and($this->paid)->toBe(['ALICE']);
})->with('formats that pair by id');

it('runs neither of two calls stored without an id, whichever approval is stored or given', function (string $format): void {
    bareIdsUse($this, $format, asks: false);
    $thread = bareIdsSession()->thread();
    $call = static fn (string $to): array => ['id' => '', 'name' => 'pay', 'arguments' => json_encode(['to' => $to]), 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null];
    // As an earlier version stored them: the approval of the first is there.
    foreach ([
        ['user', ['content' => 'go', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', ['content' => '', 'tool_calls' => [$call('ALICE'), $call('BOB')], 'additional_content' => [], 'tool_approval_requests' => [
            ['approval_id' => 'apr_1', 'tool_call_id' => '', 'arguments_format' => 1], ['approval_id' => 'apr_2', 'tool_call_id' => '', 'arguments_format' => 1],
        ], 'harness_tool_names' => ['pay']]],
        ['tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'apr_1', 'approved' => true, 'reason' => null]]]],
    ] as $at => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'position' => $at + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }

    foreach (['apr_1', 'apr_2'] as $id) {
        $told = bareIdsApprove($id);
        expect($told)->toBeInstanceOf(ApprovalNotPending::class)
            ->and($told->notRecorded)->toBe([$id => 'not_waiting']);
    }
    expect($this->paid)->toBe([])->and($this->requests)->toBe([]);

    // Such a step cannot be sent. It is left out once it is recovered.
    $code = null;
    try {
        bareIdsSession()->send('next');
    } catch (HasErrorCode $refused) {
        $code = $refused->code();
    }
    expect($code)->toBe('invalid_tool_call_id')
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toBe([]);

    app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail());
    bareIdsSession()->send('after');

    expect($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(json_encode($this->requests[0]))->not->toContain('ALICE')
        ->and(json_encode($this->requests[0]))->not->toContain('BOB');
})->with('formats that pair by id');
