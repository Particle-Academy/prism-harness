<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;

require_once __DIR__.'/Support/AskedPayments.php';
require_once __DIR__.'/Support/StoredMeanwhile.php';

// What a turn read before it holds the lock decides nothing: a denial another
// process stores in between counts.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = ['ALICE'];
});

/** Another process stores a denial of `$id`. */
function denialMeanwhile(string $id): void
{
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $id, 'approved' => false, 'reason' => 'Stop.']]]);
}

/** Another process puts a denial in the place of the stored approval. */
function denialInstead(string $id): void
{
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->get() as $row) {
        DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => str_replace('"approved":true', '"approved":false', $row->payload)]);
    }
}

it('does not run a call whose approval is taken back between the first look and the lock', function (string $moment, Closure $meanwhile, array $paid): void {
    [$id] = payAsk();
    $came = storedMeanwhile($moment, static fn () => $meanwhile($id));

    payAnswer('decide()', [[$id, true]]);

    expect($came())->toBeTrue()
        ->and($this->paid)->toBe($paid);
})->with([
    'a denial before the open questions are closed' => ['endUnansweredCalls', denialMeanwhile(...), []],
    'a denial in the place of the approval before the open questions are closed' => ['endUnansweredCalls', denialInstead(...), []],
    'a denial before the call starts' => ['recordStarted', denialMeanwhile(...), []],
    'nothing before the open questions are closed' => ['endUnansweredCalls', static fn (string $id): null => null, ['ALICE']],
    'nothing before the call starts' => ['recordStarted', static fn (string $id): null => null, ['ALICE']],
]);

it('stores the result of a tool that is offered no more before that of a question nobody answered', function (array $order): void {
    app(ToolRegistry::class)->register((new Tool)->as('ship')->for('Ship.')->withStringParameter('to', 'Who')->using(static fn (string $to): string => "SHIPPED {$to}"));
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'ship']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay', 'ship']);
    $this->names = [];
    $calls = ['c1' => 'pay', 'c2' => 'ship'];
    payStore('user', ['content' => 'go', 'additional_content' => [], 'additional_attributes' => []]);
    payStore('assistant', [
        'content' => '',
        'tool_calls' => array_map(static fn (string $id): array => ['id' => $id, 'name' => $calls[$id], 'arguments' => '{"to":"ALICE"}', 'result_id' => "call_{$id}", 'reasoning_id' => null, 'reasoning_summary' => null], $order),
        'additional_content' => [],
        'tool_approval_requests' => array_map(static fn (string $id): array => ['approval_id' => "apr_{$id}", 'tool_call_id' => $id, 'arguments_format' => 1], $order),
        'harness_tool_names' => ['pay', 'ship'],
    ]);

    // This turn offers `ship` only, and brings no answer.
    paySession()->send('next', ['ship']);

    $stored = [];
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload') as $payload) {
        $stored[] = array_map(static fn (array $result): array => [$result['tool_call_id'], $result['result']], json_decode((string) $payload, true)['tool_results']);
    }
    expect($stored)->toBe([[['c1', Thread::NOT_OFFERED_RESULT]], [['c2', Thread::NO_ANSWER_RESULT]]])
        ->and($this->paid)->toBe([]);
})->with(['asked first' => [['c1', 'c2']], 'asked last' => [['c2', 'c1']]]);
