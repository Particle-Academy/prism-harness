<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\Sessions\Session;

require_once __DIR__.'/Support/AskedPayments.php';
require_once __DIR__.'/Support/TakingTurns.php';

// What one run reads of a conversation is its own, and what is stored
// meanwhile is seen before a result is stored.

beforeEach(fn () => paySetUp($this));

it('settles each conversation from its own rows when two runs take turns', function (): void {
    twoConversations($this, 'Ada', 'Bea');
    // As a turn does before it reads the conversation: the thread is looked up inside the reading.
    $settle = static fn (string $name): array => sessionOf($name)->thread()->readOnce(static fn (): array => [
        sessionOf($name)->thread()->recordedDecisions() !== [],
        sessionOf($name)->thread()->pausedStepPosition(),
        sessionOf($name)->thread()->recordedDecisions() !== [],
    ]);

    foreach (range(-3, 3) as $later) {
        expect(takingTurns([static fn (): array => $settle('Ada'), static fn (): array => $settle('Bea')], $later))->toBe([[true, 2, true], [false, 2, false]], "the second begins {$later} later");
    }
});

it('stores no second result when one is stored before the thread is locked', function (string $way): void {
    [$alice] = payAsk();
    $thread = paySession()->thread();
    if ($way === 'a reply follows the approval') {
        payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
        payStore('assistant', ['content' => 'Something else.', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []]);
    }
    if ($way === 'the calls share an id') {
        repeatTheId(paySession());
    }
    $stored = false;
    DB::connection()->beforeStartingTransaction(function () use (&$stored): void {
        if (! $stored) {
            $stored = true;
            // As another process stores it.
            payStore('tool_result', ['tool_results' => [['tool_call_id' => 'fc_1', 'tool_name' => 'pay', 'args' => ['to' => 'ALICE'], 'result' => 'FROM ANOTHER', 'tool_call_result_id' => 'call_1', 'artifacts' => []]], 'tool_approval_responses' => []]);
        }
    });

    match ($way) {
        'a reply follows the approval' => $thread->endCallsAMessageFollowed('run_now'),
        'the tool is offered no more' => $thread->endRequestedCallsNotOffered(static fn (string $name): string => Thread::NOT_OFFERED_RESULT, 'run_now'),
        'the calls share an id' => $thread->endRepeatedIdStep(Session::REPEATED_CALL_ID_REASON, 'run_now'),
    };

    $results = [];
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] as $result) {
            $results[] = [$result['tool_call_id'], $result['result']];
        }
    }
    expect($stored)->toBeTrue()
        ->and($results)->toBe(match ($way) {
            'a reply follows the approval' => [['fc_1', 'FROM ANOTHER']],
            'the tool is offered no more' => [['fc_1', 'FROM ANOTHER'], ['fc_2', Thread::NOT_OFFERED_RESULT]],
            'the calls share an id' => [['fc_1', 'FROM ANOTHER'], ['fc_1', Session::REPEATED_CALL_ID_REASON]],
        });
})->with(['a reply follows the approval', 'the tool is offered no more', 'the calls share an id']);

it('marks a step once when another process marks it before the thread is locked', function (): void {
    payAsk();
    repeatTheId(paySession());
    $thread = paySession()->thread();
    $stored = false;
    DB::connection()->beforeStartingTransaction(function () use (&$stored): void {
        if (! $stored) {
            $stored = true;
            paySession()->thread()->recoverRepeatedIdStepsInRun();
        }
    });

    $thread->recoverRepeatedIdStepsInRun();

    expect($stored)->toBeTrue()
        ->and(DB::table('harness_thread_messages')->where('payload', 'like', '%"unreplayable"%')->count())->toBe(1);
});
