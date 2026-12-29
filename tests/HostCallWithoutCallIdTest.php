<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

require_once __DIR__.'/Support/HostCalls.php';

// On OpenAI's Responses format an application can record a call without a
// call id. The call is sent under its own id, and what the harness stores for
// it names it by that id: it runs once, its result is sent, and the
// conversation goes on. The same rows with call ids are the control.

beforeEach(function (): void {
    paySetUp($this);
    $this->notCarriedOut = [];
    $test = $this;
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event) use ($test): void {
        $test->notCarriedOut[] = [$event->toolCallId, $event->result];
    });
});

dataset('host call ids', ['no call ids' => [false], 'call ids' => [true]]);

// README: "the harness runs the approved calls that have no stored result and
// no stored start." The lock of the first run lapses during its first call,
// and another run starts or carries out the second one.
it('does not start a call another run started or carried out while the lock had lapsed', function (bool $callIds, string $other): void {
    hostCallStep($this, ['ALICE', 'BOB'], $callIds);
    [$alice, $bob] = $callIds ? ['call_1', 'call_2'] : ['fc_1', 'fc_2'];
    $lock = 'lock:'.paySession()->key();
    $lapsed = 0;
    $this->during = function () use ($lock, $other, $bob, &$lapsed): void {
        $lapsed = DB::table('harness_session_state')->where('key', $lock)->update(['expires_at' => '2000-01-01 00:00:00']);
        payStore('tool_result', $other === 'started' ? Thread::startedPayload('fc_2', 'pay', 'apr_2', 2) : [
            'tool_results' => [['tool_call_id' => 'fc_2', 'tool_name' => 'pay', 'args' => ['to' => 'BOB'], 'result' => 'PAID ELSEWHERE', 'tool_call_result_id' => $bob]],
            'tool_approval_responses' => [], 'harness_answers_step' => ['position' => 2],
        ], 'run_other');
    };

    // The run lost its lock, so what it tells the caller is not asked here.
    payAnswer('decide()', [['apr_1', true], ['apr_2', true]]);

    expect($lapsed)->toBe(1)
        ->and($this->paid)->toBe(['ALICE'])
        ->and(hostCallNext())->toBeNull()
        ->and(hostCallRead($this))->toEqualCanonicalizing([[$alice, 'PAID ALICE'], [$bob, $other === 'started' ? HOST_CALL_OPEN : 'PAID ELSEWHERE']])
        ->and(hostCallNext())->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and($this->notCarriedOut)->toBe([]);
})->with('host call ids')->with(['started', 'carried out']);

// docs/recovering-threads.md: a session is refused "when the harness stored a
// result for such a call without its call id, as 0.26.11 and older did", until
// the conversation is recovered.
it('does not start a call without a call id that 0.26.11 carried out while the lock had lapsed', function (): void {
    hostCallStep($this, ['ALICE', 'BOB'], false);
    $lock = 'lock:'.paySession()->key();
    $this->during = function () use ($lock): void {
        DB::table('harness_session_state')->where('key', $lock)->update(['expires_at' => '2000-01-01 00:00:00']);
        payStore('tool_result', [
            'tool_results' => [['tool_call_id' => 'fc_2', 'tool_name' => 'pay', 'args' => ['to' => 'BOB'], 'result' => 'PAID ELSEWHERE', 'tool_call_result_id' => null]],
            'tool_approval_responses' => [], 'harness_answers_step' => ['position' => 2],
        ], 'run_other');
    };

    payAnswer('decide()', [['apr_1', true], ['apr_2', true]]);

    expect($this->paid)->toBe(['ALICE'])
        ->and(hostCallNext())->toBe('unreplayable_stored_content')
        ->and(app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail()))->not->toBe([])
        ->and(hostCallNext())->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
});

