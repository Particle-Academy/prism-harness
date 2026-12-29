<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Subagents\ApprovedTools;

require_once __DIR__.'/Support/AskedPayments.php';

// An approval is for the call the person was shown. When the stored call is
// changed after the question was asked, the approved call does not start.

beforeEach(fn () => paySetUp($this));

/**
 * Change the stored step in the table. Its provider items are taken out
 * first: with them the changed step would not be sent at all.
 */
function shownCallChange(Closure $change): void
{
    $row = DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->first();
    $payload = json_decode((string) $row->payload, true);
    $payload['additional_content'] = [];
    DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($change($payload), JSON_THROW_ON_ERROR)]);
}

it('does not start a call that was changed after the question, and starts the other approved one', function (string $way, Closure $change): void {
    [$alice, $bob] = payAsk();
    shownCallChange($change);

    payAnswer($way, [[$alice, true], [$bob, true]]);

    expect($this->paid)->toBe(['BOB'])
        ->and(payTold($this))->toBe(['call_1' => ApprovedTools::NOT_OPEN, 'call_2' => 'PAID BOB']);

    payAnswer($way, [[$alice, true]]);
    paySession()->send('And now?');

    expect($this->paid)->toBe(['BOB']);
})->with(['decide()', 'streamDecision()'])->with([
    'other arguments, as an object' => [function (array $step): array {
        $step['tool_calls'][0]['arguments'] = ['to' => 'MALLORY'];

        return $step;
    }],
    'other arguments, as text' => [function (array $step): array {
        $step['tool_calls'][0]['arguments'] = '{"to":"MALLORY"}';

        return $step;
    }],
    'one more argument' => [function (array $step): array {
        $step['tool_calls'][0]['arguments'] = ['to' => 'ALICE', 'cc' => 'MALLORY'];

        return $step;
    }],
    'the arguments of the other call' => [function (array $step): array {
        $step['tool_calls'][0]['arguments'] = ['to' => 'BOB'];

        return $step;
    }],
    'a link that cannot be read' => [function (array $step): array {
        $step['tool_approval_requests'][0]['harness_call'] = 'pay';

        return $step;
    }],
]);

it('starts the call that was shown, whichever way its arguments are written', function (string $way, Closure $change): void {
    [$alice, $bob] = payAsk();
    shownCallChange($change);

    payAnswer($way, [[$alice, true], [$bob, true]]);

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'PAID BOB']);
})->with(['decide()', 'streamDecision()'])->with([
    'as they were stored' => [fn (array $step): array => $step],
    'as an object' => [function (array $step): array {
        $step['tool_calls'][0]['arguments'] = ['to' => 'ALICE'];

        return $step;
    }],
    'as text with spaces' => [function (array $step): array {
        $step['tool_calls'][0]['arguments'] = '{ "to" :  "ALICE" }';

        return $step;
    }],
    'asked by a version that stored no link' => [function (array $step): array {
        unset($step['tool_approval_requests'][0]['harness_call'], $step['tool_approval_requests'][1]['harness_call']);

        return $step;
    }],
]);
