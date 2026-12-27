<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;

require_once __DIR__.'/Support/AskedPayments.php';

// Reading how far the approvals of a conversation are costs about twice as
// much when the conversation is twice as long. Counted are the queries and
// the rows read from the table, not seconds.

beforeEach(fn () => paySetUp($this));

/** @return array{queries: int, rows: int} what reading a conversation of `$steps` steps costs */
function stepsCost(int $steps, string $form): array
{
    DB::table('harness_thread_messages')->delete();
    $thread = paySession()->thread();
    $rows = [];
    $add = function (string $type, array $payload) use (&$rows, $thread): int {
        $rows[] = ['thread_id' => $thread->getKey(), 'position' => count($rows) + 1, 'type' => $type, 'run_id' => 'run_1', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()];

        return count($rows);
    };
    $late = [];
    for ($i = 1; $i <= $steps; $i++) {
        $at = $add('assistant', ['content' => '', 'tool_calls' => [['id' => "fc_{$i}", 'name' => 'pay', 'arguments' => ['to' => 'ALICE'], 'result_id' => "call_{$i}", 'reasoning_id' => null, 'reasoning_summary' => null]],
            'additional_content' => [], 'tool_approval_requests' => [['approval_id' => "apr_{$i}", 'tool_call_id' => "fc_{$i}", 'arguments_format' => 1]], 'harness_records_starts' => true]);
        $result = ['tool_results' => [['tool_call_id' => "fc_{$i}", 'tool_name' => 'pay', 'args' => ['to' => 'ALICE'], 'result' => 'PAID', 'tool_call_result_id' => "call_{$i}", 'artifacts' => []]], 'tool_approval_responses' => []];
        if ($form !== 'no row names its step') {
            $result['harness_answers_step'] = ['position' => $at];
        }
        if ($form === 'each result one step late') {
            [$late, $result] = [$result, $late];
        } elseif ($form === 'all results at the end') {
            $late[] = $result;
            $result = [];
        }
        if ($result !== []) {
            $add('tool_result', $result);
        }
    }
    foreach ($form === 'all results at the end' ? $late : ($form === 'each result one step late' ? [$late] : []) as $result) {
        $add('tool_result', $result);
    }
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table('harness_thread_messages')->insert($chunk);
    }
    $thread = Thread::query()->findOrFail($thread->getKey());
    $read = 0;
    ThreadMessage::retrieved(function () use (&$read): void {
        $read++;
    });
    DB::flushQueryLog();
    DB::enableQueryLog();
    $states = $thread->approvalStates();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    ThreadMessage::flushEventListeners();

    expect($states)->toHaveCount($steps)
        ->and(array_unique(array_map(static fn (array $asked): string => $asked[0]['state'], $states)))->toBe(['apr_1' => 'answered']);

    return ['queries' => $queries, 'rows' => $read];
}

it('reads a conversation twice as long with at most two and a half times the work', function (string $form): void {
    $short = stepsCost(200, $form);
    $long = stepsCost(400, $form);

    expect($short['rows'])->toBeGreaterThanOrEqual(400)
        ->and($long['rows'])->toBeLessThanOrEqual((int) (2.5 * $short['rows']))
        ->and($long['queries'])->toBeLessThanOrEqual((int) (2.5 * $short['queries']));
})->with(['no row names its step', 'each result right behind its step', 'each result one step late']);

/**
 * What it costs to read, and then to answer, `$calls` open questions behind a
 * conversation of `$steps` answered steps.
 *
 * @return array{read: int, answered: int, queries: int} rows read for the states, and rows and queries for the whole answer
 */
function questionsCost(object $test, int $steps, int $calls): array
{
    DB::table('harness_thread_messages')->delete();
    $test->paid = $test->requests = $test->names = [];
    $thread = paySession()->thread();
    $rows = [];
    $add = function (string $type, array $payload) use (&$rows, $thread): void {
        $rows[] = ['thread_id' => $thread->getKey(), 'position' => count($rows) + 1, 'type' => $type, 'run_id' => 'run_1', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()];
    };
    $call = static fn (string $id): array => ['id' => "fc_{$id}", 'name' => 'pay', 'arguments' => ['to' => 'ALICE'], 'result_id' => "call_{$id}", 'reasoning_id' => null, 'reasoning_summary' => null];
    $step = static fn (array $ids): array => ['content' => '', 'tool_calls' => array_map($call, $ids), 'additional_content' => [], 'harness_records_starts' => true, 'harness_tool_names' => ['pay'],
        'tool_approval_requests' => array_map(static fn (string $id): array => ['approval_id' => "apr_{$id}", 'tool_call_id' => "fc_{$id}", 'arguments_format' => 1], $ids)];
    for ($i = 1; $i <= $steps; $i++) {
        $add('assistant', $step(["old_{$i}"]));
        $add('tool_result', ['tool_results' => [['tool_call_id' => "fc_old_{$i}", 'tool_name' => 'pay', 'args' => ['to' => 'ALICE'], 'result' => 'PAID', 'tool_call_result_id' => "call_old_{$i}", 'artifacts' => []]], 'tool_approval_responses' => [], 'harness_answers_step' => ['position' => 2 * $i - 1]]);
    }
    $ids = array_map(static fn (int $i): string => "new_{$i}", range(1, $calls));
    // The provider asks for the last step after a message of the user.
    $add('user', ['content' => 'go', 'additional_content' => []]);
    $add('assistant', $step($ids));
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table('harness_thread_messages')->insert($chunk);
    }
    $thread = Thread::query()->findOrFail($thread->getKey());
    $count = 0;
    ThreadMessage::retrieved(function () use (&$count): void {
        $count++;
    });
    $states = $thread->approvalStates();
    [$read, $count] = [$count, 0];
    DB::flushQueryLog();
    DB::enableQueryLog();
    $told = payAnswer('decide()', array_map(static fn (string $id): array => ["apr_{$id}", true], $ids));
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    ThreadMessage::flushEventListeners();

    expect($states)->toHaveCount($steps + $calls)
        ->and($told)->toBeNull()
        ->and($test->paid)->toHaveCount($calls);

    return ['read' => $read, 'answered' => $count, 'queries' => $queries];
}

it('answers twice as many questions, or in a conversation twice as long, with at most two and a half times the work', function (): void {
    $base = questionsCost($this, 100, 5);
    $cost = ['100 steps, 5 questions' => $base];
    foreach ([[100, 10], [200, 5], [200, 10]] as [$steps, $calls]) {
        $cost["{$steps} steps, {$calls} questions"] = questionsCost($this, $steps, $calls);
    }
    $numbers = json_encode($cost, JSON_THROW_ON_ERROR);
    if (is_string($file = getenv('COST_NUMBERS')) && $file !== '') {
        file_put_contents($file, $numbers."\n", FILE_APPEND);
    }

    foreach (['read', 'answered', 'queries'] as $what) {
        expect($cost['100 steps, 10 questions'][$what])->toBeLessThanOrEqual((int) (2.5 * $base[$what]), "{$what}, twice the questions: {$numbers}")
            ->and($cost['200 steps, 5 questions'][$what])->toBeLessThanOrEqual((int) (2.5 * $base[$what]), "{$what}, twice the steps: {$numbers}")
            ->and($cost['200 steps, 10 questions'][$what])->toBeLessThanOrEqual((int) (6.25 * $base[$what]), "{$what}, both twice: {$numbers}");
    }
});
