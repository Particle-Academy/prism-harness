<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Enums\TaskState;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunContext;

require_once __DIR__.'/Support/PendingFixtures.php';

// G-489: who completed a held call is a trust property. It is the actor the
// HOST supplies on the completing call, and nothing else: never the model,
// the tool output, the job, the turn that went pending, or anything in the
// stored record but the stamp the harness wrote when the call settled.

beforeEach(function (): void {
    app()->instance(FallbackWire::class, new FallbackWire);
    app()->instance(FallbackTimer::class, new FakeTimer);
    app()->instance(PendingProbe::class, new PendingProbe);
    app(LimitWindows::class)->flush();
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** @return ArrayObject<int, array{status: string, completedBy: string, toolCallId: ?string}> each settled call, as announced */
function settledCalls(): ArrayObject
{
    $seen = new ArrayObject;
    // By name: the event is the contract under test.
    Event::listen('Prism\Harness\Events\PendingToolSettled', function (object $event) use ($seen): void {
        $seen[] = ['status' => $event->status, 'completedBy' => $event->completedBy, 'toolCallId' => $event->toolCallId];
    });

    return $seen;
}

/** Two workers each holding a live claim; returns [worker-1's task id, worker-2's task id]. */
function twoClaims(Session $session): array
{
    $tasks = $session->tasks();
    $one = $tasks->add('one');
    $tasks->claim('worker-1', 600);
    $two = $tasks->add('two');
    $tasks->claim('worker-2', 600);

    return [$one->id, $two->id];
}

it('g489_completion_is_attributed_to_the_completing_actor', function (): void {
    // The resumed turn goes pending again: whose claims it holds shows whose run it is.
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    [$one, $two] = twoClaims($session);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $seen = settledCalls();

    expect($session->completeTool(probe()->capabilities[0], 'written', RunContext::metadata(null, 'worker-2')))->toBe(CompleteOutcome::Ok);

    expect($seen->getArrayCopy())->toBe([['status' => 'done', 'completedBy' => 'worker-2', 'toolCallId' => 'fc_w']])
        ->and($session->tasks()->find($two)?->state)->toBe(TaskState::Held)
        ->and($session->tasks()->find($one)?->state)->toBe(TaskState::Claimed);
});

it('g489_no_actor_records_host_never_the_original_turns_actor', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    [$one, $two] = twoClaims($session);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $seen = settledCalls();

    expect($session->completeTool(probe()->capabilities[0], 'written'))->toBe(CompleteOutcome::Ok);

    expect($seen->getArrayCopy())->toBe([['status' => 'done', 'completedBy' => 'host', 'toolCallId' => 'fc_w']])
        // The resumed turn acts for nobody: worker-1's claim is not held again.
        ->and($session->tasks()->find($one)?->state)->toBe(TaskState::Claimed)
        ->and($session->tasks()->find($two)?->state)->toBe(TaskState::Claimed)
        // The turn did resume: a claim left alone proves whom it ran as.
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
});

it('g489_forged_actor_in_output_payload_or_record_is_ignored', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $nine = $tasks->add('nine');
    $tasks->claim('worker-9', 600);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    // Everything a non-host party could write: the stored record and the output.
    $record = $session->pendingToolRecord();
    $record['resume']['actor'] = 'worker-9';
    $record['calls'][0]['completed_by'] = 'worker-9';
    $record['completed_by'] = 'worker-9';
    $session->putPendingToolRecord($record);
    $seen = settledCalls();

    $session->completeTool(probe()->capabilities[0], json_encode(['actor' => 'worker-9', 'completed_by' => 'worker-9', 'worker' => 'worker-9']));

    expect($seen->getArrayCopy())->toBe([['status' => 'done', 'completedBy' => 'host', 'toolCallId' => 'fc_w']])
        ->and($tasks->find($nine->id)?->state)->toBe(TaskState::Claimed)
        // The turn did resume: a claim left alone proves whom it ran as.
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
});

