<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/HostCalls.php';

// docs/recovering-threads.md says: "The marked step, the rows that answer its
// calls and the appended row are left out of every later request for as long
// as the step cannot be replayed." Here a run stores such a row behind a later
// step, because that step was recorded while the call ran.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = [];
});

/** The application records one call of pay, with a question when `$approval` is given. */
function leftOutStep(string $id, string $callId, string $to, ?string $approval = null, ?string $runId = null): void
{
    paySession()->thread()->record([new AssistantMessage('Payment.', [new ToolCall($id, 'pay', ['to' => $to], $callId)], [],
        $approval === null ? [] : [new ToolApprovalRequest($approval, $id)])], $runId);
}

/** What the application records while it uses Gemini: a call may take an id again there, as a result belongs to a call by the tool's name. */
function leftOutWhileOnGemini(Closure $record): void
{
    $provider = config('prism-harness.agent.provider');
    config()->set('prism-harness.agent.provider', 'gemini');
    try {
        $record();
    } finally {
        config()->set('prism-harness.agent.provider', $provider);
    }
}

/**
 * A step of the application under an id that an earlier step has, as the
 * application could store it while it used Gemini. It is written while a run
 * for another provider goes on, where record() refuses it, so it is put into
 * the table by hand.
 *
 * @param  array<string, mixed>  $content
 */
function leftOutStepByHand(string $id, string $callId, array $content = []): void
{
    $step = MessageMapper::toArray(new AssistantMessage('Payment.', [new ToolCall($id, 'pay', ['to' => 'CAROL'], $callId)], [Thread::HOST_ROW => true]));
    payStore('assistant', [...$step, 'additional_content' => [Thread::HOST_ROW => true, ...$content]]);
}

/** Such a step, with stored Anthropic content whose input is not that of its call. */
function leftOutStepOfOtherContent(string $id, string $callId): void
{
    leftOutStepByHand($id, $callId, [
        'content_blocks' => [['type' => 'text', 'text' => 'Payment.'], ['type' => 'tool_use', 'id' => $id, 'name' => 'pay', 'input' => ['to' => 'ERIN']]],
    ]);
}

/** The id of the run that is going on. */
function leftOutRunId(): string
{
    return DB::table('harness_thread_messages')->whereNotNull('run_id')->orderByDesc('position')->value('run_id');
}

/** Requests go to a provider the harness does not know: no two steps may share a call id there. */
function leftOutOnOwnProvider(): void
{
    config()->set('prism.providers.own', ['driver' => 'openai-compatible', 'url' => 'https://models.example/v1', 'api_key' => 'sk-test']);
    config()->set('prism-harness.agent.provider', 'own');
}

/** Recover the conversation and give how many steps are marked by then. */
function leftOutMarked(): int
{
    app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread());

    return DB::table('harness_thread_messages')->where('payload', 'like', '%"unreplayable"%')->count();
}

it('sends the first step with its own outcome when the later steps with its id are left out', function (string $answer, string $to, string $format): void {
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_1', 'call_0', $to, 'apr_0');
    match ($answer) {
        'refused' => paySession()->decide([new ToolApprovalResponse('apr_0', false, 'Stop.')]),
        'approved' => paySession()->decide([new ToolApprovalResponse('apr_0', true)]),
        'no answer' => null,
    };
    leftOutStep('fc_1', 'call_1', 'ALICE', 'apr_1');
    $this->during = static fn () => leftOutStep('fc_1', 'call_2', 'CAROL');
    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull();
    // Only an approved call runs, and it runs once.
    $paid = $answer === 'approved' ? [$to, 'ALICE'] : ['ALICE'];
    expect($this->paid)->toBe($paid);

    // Here a result belongs to a call by the call's own id. The later steps
    // take the first call's id, so they are left out, and so is the result of
    // the second one. The first call reads what became of that call itself.
    hostCallSentOn($this, $format);
    $own = ['refused' => 'Stop.', 'approved' => "PAID {$to}", 'no answer' => 'Tool call was not run because a later step replaced it'][$answer];
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_1', $own]])
            ->and($this->paid)->toBe($paid);
    }
})->with(['refused', 'approved', 'no answer'])
    ->with(['other arguments' => ['DAVE']])
    ->with(['OpenAI chat completions', 'Anthropic']);

