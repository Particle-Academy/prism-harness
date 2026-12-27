<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/AskedPayments.php';

// Two payments are approved. While the first one runs, your application stores
// a step with a call behind theirs. The second payment is then not made: not in
// this turn and not later. What the model reads of it is the same in this turn
// and the next, except that this turn says "may have run" of a call whose
// result is stored, and the next one gives the result.

const STEP_STORED_OPEN = 'Tool call has no stored result, it may have run';
const STEP_STORED_REPLACED = 'Tool call was not run because a later step replaced it';

beforeEach(function (): void {
    paySetUp($this);
    $this->notCarriedOut = [];
    $test = $this;
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event) use ($test): void {
        $test->notCarriedOut[] = [$event->toolCallId, $event->result];
    });
});

dataset('step stored ways', ['decide()', 'streamDecision()']);
dataset('step stored kinds', ['a step of the harness', 'a step of the application']);

/** The step with the two payments. @return list<string> its approval ids */
function stepStoredAsk(object $test, string $kind): array
{
    if ($kind === 'a step of the harness') {
        return payAsk();
    }
    $test->names = [];
    paySession()->thread()->record([new UserMessage('go'), new AssistantMessage('Two payments.', [
        new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1'), new ToolCall('fc_2', 'pay', ['to' => 'BOB'], 'call_2'),
    ], [], [new ToolApprovalRequest('apr_1', 'fc_1'), new ToolApprovalRequest('apr_2', 'fc_2')])]);

    return ['apr_1', 'apr_2'];
}

/** The application stores a step with a call. */
function stepStoredLater(?string $run = null): void
{
    paySession()->thread()->record([new AssistantMessage('Later.', [new ToolCall('fc_9', 'pay', ['to' => 'CAROL'], 'call_9')])], $run);
}

/** The application stores its result of the second payment. */
function stepStoredResult(): void
{
    paySession()->thread()->record([new ToolResultMessage([new ToolResult('fc_2', 'pay', ['to' => 'BOB'], 'PAID BY APP', 'call_2')])]);
}

/** A person's denial of the second payment. */
function stepStoredDenial(string $approval): void
{
    paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($approval, false, 'Stop.')])]);
}

/** @return list<string> every result the last request holds for the second payment */
function stepStoredRead(object $test): array
{
    return array_values(array_column(array_filter(end($test->requests)['input'],
        static fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output' && $item['call_id'] === 'call_2'), 'output'));
}

/** @return list<mixed> every result stored for the second payment */
function stepStoredRows(): array
{
    $stored = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] ?? [] as $result) {
            if ($result['tool_call_id'] === 'fc_2') {
                $stored[] = $result['result'];
            }
        }
    }

    return $stored;
}

// README: "the harness dispatches `ApprovalNotCarriedOut` for each call it does
// not run". Its own step says that a later step replaced the call. A step the
// application stored says that the call may have run, as the application may
// have run it.
it('does not run the second call, says why in this turn and the next, and tells the application once', function (string $way, string $kind): void {
    [$alice, $bob] = stepStoredAsk($this, $kind);
    $this->during = static fn () => stepStoredLater();
    $text = $kind === 'a step of the harness' ? STEP_STORED_REPLACED : STEP_STORED_OPEN;

    expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this)['call_1'])->toBe('PAID ALICE')
        ->and(stepStoredRead($this))->toBe([$text]);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this)['call_1'])->toBe('PAID ALICE')
        ->and(stepStoredRead($this))->toBe([$text])
        ->and($this->notCarriedOut)->toBe([['fc_2', $text]]);

    paySession()->send('again');

    expect($this->paid)->toBe(['ALICE'])
        ->and(stepStoredRead($this))->toBe([$text])
        ->and($this->notCarriedOut)->toBe([['fc_2', $text]]);
})->with('step stored ways')->with('step stored kinds');

