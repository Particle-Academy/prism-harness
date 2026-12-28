<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

require_once __DIR__.'/Support/AskedPayments.php';

// A stored question can name a call its step does not have, or none at all. No
// approval of it is taken: it would run nothing. A denial is, as for any other.

beforeEach(function (): void {
    paySetUp($this);
});

/** The step with two calls, whose second question names `$call`. @return array{0: string, 1: string} the approval ids */
function namesNoCall(?string $call): array
{
    $ids = payAsk();
    $step = DB::table('harness_thread_messages')->where('type', 'assistant')->orderByDesc('position')->first(['id', 'payload']);
    $payload = json_decode((string) $step->payload, true);
    $payload['tool_approval_requests'][1]['tool_call_id'] = $call;
    DB::table('harness_thread_messages')->where('id', $step->id)->update(['payload' => json_encode($payload)]);

    return $ids;
}

it('refuses an approval of a question that names no call of its step, stores nothing, and starts no other call', function (?string $call, string $way): void {
    [$alice, $lost] = namesNoCall($call);

    $told = null;
    try {
        match ($way) {
            'approve()' => paySession()->approve($lost),
            'decide()' => paySession()->decide([new ToolApprovalResponse($lost, true)]),
            'streamDecision()' => iterator_to_array(paySession()->streamDecision([new ToolApprovalResponse($lost, true)]), false),
        };
    } catch (Throwable $refused) {
        $told = $refused;
    }

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$lost => 'not_waiting'])
        ->and(payStored())->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and($this->paid)->toBe([]);

    if ($call !== null) {
        $told = payAnswer('decide()', [[$alice, true]]);
        expect($told)->toBeInstanceOf(ApprovalNotPending::class)
            ->and($told->notRecorded)->toBe([$alice => 'several_questions'])
            ->and($this->paid)->toBe([]);
    }
})->with(['a call the step does not have' => ['fc_gone'], 'no call' => [null]])->with(['approve()', 'decide()', 'streamDecision()']);

it('records a denial of a question that names no call of its step', function (string $way): void {
    [, $lost] = namesNoCall('fc_gone');

    expect(payAnswer($way, [[$lost, false]]))->toBeNull()
        ->and(payStored())->toBe([[$lost, false]])
        ->and($this->paid)->toBe([]);
})->with(['decide()', 'streamDecision()']);

// The one question about this call lies behind its step, in a row of its own.
// Only a question of the step itself lets its call run.
it('starts no call for an approval of a question that lies in a row of its own behind the step whose call it names, and the next message is answered', function (string $way): void {
    [, $bob] = payAsk();
    $step = DB::table('harness_thread_messages')->where('type', 'assistant')->orderByDesc('position')->first(['id', 'payload']);
    $payload = json_decode((string) $step->payload, true);
    $question = array_pop($payload['tool_approval_requests']);
    DB::table('harness_thread_messages')->where('id', $step->id)->update(['payload' => json_encode($payload)]);
    payStore('assistant', ['content' => '', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => [$question]]);

    expect(payAnswer($way, [[$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe([])
        ->and(paySession()->send('next')->text())->toBe('done')
        ->and($this->paid)->toBe([])
        ->and(json_encode($this->requests))->not->toContain('PAID');
})->with(['decide()', 'streamDecision()']);