// The later step asks again for the call of the first one, under another call
// id: it is no new call.
it('refuses an approval of a call recorded again, and sends the first step with its own outcome', function (string $answer, string $format): void {
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_1', 'call_0', 'ALICE', 'apr_0');
    match ($answer) {
        'refused' => paySession()->decide([new ToolApprovalResponse('apr_0', false, 'Stop.')]),
        'approved' => paySession()->decide([new ToolApprovalResponse('apr_0', true)]),
        'no answer', 'approved after that' => null,
    };
    leftOutStep('fc_1', 'call_1', 'ALICE', 'apr_1');
    $told = payAnswer('decide()', [['apr_1', true]]);
    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe(['apr_1' => 'not_waiting'])
        ->and($this->paid)->toBe($answer === 'approved' ? ['ALICE'] : []);

    // The first question still waits: its approval is accepted.
    if ($answer === 'approved after that') {
        expect(payAnswer('decide()', [['apr_0', true]]))->toBeNull()
            ->and($this->paid)->toBe(['ALICE']);
    }

    hostCallSentOn($this, $format);
    $own = ['refused' => 'Stop.', 'no answer' => 'Tool call was not run because a later step replaced it'][$answer] ?? 'PAID ALICE';
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_1', $own]])
            ->and($this->paid)->toBe(str_starts_with($answer, 'approved') ? ['ALICE'] : []);
    }
})->with(['refused', 'approved', 'no answer', 'approved after that'])
    ->with(['OpenAI chat completions', 'Anthropic']);

it('does not send the result of a step that is left out with a later call of the same id', function (): void {
    hostCallSentOn($this, 'OpenAI chat completions');
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_0', 'call_0', 'DAVE', 'apr_0');
    expect(payAnswer('decide()', [['apr_0', true]]))->toBeNull();
    leftOutStep('fc_1', 'call_0', 'ALICE', 'apr_1');
    $this->during = static fn () => leftOutStepByHand('fc_1', 'call_2');
    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull()
        ->and($this->paid)->toBe(['DAVE', 'ALICE']);

    // The second step has the first one's call id, so it is left out. The
    // third is sent, and nothing is stored of what its call gave.
    leftOutOnOwnProvider();
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_0', 'PAID DAVE'], ['fc_1', HOST_CALL_OPEN]])
            ->and($this->paid)->toBe(['DAVE', 'ALICE']);
    }
});

// A result of a step that is sent is not lost: the application gave the step
// behind it the id of the running run, and only the two later steps are left
// out. Each is marked on the format that cannot send it; Anthropic can send
// neither, the third because its stored content is not that of its call.
it('keeps the result of a step that is sent when the later step has the id of the same run', function (): void {
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_1', 'call_1', 'ALICE', 'apr_1');
    $this->during = static function (): void {
        leftOutStep('fc_1', 'call_2', 'CAROL', null, leftOutRunId());
        leftOutStepOfOtherContent('fc_2', 'call_1');
    };
    payAnswer('decide()', [['apr_1', true]]);
    expect($this->paid)->toBe(['ALICE']);

    hostCallSentOn($this, 'OpenAI chat completions');
    expect(leftOutMarked())->toBe(1);
    leftOutOnOwnProvider();
    expect(leftOutMarked())->toBe(2);

    hostCallSentOn($this, 'Anthropic');
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_1', 'PAID ALICE']])
            ->and($this->paid)->toBe(['ALICE']);
    }
});

// The later steps have the first call's id, so they are left out, and so is
// the result of the second one. The first call was refused and reads that.
it('does not send a result the application recorded with the id of a run to an earlier call that was refused', function (string $format): void {
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_1', 'call_0', 'ALICE', 'apr_0');
    paySession()->decide([new ToolApprovalResponse('apr_0', false, 'Stop.')]);
    leftOutWhileOnGemini(static function (): void {
        leftOutStep('fc_1', 'call_1', 'ALICE', null, 'R');
        leftOutStep('fc_1', 'call_2', 'CAROL', null, 'R');
        paySession()->thread()->record([new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ALICE'], 'PAID ALICE', 'call_1')])], 'R');
    });

    hostCallSentOn($this, $format);
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_1', 'Stop.']])
            ->and($this->paid)->toBe([]);
    }
})->with(['OpenAI chat completions', 'Anthropic']);

// The later step asks again for the call that was refused: its approval is
// refused, and nothing runs that could store a result.
it('refuses an approval of a refused call recorded again, and sends the first step with its denial', function (string $format): void {
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_1', 'call_0', 'ALICE', 'apr_0');
    paySession()->decide([new ToolApprovalResponse('apr_0', false, 'Stop.')]);
    leftOutStep('fc_1', 'call_1', 'ALICE', 'apr_1');
    $told = payAnswer('decide()', [['apr_1', true]]);
    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->code())->toBe('approval_not_pending')
        ->and($told->notRecorded)->toBe(['apr_1' => 'not_waiting'])
        ->and($this->paid)->toBe([]);

    hostCallSentOn($this, $format);
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_1', 'Stop.']])
            ->and($this->paid)->toBe([]);
    }
})->with(['OpenAI chat completions', 'Anthropic']);