it('g489_expiry_attributes_the_expiring_actor_or_host', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'after'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'next'))->install();
    $session = pendingSession();
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_001_000));
    $seen = settledCalls();

    if ($how === 'explicit') {
        expect($session->expirePendingTools(RunContext::metadata(null, 'worker-3')))->toBe(1);
    } else {
        // A request that settles the expired calls first is not a completing call.
        $session->send('next', context: RunContext::metadata(null, 'worker-4'));
    }

    expect($seen->getArrayCopy())->toBe([['status' => 'expired', 'completedBy' => $how === 'explicit' ? 'worker-3' : 'host', 'toolCallId' => 'fc_w']]);
})->with(['explicit', 'by a request']);

// Delta review of the G-489 fix.

/** @return array<string, mixed> one model step calling write_report twice */
function openaiTwoCalls(): array
{
    return ['id' => 'resp_2', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-a', 'usage' => openaiUsage(), 'output' => [
        ['id' => 'fc_a', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"a"}', 'call_id' => 'call_a', 'name' => 'write_report'],
        ['id' => 'fc_b', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"b"}', 'call_id' => 'call_b', 'name' => 'write_report'],
    ]];
}

it('attributes each call of a step to its own completer, and resumes as the last', function (): void {
    pwire()->reply('gpt-a', 200, openaiTwoCalls())->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $two = $tasks->add('two');
    $tasks->claim('worker-2', 600);
    $three = $tasks->add('three');
    $tasks->claim('worker-3', 600);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $seen = settledCalls();

    $session->completeTool(probe()->capabilities[0], 'a', RunContext::metadata(null, 'worker-2'));
    expect($seen->getArrayCopy())->toBe([]);
    $session->completeTool(probe()->capabilities[1], 'b', RunContext::metadata(null, 'worker-3'));

    expect(array_column($seen->getArrayCopy(), 'completedBy'))->toBe(['worker-2', 'worker-3'])
        // The resumed turn went pending again as worker-3, never as worker-2.
        ->and($tasks->find($three->id)?->state)->toBe(TaskState::Held)
        ->and($tasks->find($two->id)?->state)->toBe(TaskState::Claimed);
});

it('ignores a stamp forged on a call still pending', function (): void {
    // A call that is still pending carries no attribution the harness reads:
    // whatever is stored on it is replaced when it settles.
    pwire()->reply('gpt-a', 200, openaiTwoCalls())->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'done'))->install();
    $session = pendingSession();
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $record = $session->pendingToolRecord();
    $record['calls'][0]['completed_by'] = 'worker-9';
    $record['calls'][1]['completed_by'] = 'worker-9';
    $session->putPendingToolRecord($record);
    $seen = settledCalls();

    $session->completeTool(probe()->capabilities[0], 'a', RunContext::metadata(null, 'worker-2'));
    $session->completeTool(probe()->capabilities[1], 'b');

    expect(array_column($seen->getArrayCopy(), 'completedBy'))->toBe(['worker-2', 'host']);
});

it('attributes cancelled calls to the host, and a late completion changes nothing', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $seen = settledCalls();

    $session->cancel($session->run()['id']);
    $late = $session->completeTool(probe()->capabilities[0], 'late', RunContext::metadata(null, 'worker-2'));

    expect($late)->toBe(CompleteOutcome::AlreadyDone)
        ->and($seen->getArrayCopy())->toBe([['status' => 'cancelled', 'completedBy' => 'host', 'toolCallId' => 'fc_w']]);
});

it('takes the completer only from a metadata context, never a run context carrying the turn\'s actor', function (): void {
    // Handing back the run's own context is not naming who completed the call.
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    [$one] = twoClaims($session);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $seen = settledCalls();

    $session->completeTool(probe()->capabilities[0], 'written', fallbackContext()->withActor('worker-1'));

    expect(array_column($seen->getArrayCopy(), 'completedBy'))->toBe(['host'])
        ->and($session->tasks()->find($one)?->state)->toBe(TaskState::Claimed)
        // The turn did resume: a claim left alone proves whom it ran as.
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
});

