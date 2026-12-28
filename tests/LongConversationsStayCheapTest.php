<?php

declare(strict_types=1);

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;

require_once __DIR__.'/Support/AskedPayments.php';

// Every send reads the whole conversation. One twice as long costs about
// twice the work, not four times. Counted is how often the type and the
// payload of a stored row are looked at, not seconds and not rows read.

/** Counts each look at a column of a stored row, and gives the value as before. */
final class CountedLook implements CastsAttributes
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

/** The looks at stored rows it takes to make the history of a conversation of `$steps` answered steps ready to send. */
function looksToSend(int $steps, string $provider, string $by): int
{
    config()->set('prism-harness.agent.provider', $provider);
    DB::table('harness_thread_messages')->delete();
    $thread = paySession()->thread();
    $rows = [];
    foreach (range(1, $steps) as $i) {
        $result = ['tool_results' => [['tool_call_id' => "fc_{$i}", 'tool_name' => 'pay', 'args' => ['to' => 'ALICE'], 'result' => 'PAID', 'tool_call_result_id' => "call_{$i}", 'artifacts' => []]], 'tool_approval_responses' => []];
        foreach ([
            ['assistant', ['content' => '', 'tool_calls' => [['id' => "fc_{$i}", 'name' => 'pay', 'arguments' => ['to' => 'ALICE'], 'result_id' => "call_{$i}", 'reasoning_id' => null, 'reasoning_summary' => null]], 'additional_content' => [], 'tool_approval_requests' => []]],
            ['tool_result', $by === 'the harness' ? [...$result, 'harness_answers_step' => ['position' => 2 * $i - 1]] : $result],
        ] as [$type, $payload]) {
            $rows[] = ['thread_id' => $thread->getKey(), 'position' => count($rows) + 1, 'type' => $type, 'run_id' => 'run_1', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()];
        }
    }
    foreach (array_chunk($rows, 50) as $chunk) {
        DB::table('harness_thread_messages')->insert($chunk);
    }
    ThreadMessage::retrieved(static function (ThreadMessage $row): void {
        $row->mergeCasts(['type' => CountedLook::class, 'payload' => CountedLook::class]);
    });
    CountedLook::$looks = 0;
    $sent = Thread::query()->findOrFail($thread->getKey())->historyToSend();
    $looks = CountedLook::$looks;
    ThreadMessage::flushEventListeners();

    expect($sent)->toHaveCount(2 * $steps);

    return $looks;
}

it('makes a conversation twice as long ready to send with at most two and a half times the work', function (string $provider, string $by): void {
    $short = looksToSend(100, $provider, $by);
    $long = looksToSend(200, $provider, $by);

    // The type and the payload of each of the short one's 200 rows are looked at.
    expect($short)->toBeGreaterThanOrEqual(400)
        ->and($long)->toBeLessThanOrEqual((int) (2.5 * $short), "{$short} looks for 100 steps, {$long} for 200");
})->with(['openai', 'anthropic'])->with(['the harness', 'the application']);
