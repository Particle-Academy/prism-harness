<?php

declare(strict_types=1);

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;

require_once __DIR__.'/Support/AskedPayments.php';

// A conversation in which every earlier call was stored as not run, and one in
// which every call has the same id. Twice as long costs about twice the work,
// and no more queries.

/** Counts each look at a column of a stored row, and gives the value as before. */
final class CountedRead implements CastsAttributes
{
    public static int $looks = 0;

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        self::$looks++;

        return $key === 'payload' ? json_decode((string) $value, true) : $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $key === 'payload' ? json_encode($value) : $value;
    }
}

beforeEach(fn () => paySetUp($this));

/** @return array{0: string, 1: array<string, mixed>} a step that calls `$tool` under `$id` and asks for it */
function outcomesStep(string $id, string $tool, int $at): array
{
    return ['assistant', ['content' => '', 'tool_calls' => [['id' => $id, 'name' => $tool, 'arguments' => ['to' => "P{$at}"], 'result_id' => $id, 'reasoning_id' => null, 'reasoning_summary' => null]],
        'additional_content' => [], 'tool_approval_requests' => [['approval_id' => "apr_{$at}", 'tool_call_id' => $id, 'arguments_format' => 1]]]];
}

/** @return array{0: string, 1: array<string, mixed>} a result of the application, or with `$more` one of the harness */
function outcomesResult(string $id, int $at, string $result, array $more = []): array
{
    return ['tool_result', ['tool_results' => [['tool_call_id' => $id, 'tool_name' => 'pay', 'args' => ['to' => "P{$at}"], 'result' => $result, 'tool_call_result_id' => $id, 'artifacts' => []]], 'tool_approval_responses' => [], ...$more]];
}

/** @return list<array{0: string, 1: array<string, mixed>}> the rows of a conversation of `$steps` steps */
function outcomesChat(int $steps, bool $oneId): array
{
    $rows = [];
    foreach (range(1, $steps) as $i) {
        $id = $oneId ? 'c1' : "c{$i}";
        $rows[] = outcomesStep($id, 'pay', $i);
        $rows[] = $oneId ? outcomesResult($id, $i, 'PAID') : outcomesResult($id, $i, 'Tool call was not run because a later step replaced it', ['harness_replaced' => ['approval_ids' => ["apr_{$i}"]], 'harness_new_outcomes' => true]);
    }

    // The result of the first call lies behind a later step with its id and another tool.
    return $oneId ? $rows : [...$rows, outcomesStep('c1', 'ship', $steps + 1), outcomesResult('c1', 1, 'FROM THE APP')];
}

/** @return array{0: int, 1: int} the looks at stored rows and the queries it takes to make the conversation ready to send */
function outcomesCost(int $steps, bool $oneId): array
{
    config()->set('prism-harness.agent.provider', 'gemini');
    DB::table('harness_thread_messages')->delete();
    $thread = paySession()->thread();
    $rows = [];
    foreach (outcomesChat($steps, $oneId) as [$type, $payload]) {
        $rows[] = ['thread_id' => $thread->getKey(), 'position' => count($rows) + 1, 'type' => $type, 'run_id' => null, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()];
    }
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table('harness_thread_messages')->insert($chunk);
    }
    ThreadMessage::retrieved(static function (ThreadMessage $row): void {
        $row->mergeCasts(['type' => CountedRead::class, 'payload' => CountedRead::class]);
    });
    $thread = Thread::query()->findOrFail($thread->getKey());
    CountedRead::$looks = 0;
    DB::flushQueryLog();
    DB::enableQueryLog();
    $sent = $thread->historyToSend();
    $queries = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'harness_thread_messages')));
    DB::disableQueryLog();
    $looks = CountedRead::$looks;
    ThreadMessage::flushEventListeners();

    expect(count($sent))->toBeGreaterThanOrEqual(2 * $steps);

    return [$looks, $queries];
}

it('makes a conversation with many replaced or same named calls ready to send at a cost that grows with its length', function (bool $oneId): void {
    [$short, $asked] = outcomesCost(200, $oneId);
    [$long, $askedLong] = outcomesCost(400, $oneId);

    // The type and the payload of each of the short one's 400 rows are looked at.
    expect($short)->toBeGreaterThanOrEqual(800)
        ->and($long)->toBeLessThanOrEqual((int) (2.5 * $short), "{$short} looks for 200 steps, {$long} for 400")
        ->and($askedLong)->toBe($asked, "{$asked} queries for 200 steps, {$askedLong} for 400");
})->with(['every earlier call was stored as not run' => [false], 'every call has the same id' => [true]]);
