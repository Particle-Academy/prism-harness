<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';

// Recovery denies the questions of a step that cannot be sent. The application
// then deletes that step and stores a corrected copy, whose question has the
// same approval id, and a yes for it. docs/recovering-threads.md: "The denials
// recovery recorded stand for good", and of a row of recovery that names no
// step any more: "nothing in it is read except a denial, which still stops its
// call."

beforeEach(function (): void {
    paySetUp($this);
    $this->names = [];
});

dataset('denied step kinds', ['a step of the harness', 'a step of the application']);

/** Two calls under one id, so that recovery marks the step and denies apr_1 and apr_2. */
function deniedStepBroken(string $kind): void
{
    payStore('user', ['content' => 'go']);
    $step = new AssistantMessage('Payments.', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1'), new ToolCall('fc_1', 'pay', ['to' => 'BOB'], 'call_1')],
        $kind === 'a step of the harness' ? [] : [Thread::HOST_ROW => true], [new ToolApprovalRequest('apr_1', 'fc_1'), new ToolApprovalRequest('apr_2', 'fc_1')]);
    payStore('assistant', [...MessageMapper::toArray($step), 'harness_tool_names' => ['pay'], ...($kind === 'a step of the harness' ? ['harness_records_starts' => true] : [])]);

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread()))->not->toBe([]);
    $row = json_decode((string) DB::table('harness_thread_messages')->orderByDesc('position')->value('payload'), true);
    expect(array_map(static fn (array $answer): array => [$answer['approval_id'], $answer['approved']], $row['tool_approval_responses']))
        ->toBe([['apr_1', false], ['apr_2', false]]);
}

/** The corrected step: one call for ALICE, asked about under apr_1. */
function deniedStepCorrected(string $kind): void
{
    $step = new AssistantMessage('Payment.', [new ToolCall('fc_3', 'pay', ['to' => 'ALICE'], 'call_3')], [], [new ToolApprovalRequest('apr_1', 'fc_3')]);
    if ($kind === 'a step of the application') {
        paySession()->thread()->record([$step]);

        return;
    }
    // As the harness's own row lies in the table.
    payStore('assistant', [...MessageMapper::toArray($step), 'harness_tool_names' => ['pay'], 'harness_records_starts' => true]);
}

/** A yes for apr_1, stored past approve() and decide(). */
function deniedStepYes(string $way): void
{
    $yes = new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]);
    $way === 'record()' ? paySession()->thread()->record([$yes]) : paySession()->thread()->recordDecisions($yes);
}

it('does not run a call whose approval id recovery denied, after the denied step was deleted', function (string $kind, string $way): void {
    deniedStepBroken($kind);
    expect(DB::table('harness_thread_messages')->where('type', 'assistant')->delete())->toBe(1);
    deniedStepCorrected($kind);
    deniedStepYes($way);

    foreach (['', 'next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe([])
            ->and(payTold($this)['call_3'])->toBe('User denied tool execution');
    }
})->with([
    'a step of the harness, the yes through record()' => ['a step of the harness', 'record()'],
    'a step of the application, the yes through record()' => ['a step of the application', 'record()'],
    'a step of the application, the yes through recordDecisions()' => ['a step of the application', 'recordDecisions()'],
]);

// Which text the call reads here is not asked: only that it does not run and
// that the conversation goes on.
it('does not run it either while the denied step is still stored', function (string $kind): void {
    deniedStepBroken($kind);
    deniedStepCorrected($kind);
    deniedStepYes($kind === 'a step of the harness' ? 'record()' : 'recordDecisions()');

    foreach (['', 'next'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe([])
            ->and(payTold($this))->toHaveKey('call_3');
    }
})->with('denied step kinds');

// README: "On resume the harness runs the approved calls that have no stored
// result and no stored start." With no denial stored, a yes for a step of the
// application runs its call only when it is marked as the harness marks it.
it('runs the same call once when nothing was denied before', function (string $kind): void {
    payStore('user', ['content' => 'go']);
    deniedStepCorrected($kind);
    deniedStepYes($kind === 'a step of the harness' ? 'record()' : 'recordDecisions()');

    foreach (['', 'next'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe(['ALICE'])
            ->and(payTold($this)['call_3'])->toBe('PAID ALICE');
    }
})->with('denied step kinds');

// An approval id names one question of a conversation. A later question under
// the same id runs nothing, whatever the answer to the first one was.
it('runs no call of a later step that uses the approval id of an earlier one again', function (bool $first, string $way): void {
    paySession()->thread()->record([new UserMessage('go'), new AssistantMessage('Payment.', [new ToolCall('fc_1', 'pay', ['to' => 'BOB'], 'call_1')], [], [new ToolApprovalRequest('apr_1', 'fc_1')])]);
    expect(payAnswer('decide()', [['apr_1', $first]]))->toBeNull();
    $paid = $first ? ['BOB'] : [];
    expect($this->paid)->toBe($paid);

    deniedStepCorrected('a step of the application');
    if ($way === 'decide()') {
        // What it tells the caller is not asked here.
        payAnswer('decide()', [['apr_1', true]]);
    } else {
        deniedStepYes('recordDecisions()');
        paySession()->send('');
    }
    paySession()->send('next');

    expect($this->paid)->toBe($paid)
        ->and(payTold($this))->toHaveKey('call_3');
})->with(['after a yes' => [true], 'after a no' => [false]])->with(['decide()', 'recordDecisions()']);
