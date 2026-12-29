<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Events\DenialAfterCallStarted;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';

// A denial given in time is stored, whatever else is in its list. An answer
// that can no longer change anything is refused, and the app is told why.
// Every assertion reads what was paid, the stored rows, the request or what
// the app was told.

const TOO_LATE_PASSED = 'Tool call was not run because a message followed its approval';
const TOO_LATE_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

beforeEach(fn () => paySetUp($this));

dataset('too late ways', ['decide()', 'streamDecision()']);

it('stores a denial given beside an answer nobody asked for, and no approval of the list', function (string $way, bool $turned): void {
    [$alice, $bob] = payAsk();
    $list = [[$alice, true], ['apr_none', true], [$bob, false]];

    $told = payAnswer($way, $turned ? array_reverse($list) : $list);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->code())->toBe('approval_not_pending')
        ->and($told->getMessage())->toBe('A decision could not be recorded, so no approval given with it was recorded. The denials given in time were recorded.')
        ->and($told->notRecorded)->toEqual([$alice => 'batch_refused', 'apr_none' => 'not_waiting'])
        ->and($told->denied)->toBe([$bob])
        ->and(payStored())->toBe([[$bob, false]])
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1);

    // Without the wrong answer the approval counts, and the denial still stands.
    expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
})->with('too late ways')->with(['as listed' => [false], 'the other way round' => [true]]);

it('lets the denial win over an approval of the same question, in any order', function (string $way, bool $denialFirst): void {
    [$alice] = payAsk();
    $list = [[$alice, true], [$alice, false]];

    expect(payAnswer($way, $denialFirst ? array_reverse($list) : $list))->toBeNull()
        ->and(payStored())->toBe([[$alice, false]])
        ->and($this->paid)->toBe([]);
})->with('too late ways')->with(['approval first' => [false], 'denial first' => [true]]);

it('refuses a denial once its call has started, and stores nothing', function (string $way): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    payAnswer('decide()', [[$alice, true]]);
    $rows = DB::table('harness_thread_messages')->count();

    $told = payAnswer($way, [[$alice, false]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->getMessage())->toBe('A decision came too late for its call, so no decision was recorded.')
        ->and($told->notRecorded)->toBe([$alice => 'call_started'])
        ->and($told->denied)->toBe([])
        ->and(DB::table('harness_thread_messages')->count())->toBe($rows)
        ->and(payStored())->toBe([[$alice, true]])
        ->and($this->paid)->toBe(['ALICE']);
})->with('too late ways');

it('refuses an answer to a call a turn without an answer has ended', function (string $way, bool $approved): void {
    [$alice] = payAsk();
    paySession()->send('');

    $told = payAnswer($way, [[$alice, $approved]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$alice => 'call_answered'])
        ->and(payStored())->toBe([])
        ->and($this->paid)->toBe([]);
})->with('too late ways')->with(['an approval' => [true], 'a denial' => [false]]);