// The same when a run stores the result, and the application gave the next
// step the id of that run. The first call pays someone else, so the second is
// a call of its own.
it('does not send the result a run stored behind two later steps to an earlier call that was refused', function (string $format): void {
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_1', 'call_0', 'DAVE', 'apr_0');
    paySession()->decide([new ToolApprovalResponse('apr_0', false, 'Stop.')]);
    leftOutStep('fc_1', 'call_1', 'ALICE', 'apr_1');
    $this->during = static function (): void {
        leftOutStep('fc_1', 'call_2', 'CAROL', null, leftOutRunId());
        leftOutStep('fc_1', 'call_3', 'CAROL');
    };
    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);

    hostCallSentOn($this, $format);
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_1', 'Stop.']])
            ->and($this->paid)->toBe(['ALICE']);
    }
})->with(['OpenAI chat completions', 'Anthropic']);

// A stored result without a call id does not say which of these calls it is
// of. The call that ran reads that it may have run, and does not run again.
it('does not run a call again whose result was stored without its call id', function (string $format): void {
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_1', 'call_1', 'ALICE', 'apr_1');
    $this->during = static function (): void {
        leftOutStep('fc_1', 'call_2', 'CAROL', null, leftOutRunId());
        leftOutStep('fc_1', 'call_3', 'CAROL');
    };
    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
    // Changed by hand: 0.26.11 stored some results this way, this version does not.
    $rows = DB::table('harness_thread_messages')->where('payload', 'like', '%PAID ALICE%')->get();
    expect($rows)->toHaveCount(1);
    $payload = json_decode((string) $rows[0]->payload, true);
    $payload['tool_results'][0]['tool_call_result_id'] = null;
    DB::table('harness_thread_messages')->where('id', $rows[0]->id)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);

    hostCallSentOn($this, $format);
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_1', HOST_CALL_OPEN]])
            ->and($this->paid)->toBe(['ALICE']);
    }
})->with(['OpenAI chat completions', 'Anthropic']);

// An answer counts for the call it was given for. The first call was answered
// and never started; the result of the second one, which is left out, is not
// taken for it.
it('carries out the answer to the first call when both later steps are left out', function (bool $approved): void {
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_1', 'call_0', 'DAVE', 'apr_0');
    // Stored as decide() stores it; then the process ends, and its run stays
    // begun. A test cannot end its own process inside decide().
    paySession()->thread()->recordDecisions(new ToolResultMessage([], [$approved ? new ToolApprovalResponse('apr_0', true) : new ToolApprovalResponse('apr_0', false, 'Stop.')]));
    paySession()->beginRun('run_gone', 'chat', 'openai', 'gpt-4o');
    leftOutStep('fc_1', 'call_1', 'ALICE', 'apr_1');

    // The run of the second call ends before its reply: with a reply behind
    // it, the first call would no longer wait.
    $run = RunContext::root('ended', new RunBudget(6, null, null, 10));
    $this->during = static function () use ($run): void {
        leftOutStepOfOtherContent('fc_2', 'call_1');
        $run->ledger->cancel();
    };
    try {
        paySession()->decide([new ToolApprovalResponse('apr_1', true)], $run);
    } catch (Throwable) {
        // The run was ended.
    }
    expect($this->paid)->toBe(['ALICE']);

    // Each later step is marked on the format that cannot send it. Anthropic
    // can send neither.
    hostCallSentOn($this, 'OpenAI chat completions');
    expect(leftOutMarked())->toBe(1);
    leftOutOnOwnProvider();
    expect(leftOutMarked())->toBe(2)
        ->and($this->paid)->toBe(['ALICE']);

    hostCallSentOn($this, 'Anthropic');
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_1', $approved ? 'PAID DAVE' : 'Stop.']])
            ->and($this->paid)->toBe($approved ? ['ALICE', 'DAVE'] : ['ALICE']);
    }
})->with(['approved' => [true], 'refused' => [false]]);

