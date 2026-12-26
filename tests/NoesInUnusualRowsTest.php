<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Support/AskedPayments.php';

// One step asks for two calls, fc_1 pays ALICE and fc_2 pays BOB. A stored no
// stops its call wherever it lies: also in a row with a key that only recovery
// writes, and before the approval as well as after it.

beforeEach(fn () => paySetUp($this));

/** A row with a no to `$approval` and, as recovery writes them, the keys in `$keys`. */
function noWithKeys(string $approval, array $keys): array
{
    return ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $approval, 'approved' => false, 'reason' => null]], ...$keys];
}

/** The keys of a row recovery writes for the step at `$step`. */
function keysOfRecovery(int $step, string $reason = 'repeated_call_id'): array
{
    return ['harness_answers_step' => ['position' => $step], 'recovery_denial' => ['code' => 'recovered_unreplayable'],
        'unreplayable' => ['reason' => $reason, 'recovered_at' => '2026-01-01T00:00:00.000000Z', 'position' => $step], 'harness' => true];
}

it('does not run a call whose no lies in a row with a key of recovery, in this turn or the next', function (Closure $keys, bool $first): void {
    [$alice, $bob] = payAsk();
    $step = (int) DB::table('harness_thread_messages')->where('type', 'assistant')->max('position');
    $yes = [[$alice, true], [$bob, true]];
    if (! $first) {
        payWhileHeld(fn () => payAnswer('decide()', $yes));
    }
    $rows = $keys($step);
    foreach ($rows as $at => $row) {
        // Only the last row holds the no.
        payStore('tool_result', $at === array_key_last($rows) ? noWithKeys($bob, $row) : ['tool_results' => [], 'tool_approval_responses' => [], ...$row]);
    }
    if ($first) {
        payAnswer('decide()', $yes);
    } else {
        iterator_to_array(paySession()->stream(''), false);
    }
    expect($this->paid)->toBe(['ALICE']);

    paySession()->send('again');
    expect($this->paid)->toBe(['ALICE']);
})->with([
    'the code of a denial alone' => [fn (int $step): array => [['recovery_denial' => ['code' => 'recovered_unreplayable']]]],
    'a mark that is a text' => [fn (int $step): array => [['unreplayable' => 'yes']]],
    'a mark that names no step' => [fn (int $step): array => [['unreplayable' => ['reason' => 'repeated_call_id']]]],
    'a mark that names the step, and no origin' => [fn (int $step): array => [['unreplayable' => ['reason' => 'repeated_call_id', 'position' => $step]]]],
    'every key, for a row that is no step' => [fn (int $step): array => [keysOfRecovery($step - 1)]],
    'every key, for a step that does not exist' => [fn (int $step): array => [keysOfRecovery($step + 50)]],
    'every key, with a reason recovery does not have' => [fn (int $step): array => [keysOfRecovery($step, 'other')]],
    'every key, for the step itself' => [fn (int $step): array => [keysOfRecovery($step)]],
    'every key, in a second row for the step' => [fn (int $step): array => [keysOfRecovery($step), keysOfRecovery($step)]],
])->with(['before the approval' => [true], 'after it' => [false]]);

it('tells the model that both calls may have run when a stored start names one under the approval of the other', function (string $call, int $of): void {
    $approvals = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$approvals[0], true], [$approvals[1], true]]));
    $step = (int) DB::table('harness_thread_messages')->where('type', 'assistant')->max('position');
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => ['tool_call_id' => $call, 'tool_name' => 'pay', 'approval_id' => $approvals[$of]], 'harness_answers_step' => ['position' => $step]], 'run_other');

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe([])
            ->and(payTold($this))->toEqual(['call_1' => 'Tool call has no stored result, it may have run', 'call_2' => 'Tool call has no stored result, it may have run']);
    }
})->with(['the first call' => ['fc_1', 1], 'the second call' => ['fc_2', 0]]);

it('does not run a call after a no with a space behind the id of its question that is sent with the approval or as a stream', function (string $way, string $order): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    $no = [$alice.' ', false];
    if ($order === 'after the approval') {
        payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
    }

    $told = payAnswer($way, match ($order) {
        'beside it, the no first' => [$no, [$alice, true]],
        'beside it, the approval first' => [[$alice, true], $no],
        default => [$no],
    });
    if ($order === 'before the approval') {
        payAnswer('decide()', [[$alice, true]]);
    }
    paySession()->send('next');

    expect($this->paid)->toBe([])->and($told)->toBeNull();
})->with(['decide()', 'streamDecision()'])->with(['before the approval', 'after the approval', 'beside it, the no first', 'beside it, the approval first']);