// docs/recovering-threads.md: "A call recorded with its call id is refused for
// neither reason." The harness names a call without one by its own id.
it('stores one result for an approved call, and sends it in the next turn', function (bool $callIds): void {
    hostCallStep($this, ['ALICE'], $callIds);

    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull()
        ->and(app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail()))->toBe([])
        ->and(hostCallNext())->toBeNull()
        ->and(hostCallRead($this))->toBe([[$callIds ? 'call_1' : 'fc_1', 'PAID ALICE']])
        ->and(hostCallStored())->toBe([['fc_1', 'PAID ALICE']])
        ->and($this->notCarriedOut)->toBe([])
        ->and($this->paid)->toBe(['ALICE']);
})->with('host call ids');

// README: "A denial that comes after its call has started throws `ApprovalNotPending`."
it('refuses a denial of a call that ran, stores nothing, and the conversation goes on', function (bool $callIds, string $way): void {
    hostCallStep($this, ['ALICE'], $callIds);
    payAnswer('decide()', [['apr_1', true]]);
    $rows = DB::table('harness_thread_messages')->count();

    $told = payAnswer($way, [['apr_1', false]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->getMessage())->toBe('A decision came too late for its call, so no decision was recorded.')
        ->and($told->notRecorded)->toBe(['apr_1' => 'call_started'])
        ->and($told->denied)->toBe([])
        ->and(DB::table('harness_thread_messages')->count())->toBe($rows)
        ->and(payStored())->toBe([['apr_1', true]])
        ->and(hostCallNext())->toBeNull()
        ->and(hostCallRead($this))->toBe([[$callIds ? 'call_1' : 'fc_1', 'PAID ALICE']])
        ->and($this->paid)->toBe(['ALICE']);
})->with('host call ids')->with(['decide()', 'streamDecision()']);

// README: "On resume the harness runs the approved calls that have no stored
// result and no stored start", and "To stop a call that has not started, deny
// its approval."
it('goes on after a run that ended between two approved calls, and a denial stored before that stops the second', function (bool $callIds, bool $denied): void {
    hostCallStep($this, ['ALICE', 'BOB'], $callIds);
    [$alice, $bob] = $callIds ? ['call_1', 'call_2'] : ['fc_1', 'fc_2'];
    $run = RunContext::root('ended', new RunBudget(6, null, null, 10));
    $this->during = static fn () => $run->ledger->cancel();
    $told = null;
    try {
        paySession()->decide([new ToolApprovalResponse('apr_1', true), new ToolApprovalResponse('apr_2', true)], $run);
    } catch (Throwable $failure) {
        $told = $failure;
    }
    expect($told)->toBeInstanceOf(RunNotPermitted::class)
        ->and($this->paid)->toBe(['ALICE']);
    if ($denied) {
        paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse('apr_2', false, 'Stop.')])]);
    }
    $paid = $denied ? ['ALICE'] : ['ALICE', 'BOB'];

    expect(hostCallNext())->toBeNull()
        ->and($this->paid)->toBe($paid)
        ->and(hostCallRead($this))->toEqualCanonicalizing([[$alice, 'PAID ALICE'], [$bob, $denied ? 'Stop.' : 'PAID BOB']])
        ->and(hostCallNext())->toBeNull()
        ->and(hostCallRead($this))->toEqualCanonicalizing([[$alice, 'PAID ALICE'], [$bob, $denied ? 'Stop.' : 'PAID BOB']])
        ->and($this->paid)->toBe($paid);
})->with('host call ids')->with(['approved' => [false], 'then denied' => [true]]);

// The result of a call is sent once and with its call, also when the
// conversation goes on with a provider that pairs results by the call's own id.
it('sends the result of a call without a call id once when the conversation goes on elsewhere', function (string $format): void {
    hostCallStep($this, ['ALICE'], false);
    expect(payAnswer('decide()', [['apr_1', true]]))->toBeNull();
    hostCallSentOn($this, $format);

    expect(hostCallNext())->toBeNull()
        ->and(hostCallRead($this))->toBe([['fc_1', 'PAID ALICE']])
        ->and($this->paid)->toBe(['ALICE']);
})->with(['OpenAI chat completions', 'Anthropic']);
