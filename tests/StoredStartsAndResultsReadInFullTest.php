<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Support/AskedPayments.php';

// One step asks for two calls, fc_1 pays ALICE and fc_2 pays BOB, and both are
// approved. Then a row is stored that says something about them in a form of
// its own. A call it can be about does not run; any other runs.

beforeEach(fn () => paySetUp($this));

/** Ask for both calls, approve both, store the rows and let the next turn go on. The rows get the two approval ids and the position of the step. */
function readInFull(Closure $rows): void
{
    [$alice, $bob] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true], [$bob, true]]));
    $step = (int) DB::table('harness_thread_messages')->where('type', 'assistant')->max('position');
    foreach ($rows($alice, $bob, $step) as [$type, $payload]) {
        payStore($type, $payload, isset($payload['harness_started']) ? 'run_other' : null);
    }
    try {
        iterator_to_array(paySession()->stream(''), false);
    } catch (Throwable $refused) {
        test()->refused = $refused;
    }
}

/** A stored start of a call under an approval, with what else the row holds. */
function startOf(string $call, string $approval, int $step, array $more = []): array
{
    return ['tool_result', ['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => ['tool_call_id' => $call, 'tool_name' => 'pay', 'approval_id' => $approval], 'harness_answers_step' => ['position' => $step], ...$more]];
}

/** The result of the call that pays ALICE, as record() stores it. */
function resultOfAlice(): array
{
    return ['tool_call_id' => 'fc_1', 'tool_name' => 'pay', 'args' => ['to' => 'ALICE'], 'result' => 'FROM THE APP', 'tool_call_result_id' => 'call_1', 'artifacts' => []];
}

it('runs only the calls that no stored row can be about', function (Closure $rows, array $paid): void {
    $this->refused = null;
    readInFull($rows);

    // This format pairs a result by its call's id, so their order says nothing.
    $told = array_keys(payTold($this));
    sort($told);
    expect($this->paid)->toBe($paid)
        ->and($this->refused)->toBeNull()
        ->and($told)->toBe(['call_1', 'call_2']);
})->with([
    'a start of the first call' => [fn (string $alice, string $bob, int $step): array => [startOf('fc_1', $alice, $step)], ['BOB']],
    'a start of the first call under the approval of the second' => [fn (string $alice, string $bob, int $step): array => [startOf('fc_1', $bob, $step)], []],
    'a start of the second call under the approval of the first' => [fn (string $alice, string $bob, int $step): array => [startOf('fc_2', $alice, $step)], []],
    'a start of the first call that also holds a denial of the second' => [fn (string $alice, string $bob, int $step): array => [startOf('fc_1', $alice, $step, ['approval_id' => $bob, 'approved' => false])], []],
    'a row with the key of a recovery and a denial of the second call' => [fn (string $alice, string $bob, int $step): array => [['tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $bob, 'approved' => false, 'reason' => null]], 'recovery_denial' => ['code' => 'other']]]], ['ALICE']],
    'a result of the first call and one beside the list that names no call' => [fn (): array => [['tool_result', ['tool_results' => [resultOfAlice()], 'tool_approval_responses' => [], 'result' => 'ok']]], []],
    'a result of the first call and an empty one beside the list' => [fn (): array => [['tool_result', ['tool_results' => [resultOfAlice()], 'tool_approval_responses' => [], 'result' => null]]], ['BOB']],
    'a result beside no list that names no call' => [fn (): array => [['tool_result', ['result' => 'ok']]], []],
    'a result beside no list that names the first call' => [fn (): array => [['tool_result', [...resultOfAlice()]]], ['BOB']],
    'an approval of the first call beside no list' => [fn (string $alice): array => [['tool_result', ['approval_id' => $alice, 'approved' => true]]], ['ALICE', 'BOB']],
]);
