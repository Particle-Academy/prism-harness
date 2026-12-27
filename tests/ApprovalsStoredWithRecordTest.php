<?php

declare(strict_types=1);

use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';
require_once __DIR__.'/Support/EarlierApprovals.php';

// An application stores an approval itself, with record() on the thread. It
// counts for the question it names when that question stands before it.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = ['ALICE'];
});

function recordAnswer(string $id): void
{
    paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($id, true)])]);
}

/** A step the application stores itself, asking for the call that pays ALICE. */
function recordAsk(string $approval = 'apr_own'): string
{
    paySession()->thread()->record([new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1')], [], [new ToolApprovalRequest($approval, 'fc_1')])]);
    test()->names = [];

    return $approval;
}

/** The turn that asks for the call that pays ALICE, in the rows 0.26.11 stored for it. */
function askedByEarlierVersion(): string
{
    payStore('user', ['content' => 'go', 'additional_content' => [], 'additional_attributes' => []], 'run_f1bc9b8d8f0bc5f190de8af7');
    payStore('assistant', [
        'content' => '',
        'tool_calls' => [['id' => 'fc_1', 'name' => 'pay', 'arguments' => '{"to":"ALICE"}', 'result_id' => 'call_1', 'reasoning_id' => null, 'reasoning_summary' => null]],
        'additional_content' => ['reasoningSummaries' => [], 'output_items' => [['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => '{"to":"ALICE"}']]],
        'tool_approval_requests' => [['approval_id' => 'apr_01MAQK1PR4BYNQ4VQYNNCZBJDD', 'tool_call_id' => 'fc_1', 'arguments_format' => 1]],
        'harness_tool_names' => ['pay'],
    ], 'run_f1bc9b8d8f0bc5f190de8af7');
    test()->names = [];

    return 'apr_01MAQK1PR4BYNQ4VQYNNCZBJDD';
}

function answerWhileHeld(string $id): void
{
    payWhileHeld(fn () => payAnswer('decide()', [[$id, true]]));
}

it('runs the call as often as the approvals stored for it say', function (Closure $steps, array $paid): void {
    $steps();
    iterator_to_array(paySession()->stream(''), false);
    expect($this->paid)->toBe($paid);

    paySession()->send('next');
    expect($this->paid)->toBe($paid);
})->with([
    'step of a run, record()' => [fn () => recordAnswer(payAsk()[0]), ['ALICE']],
    'step of a run, decide() then record()' => [function (): void {
        [$id] = payAsk();
        answerWhileHeld($id);
        recordAnswer($id);
    }, ['ALICE']],
    'step of a run, record() then decide()' => [function (): void {
        [$id] = payAsk();
        recordAnswer($id);
        answerWhileHeld($id);
    }, ['ALICE']],
    'step of the application, record()' => [fn () => recordAnswer(recordAsk()), []],
    'step of the application, record() then decide()' => [function (): void {
        $id = recordAsk();
        recordAnswer($id);
        answerWhileHeld($id);
    }, ['ALICE']],
    'step of a run of 0.26.11, record()' => [fn () => recordAnswer(askedByEarlierVersion()), []],
    'step of a run of 0.26.11, record() then decide()' => [function (): void {
        $id = askedByEarlierVersion();
        recordAnswer($id);
        answerWhileHeld($id);
    }, ['ALICE']],
    'step of the application, decide() of 0.26.11' => [fn () => approvedByEarlierVersion(recordAsk()), []],
    'step of a run of 0.26.11, decide() of 0.26.11' => [fn () => approvedByEarlierVersion(askedByEarlierVersion()), []],
    'step of a run, record() under an id nobody was asked about' => [function (): void {
        payAsk();
        recordAnswer('apr_nobody');
    }, []],
    'record() before its question' => [function (): void {
        paySession()->thread()->record([new UserMessage('go')]);
        recordAnswer('apr_own');
        recordAsk();
    }, []],
]);

it('uses an approval stored with record() in the next turn, also when that turn answers another call of the step', function (string $turn, array $paid): void {
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    recordAnswer($alice);

    match ($turn) {
        'send()' => paySession()->send(''),
        'stream()' => iterator_to_array(paySession()->stream(''), false),
        default => expect(payAnswer($turn, [[$bob, true]]))->toBeNull(),
    };
    expect($this->paid)->toBe($paid);

    paySession()->send('next');
    expect($this->paid)->toBe($paid);
})->with([
    'send()' => ['send()', ['ALICE']],
    'stream()' => ['stream()', ['ALICE']],
    'decide()' => ['decide()', ['ALICE', 'BOB']],
    'streamDecision()' => ['streamDecision()', ['ALICE', 'BOB']],
]);

it('tells the model that a call asked for by an earlier version may have run', function (): void {
    recordAnswer(askedByEarlierVersion());

    paySession()->send('next');

    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => 'Tool call has no stored result, it may have run']);
});

it('stores an approval for a question nobody asked, without an error', function (): void {
    payAsk();
    recordAnswer('apr_nobody');

    expect(payStored())->toBe([['apr_nobody', true]]);
});