it('says nothing when the same approval is sent again after its call ran', function (string $way, bool $replaced): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    payAnswer('decide()', [[$alice, true]]);
    if ($replaced) {
        paySession()->thread()->record([new AssistantMessage('', [new ToolCall('fc_9', 'pay', ['to' => 'CAROL'], 'call_9')], [], [new ToolApprovalRequest('apr_9', 'fc_9')])]);
    }

    expect(payAnswer($way, [[$alice, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
})->with('too late ways')->with(['at once' => [false], 'after a later step' => [true]]);

it('counts a denial that is stored already as recorded', function (string $way): void {
    [$alice, $bob] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, false]]));

    $told = payAnswer($way, [[$alice, false], ['apr_none', true]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe(['apr_none' => 'not_waiting'])
        ->and($told->denied)->toBe([$alice])
        ->and(payStored())->toBe([[$alice, false]])
        ->and(payAnswer($way, [[$alice, false], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['BOB']);
})->with('too late ways');

it('says nothing about an approval stored before when another answer of the list is refused, and still runs its call', function (string $way): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));

    $told = payAnswer($way, [[$alice, true], ['apr_none', true]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe(['apr_none' => 'not_waiting'])
        ->and($told->denied)->toBe([])
        ->and($this->paid)->toBe([]);

    paySession()->send('');

    expect($this->paid)->toBe(['ALICE']);
})->with('too late ways');

it('stores a denial while one of two calls with its id has not started, and says that one had', function (): void {
    Event::fake([DenialAfterCallStarted::class]);
    $call = static fn (string $to): array => ['id' => 'fc_1', 'name' => 'pay', 'arguments' => ['to' => $to], 'result_id' => 'call_1', 'reasoning_id' => null, 'reasoning_summary' => null];
    payStore('user', ['content' => 'go', 'additional_content' => []]);
    payStore('assistant', ['content' => '', 'tool_calls' => [$call('ALICE'), $call('BOB')], 'additional_content' => [], 'harness_records_starts' => true,
        'tool_approval_requests' => [['approval_id' => 'apr_1', 'tool_call_id' => 'fc_1', 'arguments_format' => 1]]]);
    payStore('tool_result', Thread::startedPayload('fc_1', 'pay', 'apr_1', 2), 'run_other');

    // Held, so that only the storing is seen.
    $told = payWhileHeld(fn () => payAnswer('decide()', [['apr_1', false]]));

    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and(payStored())->toBe([['apr_1', false]])
        ->and($this->paid)->toBe([]);
    Event::assertDispatchedTimes(DenialAfterCallStarted::class, 1);
    Event::assertDispatched(fn (DenialAfterCallStarted $event): bool => $event->approvalId === 'apr_1');
});

it('says nothing of the kind for a call that shares its id with no other', function (): void {
    Event::fake([DenialAfterCallStarted::class]);
    [$alice] = payAsk();

    expect(payAnswer('decide()', [[$alice, false]]))->toBeNull();
    Event::assertNotDispatched(DenialAfterCallStarted::class);
});

it('never drops a denial because a result was stored for an earlier call with the same id', function (string $to): void {
    $step = static fn (string $to, string $call, array $asks): array => ['content' => '', 'tool_calls' => [['id' => 'fc_1', 'name' => 'pay', 'arguments' => ['to' => $to], 'result_id' => $call, 'reasoning_id' => null, 'reasoning_summary' => null]],
        'additional_content' => [], 'tool_approval_requests' => $asks, 'harness_records_starts' => true];
    $result = static fn (string $text): array => ['tool_results' => [['tool_call_id' => 'fc_1', 'tool_name' => 'pay', 'args' => ['to' => 'ALICE'], 'result' => $text, 'tool_call_result_id' => 'call_1', 'artifacts' => []]], 'tool_approval_responses' => []];
    payStore('user', ['content' => 'go', 'additional_content' => []]);
    payStore('assistant', $step('ALICE', 'call_1', []));
    payStore('tool_result', $result('PAID ALICE'));
    payStore('assistant', $step($to, 'call_2', [['approval_id' => 'apr_2', 'tool_call_id' => 'fc_1', 'arguments_format' => 1]]));
    payStore('tool_result', $result('PAID ALICE, says the bank'));
    $this->names = [];

    $told = payWhileHeld(fn () => payAnswer('decide()', [['apr_2', false]]));
    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and(payStored())->toBe([['apr_2', false]]);

    foreach ([1, 2] as $time) {
        try {
            paySession()->send('next');
        } catch (Throwable) {
            // A conversation that cannot be sent runs nothing either.
        }
    }
    expect($this->paid)->toBe([]);
})->with(['the same arguments' => ['ALICE'], 'other arguments' => ['BOB']]);

it('passes the error of the storage on when a denial cannot be stored', function (string $way): void {
    [$alice, $bob] = payAsk();
    ThreadMessage::creating(static fn (): never => throw new RuntimeException('disk full'));

    $told = payAnswer($way, [[$bob, false], ['apr_none', true], [$alice, true]]);

    expect($told)->toBeInstanceOf(RuntimeException::class)
        ->and($told)->not->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->getMessage())->toBe('disk full')
        ->and(payStored())->toBe([])
        ->and($this->paid)->toBe([]);
})->with('too late ways');

it('stores the denials of a streamed list while another request holds the session', function (): void {
    [$alice, $bob] = payAsk();
    $list = [[$alice, true], [$bob, false]];

    $told = payWhileHeld(fn () => payAnswer('streamDecision()', $list));

    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and($told->denied)->toBe([$bob])
        ->and($told->getMessage())->toEndWith(' The denials given were recorded.')
        ->and(payStored())->toBe([[$bob, false]])
        ->and($this->paid)->toBe([]);

    // The same list again: the stored denial is no reason to refuse the approval.
    expect(payAnswer('streamDecision()', $list))->toBeNull()
        ->and(payStored())->toBe([[$bob, false], [$alice, true]])
        ->and($this->paid)->toBe(['ALICE']);
});

it('says nothing of denials when a held session is sent none, and names one for an id nobody asked under, which it stores', function (string $list): void {
    [$alice, $bob] = payAsk();
    $none = $list === 'approvals only';
    $answers = $none ? [[$alice, true], [$bob, true]] : [['apr_none', false]];

    $told = payWhileHeld(fn () => payAnswer('streamDecision()', $answers));

    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and($told->denied)->toBe($none ? [] : ['apr_none'])
        ->and(str_contains($told->getMessage(), 'denials'))->toBe(! $none)
        ->and(payStored())->toBe($none ? [] : [['apr_none', false]])
        ->and($this->paid)->toBe([]);
})->with(['approvals only', 'a denial nobody asked for']);

it('does not start a call that is denied while the call before it runs', function (string $way): void {
    [$alice, $bob] = payAsk();
    $told = null;
    $this->during = function () use ($bob, &$told): void {
        $told = payAnswer('streamDecision()', [[$bob, false]]);
    };

    payAnswer($way, [[$alice, true], [$bob, true]]);

    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and($told->denied)->toBe([$bob])
        ->and($this->paid)->toBe(['ALICE']);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE']);
})->with('too late ways');

it('stores nothing when the stream is never read', function (bool $held): void {
    [$alice] = payAsk();
    $open = fn () => paySession()->streamDecision([new ToolApprovalResponse($alice, false)]);
    $stream = $held ? payWhileHeld($open) : $open();

    expect($stream)->toBeInstanceOf(Generator::class)
        ->and(payStored())->toBe([])
        ->and($this->paid)->toBe([]);
})->with(['a free session' => [false], 'a held one' => [true]]);

it('refuses an approval its call can no longer run by, and the conversation goes on', function (string $way, string $chat, string $reason): void {
    $this->names = [];
    $id = 'apr_1';
    $question = static fn (string $approval): array => ['approval_id' => $approval, 'tool_call_id' => 'fc_1', 'arguments_format' => 1];
    $text = static fn (string $content, array $asks = []): array => ['content' => $content, 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => $asks];
    if ($chat === 'a conversation of 0.26.9') {
        foreach (json_decode((string) file_get_contents(__DIR__.'/Fixtures/open-approvals/0.26.9.json'), true, flags: JSON_THROW_ON_ERROR) as $row) {
            $payload = json_decode((string) $row['payload'], true, flags: JSON_THROW_ON_ERROR);
            $id = $payload['tool_approval_requests'][0]['approval_id'] ?? $id;
            if ($row['type'] !== 'tool_result') {
                payStore($row['type'], $payload);
            }
        }
    } else {
        paySession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1')], [], [new ToolApprovalRequest($id, 'fc_1')])]);
    }
    match ($chat) {
        'a second question in a row of its own' => payStore('assistant', $text('', [$question('apr_2')])),
        'a second question that names no call' => payStore('assistant', $text('', [['approval_id' => 'apr_2', 'tool_call_id' => null]])),
        'a question with a text' => payStore('assistant', $text('One more thing.', [$question('apr_2')])),
        'a later step' => paySession()->thread()->record([new AssistantMessage('', [new ToolCall('fc_9', 'pay', ['to' => 'CAROL'], 'call_9')])]),
        default => payStore('assistant', $text('One moment.')),
    };

    $told = payAnswer($way, [[$id, true]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$id => $reason])
        ->and(payStored())->not->toContain([$id, true])
        ->and($this->paid)->toBe([]);

    paySession()->send('next');

    expect($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1);
})->with('too late ways')->with([
    'a second question in a row of its own' => ['a second question in a row of its own', 'several_questions'],
    'a second question that names no call' => ['a second question that names no call', 'several_questions'],
    'a question with a text' => ['a question with a text', 'conversation_went_on'],
    'a reply in a conversation of 0.26.9' => ['a conversation of 0.26.9', 'conversation_went_on'],
    'a reply in an imported conversation' => ['an imported conversation', 'conversation_went_on'],
    'a later step' => ['a later step', 'call_answered'],
]);

it('tells the app and the model that an approved call did not run because a reply followed', function (string $turn): void {
    Event::fake([ApprovalNotCarriedOut::class]);
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
    payStore('assistant', ['content' => 'One moment.', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []]);

    foreach ([1, 2] as $time) {
        $turn === 'streamed' ? iterator_to_array(paySession()->stream('next'), false) : paySession()->send('next');

        expect($this->paid)->toBe([])
            ->and(payTold($this))->toBe(['call_1' => TOO_LATE_PASSED]);
    }
    Event::assertDispatchedTimes(ApprovalNotCarriedOut::class, 1);
    Event::assertDispatched(fn (ApprovalNotCarriedOut $event): bool => [$event->approvalId, $event->toolCallId, $event->result] === [$alice, 'fc_1', TOO_LATE_PASSED]);

    // The same approval again is not silent: its call never ran.
    $told = payAnswer('decide()', [[$alice, true]]);
    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$alice => 'call_answered'])
        ->and($this->paid)->toBe([]);
})->with(['whole', 'streamed']);