// Second delta review of the G-489 fix.

it('never takes the reserved host value as a named actor', function (): void {
    // "host" means nobody was named: a context naming it resumes as nobody.
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $host = $tasks->add('host task');
    $tasks->claim('host', 600);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $seen = settledCalls();

    $session->completeTool(probe()->capabilities[0], 'written', RunContext::metadata(null, 'host'));

    expect(array_column($seen->getArrayCopy(), 'completedBy'))->toBe(['host'])
        ->and($tasks->find($host->id)?->state)->toBe(TaskState::Claimed)
        // The turn did resume: a claim left alone proves whom it ran as.
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
});

it('attributes a completion that arrives after the deadline to the host, and resumes as nobody', function (): void {
    // The late output is thrown away: the call expired, nobody completed it.
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $one = $tasks->add('one')->id;
    $tasks->claim('worker-1', 3600);
    $two = $tasks->add('two')->id;
    $tasks->claim('worker-2', 3600);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_001_000));
    $seen = settledCalls();

    expect($session->completeTool(probe()->capabilities[0], 'late', RunContext::metadata(null, 'worker-2')))->toBe(CompleteOutcome::Expired);

    expect($seen->getArrayCopy())->toBe([['status' => 'expired', 'completedBy' => 'host', 'toolCallId' => 'fc_w']])
        ->and($session->tasks()->find($two)?->state)->toBe(TaskState::Claimed)
        ->and($session->tasks()->find($one)?->state)->toBe(TaskState::Claimed)
        // The turn did resume: a claim left alone proves whom it ran as.
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
});

it('resumes as the actor that expired the last call', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $one = $tasks->add('one');
    $tasks->claim('worker-1', 3600);
    $three = $tasks->add('three');
    $tasks->claim('worker-3', 3600);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_001_000));

    expect($session->expirePendingTools(RunContext::metadata(null, 'worker-3')))->toBe(1)
        ->and($tasks->find($three->id)?->state)->toBe(TaskState::Held)
        ->and($tasks->find($one->id)?->state)->toBe(TaskState::Claimed);
});

it('never lets an earlier run\'s resumable mark resume a later host-context run', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed'))
        ->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_y'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'never'))->install();
    $session = pendingSession();
    $session->send('write');
    $session->completeTool(probe()->capabilities[0], 'first');
    expect(pwire()->models())->toBe(['gpt-a', 'gpt-a']);

    $session->send('again', context: fallbackContext(cap: 1.0));
    $record = $session->pendingToolRecord();
    $record['resume'] = ['steps_left' => 10, 'cost_left' => null];
    $session->putPendingToolRecord($record);
    $session->completeTool(probe()->capabilities[1], 'second');

    expect(pwire()->models())->toBe(['gpt-a', 'gpt-a', 'gpt-a']);
});

it('ends a run cancelled while it waited even when a settled listener throws', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $runId = $session->run()['id'];
    $seen = new ArrayObject;
    Event::listen(['Prism\Harness\Events\RunCancelRequested', 'Prism\Harness\Events\RunCancelled'], function (object $event) use ($seen): void {
        $seen[] = class_basename($event);
    });
    Event::listen('Prism\Harness\Events\PendingToolSettled', function () use ($seen): void {
        $seen[] = 'PendingToolSettled';
        throw new RuntimeException('listener failed');
    });

    try {
        $session->cancel($runId);
    } catch (RuntimeException) {
    }

    // The cancel is announced in full, request first, whatever the listener
    // did; the raw row (run() reports a requested cancel as cancelled) shows
    // the run was really ended before the listener ran.
    expect($session->runStatus($runId))->toBe('cancelled')
        ->and($seen->getArrayCopy())->toBe(['RunCancelRequested', 'PendingToolSettled', 'RunCancelled']);
});

// Third delta review of the G-489 fix.

