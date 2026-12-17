<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Enums\TaskState;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunContext;

require_once __DIR__.'/Support/PendingFixtures.php';

// G-489: who completed a held call is a trust property. It is the actor the
// HOST supplies on the completing call, and nothing else: never the model,
// the tool output, the stored record, the job, or the turn that went pending.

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
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->reply('gpt-a', 200, openaiCall('write_report', 'call_x'))->install();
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
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->reply('gpt-a', 200, openaiCall('write_report', 'call_x'))->install();
    $session = pendingSession();
    [$one, $two] = twoClaims($session);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $seen = settledCalls();

    expect($session->completeTool(probe()->capabilities[0], 'written'))->toBe(CompleteOutcome::Ok);

    expect($seen->getArrayCopy())->toBe([['status' => 'done', 'completedBy' => 'host', 'toolCallId' => 'fc_w']])
        // The resumed turn acts for nobody: worker-1's claim is not held again.
        ->and($session->tasks()->find($one)?->state)->toBe(TaskState::Claimed)
        ->and($session->tasks()->find($two)?->state)->toBe(TaskState::Claimed);
});

it('g489_forged_actor_in_output_payload_or_record_is_ignored', function (): void {
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->reply('gpt-a', 200, openaiCall('write_report', 'call_x'))->install();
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
        ->and($tasks->find($nine->id)?->state)->toBe(TaskState::Claimed);
});

it('g489_expiry_attributes_the_expiring_actor_or_host', function (string $how): void {
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->reply('gpt-a', 200, openaiText('gpt-a', 'after'))->reply('gpt-a', 200, openaiText('gpt-a', 'next'))->install();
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
