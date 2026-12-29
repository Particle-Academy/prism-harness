<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// Versions before 0.26.10 left no trace when an approved call started. An
// approval such a version recorded, with no result, is not carried out: the
// model is told the call has no stored result, and the call runs once when a
// person approves it again before the next turn starts. Every assertion reads the tool's own count, the
// stored rows or the request.

const GIVEN_AGAIN_TEXT = 'Tool call has no stored result, it may have run';

function givenAgainSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** The conversation 0.26.9 stored: a step, and the approval a person gave. Returns the approval id. */
function givenAgainEarlier(): string
{
    $rows = json_decode((string) file_get_contents(__DIR__.'/Fixtures/open-approvals/0.26.9.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($rows as $row) {
        DB::table('harness_thread_messages')->insert(['thread_id' => givenAgainSession()->thread()->getKey(), 'created_at' => now(), 'updated_at' => now(), ...$row]);
    }

    return json_decode((string) $rows[1]['payload'], true)['tool_approval_requests'][0]['approval_id'];
}

/** @return list<string> the outputs a request holds */
function givenAgainOutputs(array $body): array
{
    return array_values(array_column(array_filter($body['input'], fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output'), 'output'));
}

function givenAgainRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get(['position', 'type', 'payload'])->map(fn (object $row): array => (array) $row)->all();
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return list<string> the results stored in `$rows`, in order
 */
function givenAgainClosed(array $rows): array
{
    return array_merge([], ...array_map(
        fn (array $row): array => array_column(json_decode((string) $row['payload'], true)['tool_results'] ?? [], 'result'), $rows));
}

/** @return list<bool> every decision stored on the conversation, in order */
function givenAgainDecisions(): array
{
    return array_merge([], ...array_map(
        fn (array $row): array => array_column(json_decode((string) $row['payload'], true)['tool_approval_responses'] ?? [], 'approved'), givenAgainRows()));
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    $this->paid = 0;
    $paid = &$this->paid;
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->using(function (string $to) use (&$paid): string {
        $paid++;

        return 'PAID';
    }));
    $this->requests = [];
    // Whether the next reply calls pay.
    $this->calls = false;
    $requests = &$this->requests;
    $calls = &$this->calls;
    // Whether the provider fails.
    $this->down = false;
    $down = &$this->down;
    Http::fake(function (Request $request) use (&$requests, &$calls, &$down) {
        if ($down) {
            return Http::response(['error' => ['message' => 'down', 'type' => 'server_error']], 500);
        }
        $requests[] = json_decode((string) $request->body(), true);
        [$call, $calls] = [$calls, false];

        return Http::response(['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [$call ? ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => '{"to":"ALICE"}']
                : ['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
});

it('does not run a call whose approval an earlier version recorded, and says it has no stored result', function (string $turn): void {
    givenAgainEarlier();
    $stored = givenAgainRows();

    foreach ([1, 2] as $time) {
        $turn === 'stream' ? iterator_to_array(givenAgainSession()->stream('next'), false) : givenAgainSession()->send($turn);

        expect($this->paid)->toBe(0)
            ->and(givenAgainOutputs(end($this->requests)))->toBe([GIVEN_AGAIN_TEXT]);
    }
    expect(array_slice(givenAgainRows(), 0, 3))->toBe($stored)
        ->and(givenAgainClosed(array_slice(givenAgainRows(), 3)))->toBe([GIVEN_AGAIN_TEXT]);
})->with(['a new message' => ['next'], 'no message' => [''], 'stream']);

/** The code a decision for the approval is refused with, or null when it is taken. */
function givenAgainRefusal(string $approval, bool $approved, bool $stream = false): ?string
{
    try {
        $decisions = [new ToolApprovalResponse($approval, $approved)];
        $stream ? iterator_to_array(givenAgainSession()->streamDecision($decisions), false) : givenAgainSession()->decide($decisions);
    } catch (HasErrorCode $refused) {
        return $refused->code();
    }

    return null;
}

it('runs the call exactly once when its approval is given again before anything else is sent', function (bool $stream): void {
    $approval = givenAgainEarlier();
    $decide = fn (): mixed => $stream ? iterator_to_array(givenAgainSession()->streamDecision([new ToolApprovalResponse($approval, true)]), false)
        : givenAgainSession()->decide([new ToolApprovalResponse($approval, true)]);
    $decide();

    expect($this->paid)->toBe(1)
        ->and(givenAgainOutputs(end($this->requests)))->toBe(['PAID']);

    try {
        $decide();
    } catch (Throwable) {
        // Nothing is left to decide.
    }
    givenAgainSession()->send('last');

    expect($this->paid)->toBe(1)
        ->and(givenAgainOutputs(end($this->requests)))->toBe(['PAID']);
})->with(['decide()' => [false], 'streamDecision()' => [true]]);

it('refuses an approval given again once the conversation went on, and records and runs nothing for it', function (string $after, bool $stream): void {
    $approval = givenAgainEarlier();
    $after === 'a recorded message' ? givenAgainSession()->thread()->record([new UserMessage('never mind')]) : givenAgainSession()->send($after);
    $stored = givenAgainRows();
    $refused = givenAgainRefusal($approval, true, $stream);

    expect($this->paid)->toBe(0)
        ->and($refused)->toBe('approval_not_pending')
        ->and(array_slice(givenAgainRows(), 0, count($stored)))->toBe($stored)
        ->and(givenAgainDecisions())->toBe([true]);

    givenAgainSession()->send('last');

    expect($this->paid)->toBe(0)
        ->and(givenAgainOutputs(end($this->requests)))->toBe([GIVEN_AGAIN_TEXT])
        ->and(json_encode([givenAgainRows(), $this->requests]))->not->toContain('was not run');
})->with(['a message' => ['next'], 'no message' => [''], 'a recorded message'])->with(['decide()' => [false], 'streamDecision()' => [true]]);

it('takes a denial of such an approval until a turn has closed its call, and never says the call was not run', function (bool $between, ?string $reason, string $sent): void {
    $approval = givenAgainEarlier();
    $denial = [new ToolApprovalResponse($approval, false, $reason)];
    if ($between) {
        givenAgainSession()->send('next');
        expect(fn () => givenAgainSession()->decide($denial))->toThrow(ApprovalNotPending::class)
            ->and(givenAgainDecisions())->toBe([true]);
        $sent = GIVEN_AGAIN_TEXT;
    } else {
        givenAgainSession()->decide($denial);
    }
    givenAgainSession()->send('last');

    expect($this->paid)->toBe(0)
        ->and(givenAgainOutputs(end($this->requests)))->toBe([$sent]);

    // A denial is final, whether or not a later approval is refused.
    givenAgainRefusal($approval, true);
    givenAgainSession()->send('again');

    expect($this->paid)->toBe(0)
        ->and(givenAgainOutputs(end($this->requests)))->toBe([$sent]);
})->with(['at once' => [false], 'after a message' => [true]])->with([
    'with a reason' => ['Stopped. It may have run already.', 'Tool call has no stored result, it may have run. Stopped. It may have run already.'],
    'without one' => [null, GIVEN_AGAIN_TEXT],
]);

it('keeps a denial final for an approval an earlier version recorded', function (): void {
    $approval = givenAgainEarlier();
    givenAgainSession()->decide([new ToolApprovalResponse($approval, false, 'no')]);
    try {
        givenAgainSession()->decide([new ToolApprovalResponse($approval, true)]);
    } catch (Throwable) {
        // Nothing is left to decide.
    }
    givenAgainSession()->send('last');

    expect($this->paid)->toBe(0)
        ->and(givenAgainOutputs(end($this->requests)))->toBe(['Tool call has no stored result, it may have run. no']);
});

it('runs an approved call when its step or its decision is one this version wrote', function (string $step, string $decision, int $runs): void {
    if ($step === 'the provider\'s') {
        $this->calls = true;
        $approval = givenAgainSession()->send('go')->pendingApprovals()[0]->approvalId;
    } else {
        $approval = 'apr_host';
        givenAgainSession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1')], [], [new ToolApprovalRequest($approval, 'fc_1')])]);
    }
    $given = [new ToolApprovalResponse($approval, true)];
    if ($decision === 'decide()') {
        givenAgainSession()->decide($given);
    } else {
        givenAgainSession()->thread()->record([new ToolResultMessage([], $given)]);
        givenAgainSession()->send('');
    }

    expect($this->paid)->toBe($runs)
        ->and(givenAgainOutputs(end($this->requests)))->toBe([$runs === 1 ? 'PAID' : GIVEN_AGAIN_TEXT]);

    if ($runs === 0) {
        expect(givenAgainRefusal($approval, true))->toBe('approval_not_pending')
            ->and($this->paid)->toBe(0);
    }
})->with([
    'a provider step decided through the session' => ['the provider\'s', 'decide()', 1],
    'a provider step decided by a recorded row' => ['the provider\'s', 'record()', 1],
    'a recorded step decided through the session' => ['recorded', 'decide()', 1],
    'a recorded step decided by a recorded row' => ['recorded', 'record()', 0],
]);

it('never says such a call was not run, whatever ends its step', function (string $end): void {
    givenAgainEarlier();
    match ($end) {
        'a recorded message' => givenAgainSession()->thread()->record([new UserMessage('never mind')]),
        'a recorded step' => givenAgainSession()->thread()->record([new AssistantMessage('', [new ToolCall('fc_9', 'other', [], 'call_9')])]),
        'a tool that is not offered' => config()->set('prism-harness.agent.modes.chat.tools', []),
        'a tool that takes no approval' => config()->set('prism-harness.agent.modes.chat.requires_approval', []),
    };
    app()->forgetInstance(ModeRegistry::class);
    app()->forgetInstance(AgentRuntime::class);
    givenAgainSession()->send('next');

    expect($this->paid)->toBe(0)
        ->and(givenAgainOutputs(end($this->requests))[0])->toBe(GIVEN_AGAIN_TEXT)
        ->and(json_encode([givenAgainRows(), $this->requests]))->not->toContain('was not run')
        ->and(array_column(end($this->requests)['tools'] ?? [], 'name'))->toBe($end === 'a tool that is not offered' ? [] : ['pay'])
        ->and(app(ModeRegistry::class)->resolve('chat')->needsApproval('pay'))->toBe($end !== 'a tool that takes no approval');
})->with(['a recorded message', 'a recorded step', 'a tool that is not offered', 'a tool that takes no approval']);

it('never says such a call was not run when an earlier version stored a later step', function (string $then): void {
    $approval = givenAgainEarlier();
    $thread = givenAgainSession()->thread()->getKey();
    foreach ([['assistant', ['content' => '', 'tool_calls' => [['id' => 'fc_9', 'name' => 'other', 'arguments' => '{}', 'result_id' => 'call_9', 'reasoning_id' => null, 'reasoning_summary' => null]], 'additional_content' => [], 'tool_approval_requests' => []]],
        ['tool_result', ['tool_results' => [['tool_call_id' => 'fc_9', 'tool_name' => 'other', 'args' => [], 'result' => 'OTHER', 'tool_call_result_id' => 'call_9', 'artifacts' => []]], 'tool_approval_responses' => []]]] as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread, 'position' => 4 + $i, 'type' => $type, 'run_id' => null, 'payload' => json_encode($payload), 'created_at' => now(), 'updated_at' => now()]);
    }
    if ($then !== 'a message') {
        expect(givenAgainRefusal($approval, $then === 'an approval'))->toBe($then === 'an approval' ? 'approval_not_pending' : null);
    }
    givenAgainSession()->send('next');

    expect($this->paid)->toBe(0)
        ->and(givenAgainOutputs(end($this->requests)))->toBe([GIVEN_AGAIN_TEXT, 'OTHER'])
        ->and(json_encode([givenAgainRows(), $this->requests]))->not->toContain('was not run');
})->with(['a message', 'an approval', 'a denial']);

it('never records such a call as not run when its step holds two calls with one id', function (string $then): void {
    $approval = givenAgainEarlier();
    $step = json_decode((string) givenAgainRows()[1]['payload'], true);
    $step['tool_calls'][] = $step['tool_calls'][0];
    $step['additional_content'] = [];
    DB::table('harness_thread_messages')->where('position', 2)->update(['payload' => json_encode($step)]);
    $decide = fn () => givenAgainSession()->decide([new ToolApprovalResponse($approval, $then === 'an approval', 'a person said so')]);
    match ($then) {
        'a message' => null,
        'an approval' => expect($decide)->toThrow(ApprovalNotPending::class),
        'a denial' => $decide(),
    };
    givenAgainSession()->send('next');

    expect($this->paid)->toBe(0)
        ->and(count($this->requests))->toBeGreaterThan(0)
        ->and(json_encode(givenAgainRows()))->toContain(GIVEN_AGAIN_TEXT)
        ->and(json_encode([givenAgainRows(), $this->requests]))->not->toContain('was not run because another call');
})->with(['a message', 'an approval', 'a denial']);

it('closes the call when a turn starts, also one that fails, and refuses the approval given again', function (): void {
    $approval = givenAgainEarlier();
    $stored = givenAgainRows();
    $this->down = true;
    expect(fn () => givenAgainSession()->send('next'))->toThrow(Exception::class)
        ->and(array_slice(givenAgainRows(), 0, 3))->toBe($stored)
        ->and(givenAgainClosed(array_slice(givenAgainRows(), 3)))->toBe([GIVEN_AGAIN_TEXT]);
    $this->down = false;

    expect(givenAgainRefusal($approval, true))->toBe('approval_not_pending')
        ->and($this->paid)->toBe(0);
    givenAgainSession()->send('last');

    expect($this->paid)->toBe(0)
        ->and(givenAgainOutputs(end($this->requests)))->toBe([GIVEN_AGAIN_TEXT]);
});

it('keeps the result of an approved call when the request fails, and does not start the call again when the turn is sent again', function (bool $held): void {
    $this->calls = true;
    $approval = givenAgainSession()->send('go')->pendingApprovals()[0]->approvalId;
    $approve = fn () => givenAgainSession()->decide([new ToolApprovalResponse($approval, true)]);
    if ($held) {
        // The approval is stored, and no turn has acted on it yet.
        $release = givenAgainSession()->holdFencedLock(30, 0);
        try {
            expect($approve)->toThrow(SessionLocked::class);
        } finally {
            $release();
        }
        expect($this->paid)->toBe(0);
    }

    $this->down = true;
    expect($held ? (fn () => givenAgainSession()->send('')) : $approve)->toThrow(Exception::class);
    expect($this->paid)->toBe(1);

    $this->down = false;
    foreach (['', 'last'] as $prompt) {
        givenAgainSession()->send($prompt);

        expect($this->paid)->toBe(1)
            ->and(givenAgainOutputs(end($this->requests)))->toBe(['PAID']);
    }
    expect(array_filter(givenAgainRows(), fn (array $row): bool => array_key_exists('harness_started', json_decode((string) $row['payload'], true))))->toHaveCount(1)
        ->and(givenAgainDecisions())->toBe([true]);
})->with(['the turn that decide() sends fails' => [false], 'the turn after it fails' => [true]]);

it('refuses an approval nobody gave before the conversation went on, and records and runs nothing for it', function (string $after, bool $stream): void {
    $this->calls = true;
    $approval = givenAgainSession()->send('go')->pendingApprovals()[0]->approvalId;
    givenAgainSession()->send($after);
    $stored = givenAgainRows();
    $refused = givenAgainRefusal($approval, true, $stream);

    expect($this->paid)->toBe(0)
        ->and($refused)->toBe('approval_not_pending')
        ->and(array_slice(givenAgainRows(), 0, count($stored)))->toBe($stored)
        ->and(givenAgainDecisions())->toBe([]);

    givenAgainSession()->send('last');

    expect($this->paid)->toBe(0)
        ->and(givenAgainOutputs(end($this->requests)))->toBe(['No approval response provided']);
})->with(['a message' => ['next'], 'no message' => ['']])->with(['decide()' => [false], 'streamDecision()' => [true]]);

it('runs a step a message replaced under an earlier version when it is approved for the first time, and not when it was approved before', function (bool $approved): void {
    $approval = givenAgainEarlier();
    $row = ['type' => 'user', 'run_id' => null, 'payload' => json_encode(['content' => 'never mind', 'additional_content' => [], 'additional_attributes' => []])];
    $approved ? DB::table('harness_thread_messages')->insert(['thread_id' => givenAgainSession()->thread()->getKey(), 'position' => 4, 'created_at' => now(), 'updated_at' => now(), ...$row])
        : DB::table('harness_thread_messages')->where('position', 3)->update($row);

    expect(givenAgainRefusal($approval, true))->toBe($approved ? 'approval_not_pending' : null);
    givenAgainSession()->send('last');

    expect($this->paid)->toBe($approved ? 0 : 1)
        ->and(givenAgainOutputs(end($this->requests)))->toBe([$approved ? GIVEN_AGAIN_TEXT : 'PAID'])
        ->and(json_encode([givenAgainRows(), $this->requests]))->not->toContain('was not run');
})->with(['for the first time' => [false], 'before' => [true]]);

it('refuses a denial once a turn without an answer has ended its call, runs nothing and lets the conversation go on', function (): void {
    $this->calls = true;
    $approval = givenAgainSession()->send('go')->pendingApprovals()[0]->approvalId;
    givenAgainSession()->send('one');
    givenAgainSession()->send('two');

    expect(givenAgainRefusal($approval, false))->toBe('approval_not_pending')
        ->and($this->paid)->toBe(0);
    givenAgainSession()->send('last');

    expect(givenAgainOutputs(end($this->requests)))->toBe(['No approval response provided']);
});

it('refuses a denial of an approval an earlier version recorded after two more messages', function (): void {
    $approval = givenAgainEarlier();
    givenAgainSession()->send('one');
    givenAgainSession()->send('two');

    expect(givenAgainRefusal($approval, false))->toBe('approval_not_pending');
    givenAgainSession()->send('last');

    expect($this->paid)->toBe(0)
        ->and(givenAgainOutputs(end($this->requests)))->toBe([GIVEN_AGAIN_TEXT]);
});

it('takes an approval sent again after its call ran and the conversation went on, and runs nothing more', function (): void {
    $this->calls = true;
    $approval = givenAgainSession()->send('go')->pendingApprovals()[0]->approvalId;
    givenAgainRefusal($approval, true);
    givenAgainSession()->send('next');

    expect(givenAgainRefusal($approval, true))->toBeNull()
        ->and($this->paid)->toBe(1);
});
