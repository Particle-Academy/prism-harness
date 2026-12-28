<?php

declare(strict_types=1);

use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/AskedPayments.php';

// An application may carry out an approved call itself and record its result
// before any run has started the call. The call is done then: no later turn
// and no approval given again runs it, and the model reads the recorded
// result. Every assertion reads what was paid and what the model is told.

beforeEach(fn () => paySetUp($this));

/** Store an approval for every question, and run nothing. @param list<string> $ids */
function storeApprovalsFor(array $ids): void
{
    paySession()->thread()->recordDecisions(new ToolResultMessage([], array_map(static fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $ids)));
}

function recordedResult(): void
{
    paySession()->thread()->record([new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ALICE'], 'REAL', 'call_1')])]);
}

/** @param list<string> $ids */
function recordedGoOn(string $way, array $ids): void
{
    match ($way) {
        'a message' => paySession()->send('next'),
        'a message, streamed' => iterator_to_array(paySession()->stream('next'), false),
        'no message' => paySession()->send(''),
        'no message, streamed' => iterator_to_array(paySession()->stream(''), false),
        'the approval again' => payAnswer('decide()', array_map(static fn (string $id): array => [$id, true], $ids)),
        'the approval again, streamed' => payAnswer('streamDecision()', array_map(static fn (string $id): array => [$id, true], $ids)),
    };
}

dataset('recorded ways', ['a message', 'a message, streamed', 'no message', 'no message, streamed', 'the approval again', 'the approval again, streamed']);

it('does not run an approved call whose result the application recorded', function (string $way): void {
    $this->names = ['ALICE'];
    $ids = payAsk();
    storeApprovalsFor($ids);
    recordedResult();

    recordedGoOn($way, $ids);

    expect($this->paid)->toBe([]);

    paySession()->send('last');

    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => 'REAL']);
})->with('recorded ways');

it('runs only the other approved call when the application recorded the result of one', function (string $way): void {
    $ids = payAsk();
    storeApprovalsFor($ids);
    recordedResult();

    recordedGoOn($way, $ids);
    paySession()->send('last');

    expect($this->paid)->toBe(['BOB'])
        ->and(payTold($this))->toEqual(['call_1' => 'REAL', 'call_2' => 'PAID BOB']);
})->with('recorded ways');

it('runs the approved call once when no result was recorded', function (string $way): void {
    $this->names = ['ALICE'];
    $ids = payAsk();
    storeApprovalsFor($ids);

    recordedGoOn($way, $ids);
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);
})->with('recorded ways');