// Gemini pairs a result with its call by the tool's name, so it cannot send a
// step that has a call without a name. The result of that step is left out
// with it, and the later call of the same id and tool reads its own outcome.
it('does not send the result of a step with a nameless call to a later call on Gemini', function (): void {
    paySession()->thread()->record([new UserMessage('go'), new AssistantMessage('Payments.', [
        new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1'), new ToolCall('fc_9', '', [], 'call_9'),
    ], [], [new ToolApprovalRequest('apr_1', 'fc_1')])]);
    $this->during = static fn () => leftOutStep('fc_1', 'call_2', 'CAROL');
    payAnswer('decide()', [['apr_1', true]]);
    expect($this->paid)->toBe(['ALICE']);

    config()->set('prism.providers.gemini.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'gemini');
    config()->set('prism-harness.agent.model', 'gemini-3-pro');
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        $this->requests[] = json_decode((string) $request->body(), true);

        return Http::response(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'done']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]]);
    });
    expect(leftOutMarked())->toBe(1);

    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull();
        $read = [];
        foreach (array_merge(...array_column(end($this->requests)['contents'], 'parts')) as $part) {
            if (isset($part['functionCall'])) {
                $read[] = ['call', $part['functionCall']['args']['to']];
            } elseif (isset($part['functionResponse'])) {
                $read[] = ['result', json_decode($part['functionResponse']['response']['content'], true)];
            }
        }
        expect($read)->toBe([['call', 'CAROL'], ['result', HOST_CALL_OPEN]])
            ->and($this->paid)->toBe(['ALICE']);
    }
});

// A known limit, not what a reader would want. The README says: "the model
// reads `Tool call has no stored result, it may have run` for that call,
// although its result is stored. No call starts because of it, and the result
// stays in the thread."
it('reads that a call may have run when its step was left out on another format and is sent again', function (string $leftOut): void {
    hostCallSentOn($this, 'OpenAI chat completions');
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_0', 'call_0', 'DAVE', 'apr_0');
    expect(payAnswer('decide()', [['apr_0', true]]))->toBeNull();
    leftOutStep('fc_1', 'call_0', 'ALICE', 'apr_1');
    // Stored while the call runs, so the call's result lands behind this step.
    $this->during = static fn () => leftOutStep('fc_2', 'call_2', 'CAROL');
    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull()
        ->and($this->paid)->toBe(['DAVE', 'ALICE']);

    // The step of the second call has the first one's call id: here it is left out.
    leftOutOnOwnProvider();
    if ($leftOut === 'by recovery') {
        expect(leftOutMarked())->toBe(1);
    } else {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([['fc_0', 'PAID DAVE'], ['fc_2', HOST_CALL_OPEN]]);
    }

    // Chat Completions pairs by the call's own id, and can send it again. For
    // the third call nothing was ever stored.
    config()->set('prism-harness.agent.provider', 'openai');
    foreach (['next', 'again'] as $turn) {
        expect(hostCallNext())->toBeNull()
            ->and(hostCallRead($this))->toBe([
                ['fc_0', 'PAID DAVE'],
                ['fc_1', 'Tool call has no stored result, it may have run'],
                ['fc_2', HOST_CALL_OPEN],
            ])
            ->and($this->paid)->toBe(['DAVE', 'ALICE'])
            ->and(hostCallStored())->toContain(['fc_1', 'PAID ALICE']);
    }
})->with(['by recovery', 'at the start of a turn']);

// A denial stands wherever it is stored, also in a row that is not sent.
it('counts a denial in a row that is left out with its step', function (string $format): void {
    paySession()->thread()->record([new UserMessage('go')]);
    leftOutStep('fc_1', 'call_0', 'DAVE', 'apr_0');
    leftOutStep('fc_1', 'call_1', 'ALICE', 'apr_1');
    $this->during = static fn () => leftOutStep('fc_1', 'call_2', 'CAROL');
    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull();
    $rows = DB::table('harness_thread_messages')->where('payload', 'like', '%PAID ALICE%')->get();
    expect($rows)->toHaveCount(1);
    $payload = json_decode((string) $rows[0]->payload, true);
    $payload['tool_approval_responses'] = [['approval_id' => 'apr_0', 'approved' => false, 'reason' => 'Stop.']];
    DB::table('harness_thread_messages')->where('id', $rows[0]->id)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);

    hostCallSentOn($this, $format);
    expect(hostCallNext())->toBeNull()
        ->and(json_encode(end($this->requests)))->not->toContain('PAID ALICE')
        ->and(paySession()->thread()->recordedDecisions()['apr_0'] ?? null)->toBeFalse();

    // A yes given afterwards runs nothing, and the chat goes on.
    payAnswer('decide()', [['apr_0', true]]);
    expect($this->paid)->toBe(['ALICE'])
        ->and(hostCallNext())->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(paySession()->thread()->recordedDecisions()['apr_0'] ?? null)->toBeFalse();
})->with(['OpenAI chat completions', 'Anthropic']);