it('says that a call may have run where its own records do not show that it did not', function (string $why): void {
    $reply = ['content' => 'One moment.', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []];
    if ($why === 'the app recorded the step') {
        $this->names = [];
        paySession()->thread()->record([new UserMessage('go'), new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1')], [], [new ToolApprovalRequest('apr_1', 'fc_1')])]);
        payWhileHeld(fn () => payAnswer('decide()', [['apr_1', true]]));
        payStore('assistant', $reply);
    } else {
        $this->names = ['ALICE'];
        [$alice] = payAsk();
        payStore('assistant', $reply);
        paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($alice, true)])]);
    }

    paySession()->send('next');

    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => TOO_LATE_MAY_HAVE_RUN]);
})->with(['the app recorded the step', 'the reply came before the approval']);

it('runs an approved call once when only a question about another call follows its step', function (string $way): void {
    $this->names = ['ALICE', 'BOB'];
    [$alice] = payAsk();
    payStore('assistant', ['content' => '', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => [['approval_id' => 'apr_2', 'tool_call_id' => 'fc_2', 'arguments_format' => 1]]]);

    // BOB's call has the question of its step and a second one. The core's
    // docs, "Human in the loop", say that a single call that two approval
    // requests name reads this text when no denial gives a reason.
    expect(payAnswer($way, [[$alice, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'Not run: this call has more than one question, so it is not clear which answer belongs to it.']);
})->with('too late ways');

it('records each answer once and runs the approved call when a held session becomes free while it waits', function (): void {
    config()->set('prism-harness.agent.lock_wait', 5);
    [$alice, $bob] = payAsk();
    $release = paySession()->holdFencedLock(30, 0);
    $free = false;
    // The other request ends once the denial is stored, before the wait begins.
    ThreadMessage::created(function (ThreadMessage $row) use ($release, &$free): void {
        if (! $free && ($row->payload['tool_approval_responses'] ?? []) !== []) {
            $free = true;
            $release();
        }
    });

    $recorded = [];
    foreach (paySession()->streamDecision([new ToolApprovalResponse($bob, false), new ToolApprovalResponse($alice, true)]) as $step) {
        if ($step->type === 'decision_recorded') {
            $recorded[] = [$step->data['approvalId'], $step->data['verdict']];
        }
    }

    expect($free)->toBeTrue()
        ->and(array_column($recorded, 0))->toBe([$bob, $alice])
        ->and(count(array_unique(array_column($recorded, 1))))->toBe(2)
        ->and(payStored())->toBe([[$bob, false], [$alice, true]])
        ->and($this->paid)->toBe(['ALICE']);
});

it('runs the approved call once however often the list is sent again after a held session', function (): void {
    [$alice, $bob] = payAsk();
    $list = [[$bob, false], [$alice, true]];
    payWhileHeld(fn () => payAnswer('streamDecision()', $list));

    foreach ([1, 2, 3] as $time) {
        expect(payAnswer('streamDecision()', $list))->toBeNull()
            ->and($this->paid)->toBe(['ALICE'])
            ->and(payStored())->toBe([[$bob, false], [$alice, true]]);
    }
});
