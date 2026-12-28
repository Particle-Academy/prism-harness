<?php

declare(strict_types=1);

use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Models\Thread;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/AskedPayments.php';
require_once __DIR__.'/Support/EarlierApprovals.php';

// This version asks, and a worker of an earlier version stores the approval.
// What is stored behind it says whether the call can still run.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = ['ALICE'];
});

it('runs the call only when no start, result or denial is stored for it', function (Closure $then, array $paid, string $told): void {
    [$id] = payAsk();
    approvedByEarlierVersion($id);
    $then($id);

    iterator_to_array(paySession()->stream(''), false);
    paySession()->send('next');

    expect($this->paid)->toBe($paid)
        ->and(payTold($this))->toBe(['call_1' => $told]);
})->with([
    'nothing else' => [fn () => null, ['ALICE'], 'PAID ALICE'],
    'the start of the call' => [fn (string $id) => payStore('tool_result', Thread::startedPayload('fc_1', 'pay', $id, 2), 'run_f1bc9b8d8f0bc5f190de8af7'), [], 'Tool call has no stored result, it may have run'],
    'its result, recorded' => [fn () => paySession()->thread()->record([new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ALICE'], 'REAL', 'call_1')])]), [], 'REAL'],
    'a denial' => [fn (string $id) => payWhileHeld(function () use ($id): void {
        try {
            paySession()->deny($id, 'The tool has already run.');
        } catch (SessionLocked) {
            // The denial is stored before the turn that has to wait.
        }
    }), [], 'The tool has already run.'],
]);