// README: "A result stored as one that may have run counts as none: record the
// real one". A real one that is stored is the one that is sent.
it('says of a call whose result the application stored that it may have run, and sends the result in the next turn', function (string $way, string $kind): void {
    [$alice, $bob] = stepStoredAsk($this, $kind);
    $this->during = static function (): void {
        stepStoredResult();
        stepStoredLater();
    };

    expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(stepStoredRead($this))->toBe([STEP_STORED_OPEN]);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE'])
        ->and(stepStoredRead($this))->toBe(['PAID BY APP'])
        ->and(stepStoredRows())->toBe(['PAID BY APP'])
        ->and($this->notCarriedOut)->toBe([]);
})->with('step stored ways')->with('step stored kinds');

// README: "To stop a call that has not started, deny its approval." The model
// reads the person's reason. Of a denial and a result of the application, the
// one that was stored first is sent.
it('gives the person\'s reason for a call that was denied while the first one ran', function (string $way, string $kind, string $stored): void {
    [$alice, $bob] = stepStoredAsk($this, $kind);
    $this->during = static function () use ($bob, $stored): void {
        if ($stored === 'a result, then the denial') {
            stepStoredResult();
        }
        stepStoredDenial($bob);
        if ($stored === 'the denial, then a result') {
            // As it lies in the table: record() refuses it while the call waits.
            payStore('tool_result', ['tool_results' => [['tool_call_id' => 'fc_2', 'tool_name' => 'pay', 'args' => ['to' => 'BOB'], 'result' => 'PAID BY APP', 'tool_call_result_id' => 'call_2']],
                'tool_approval_responses' => []]);
        }
        stepStoredLater();
    };
    [$now, $next] = $stored === 'a result, then the denial' ? [STEP_STORED_OPEN, 'PAID BY APP'] : ['Stop.', 'Stop.'];

    expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(stepStoredRead($this))->toBe([$now]);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE'])
        ->and(stepStoredRead($this))->toBe([$next])
        ->and($this->notCarriedOut)->toBe([]);
})->with('step stored ways')->with('step stored kinds')->with(['only the denial', 'the denial, then a result', 'a result, then the denial']);

it('runs both calls when no later step is stored', function (string $way, string $kind): void {
    [$alice, $bob] = stepStoredAsk($this, $kind);

    expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(stepStoredRead($this))->toBe(['PAID BOB']);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(stepStoredRead($this))->toBe(['PAID BOB'])
        ->and($this->notCarriedOut)->toBe([]);
})->with('step stored ways')->with('step stored kinds');

// The text stays with the step of the call when the application stores the
// later step under the id of the run that is going on. Only the second call is
// asked about here.
it('keeps what the second call reads when the later step has the id of the running run', function (string $way): void {
    [$alice, $bob] = stepStoredAsk($this, 'a step of the application');
    $run = null;
    $this->during = static function () use (&$run): void {
        $run = DB::table('harness_thread_messages')->whereNotNull('run_id')->orderByDesc('position')->value('run_id');
        stepStoredLater($run);
    };

    payAnswer($way, [[$alice, true], [$bob, true]]);

    expect($run)->toBeString()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(stepStoredRead($this))->toBe([STEP_STORED_OPEN]);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE'])
        ->and(stepStoredRead($this))->toBe([STEP_STORED_OPEN])
        ->and($this->notCarriedOut)->toBe([['fc_2', STEP_STORED_OPEN]]);
})->with('step stored ways');

// A real result goes before the harness's own text, whenever it is stored.
it('sends the application\'s result in place of "a later step replaced it"', function (string $way, string $when): void {
    [$alice, $bob] = stepStoredAsk($this, 'a step of the harness');
    $this->during = static fn () => stepStoredLater();
    if ($when === 'before the run ends') {
        Event::listen(ApprovalNotCarriedOut::class, static fn () => stepStoredResult());
    }

    expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(stepStoredRead($this))->toBe([STEP_STORED_REPLACED]);

    if ($when === 'after the run') {
        stepStoredResult();
    }
    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE'])
        ->and(stepStoredRead($this))->toBe(['PAID BY APP'])
        ->and($this->notCarriedOut)->toBe([['fc_2', STEP_STORED_REPLACED]]);
})->with('step stored ways')->with(['before the run ends', 'after the run']);