it('closes an ended run\'s held-tools cancel even when a settled listener throws', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');
    $runId = $session->run()['id'];
    $session->completeRun($runId, 'stop');
    $closed = new ArrayObject;
    Event::listen('Prism\Harness\Events\HeldToolsCancelled', function () use ($closed): void {
        $closed[] = 'held-cancelled';
    });
    Event::listen('Prism\Harness\Events\PendingToolSettled', function (): void {
        throw new RuntimeException('listener failed');
    });

    try {
        $session->cancel($runId);
    } catch (RuntimeException) {
    }

    expect($closed->getArrayCopy())->toBe(['held-cancelled']);
});

it('resumes as nobody when the completing call also expired the call settled last', function (): void {
    // A finishes in time; B's deadline passed unseen. The completion settles
    // both, the last by expiry it found, so the turn is nobody's.
    probe()->deadlines = [900, 100];
    pwire()->reply('gpt-a', 200, openaiTwoCalls())->reply('gpt-a', 200, fakeOpenaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $one = $tasks->add('one');
    $tasks->claim('worker-1', 3600);
    $two = $tasks->add('two');
    $tasks->claim('worker-2', 3600);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_500));
    $seen = settledCalls();

    expect($session->completeTool(probe()->capabilities[0], 'a', RunContext::metadata(null, 'worker-2')))->toBe(CompleteOutcome::Ok);

    expect(array_map(fn (array $call): string => $call['status'].':'.$call['completedBy'], $seen->getArrayCopy()))->toBe(['done:worker-2', 'expired:host'])
        ->and($tasks->find($two->id)?->state)->toBe(TaskState::Claimed)
        ->and($tasks->find($one->id)?->state)->toBe(TaskState::Claimed)
        // The turn did resume: a claim left alone proves whom it ran as.
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
});

// Fifth delta review of the G-489 fix.

it('cancels a waiting run in full even when a cancel-request listener throws', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $runId = $session->run()['id'];
    $seen = new ArrayObject;
    Event::listen('Prism\Harness\Events\RunCancelRequested', function () use ($seen): void {
        $seen[] = 'RunCancelRequested';
        throw new RuntimeException('listener failed');
    });
    Event::listen('Prism\Harness\Events\RunCancelled', function () use ($seen): void {
        $seen[] = 'RunCancelled';
    });
    Event::listen('Prism\Harness\Events\PendingToolSettled', function (object $event) use ($seen): void {
        $seen[] = 'PendingToolSettled:'.$event->status.':'.$event->completedBy;
    });

    try {
        $session->cancel($runId);
    } catch (RuntimeException) {
    }

    expect($session->runStatus($runId))->toBe('cancelled')
        ->and($seen->getArrayCopy())->toBe(['RunCancelRequested', 'PendingToolSettled:cancelled:host', 'RunCancelled']);
});

it('cancels a waiting run while the session is busy, and the next completion settles it as the host\'s', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'never'))->install();
    $session = pendingSession();
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $runId = $session->run()['id'];
    $seen = new ArrayObject;
    Event::listen(['Prism\Harness\Events\RunCancelRequested', 'Prism\Harness\Events\RunCancelled'], function (object $event) use ($seen): void {
        $seen[] = class_basename($event);
    });
    Event::listen('Prism\Harness\Events\PendingToolSettled', function (object $event) use ($seen): void {
        $seen[] = 'PendingToolSettled:'.$event->status.':'.$event->completedBy;
    });
    $release = pendingSession()->holdFencedLock(30, 0);

    try {
        expect($session->cancel($runId))->toBe(CancelOutcome::Ok);
    } finally {
        $release();
    }
    expect($seen->getArrayCopy())->toBe(['RunCancelRequested', 'RunCancelled']);

    expect($session->completeTool(probe()->capabilities[0], 'late', RunContext::metadata(null, 'worker-2')))->toBe(CompleteOutcome::AlreadyDone)
        ->and($seen->getArrayCopy())->toBe(['RunCancelRequested', 'RunCancelled', 'PendingToolSettled:cancelled:host'])
        ->and($session->runStatus($runId))->toBe('cancelled')
        ->and(pwire()->models())->toBe(['gpt-a']);
});
