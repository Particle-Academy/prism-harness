<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Enums\TaskOutcome;
use Prism\Harness\Enums\TaskState;
use Prism\Harness\Events\RunAwaitingTool;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\TaskNotReleasable;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Models\Thread;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\PendingTool;
use Prism\Harness\Tools\PendingTools;
use Prism\Prism\Streaming\Events\ToolResultEvent;

require_once __DIR__.'/Support/PendingFixtures.php';

// G-391.6 A: tools that outlast their turn. Every row enters where a host
// enters (Session::send / stream / completeTool) and providers are faked at
// the HTTP seam; nothing leaves the process.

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

it('holds the step of a 15-minute writer and completes it exactly once', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'all done'))->install();
    $session = pendingSession();
    Event::fake([RunAwaitingTool::class, RunFinished::class]);

    $response = $session->send('write the q3 report');

    expect(probe()->starts)->toBe(1)
        ->and($response->awaitingTool())->toBe([['toolCallId' => 'fc_w', 'toolName' => 'write_report',
            'deadlineAt' => 1_800_000_000 + 900, 'handle' => 'job-1']])
        ->and($session->run()['status'])->toBe('awaiting_tool')
        // A held turn is neither a clean finish, a step limit nor a blank
        // answer: it reads awaiting_tool, its turn ended on the call.
        ->and($response->outcome())->toBe('awaiting_tool')
        ->and($response->stopReason())->toBe('end_turn')
        ->and($response->isEmpty())->toBeFalse()
        ->and($response->isError())->toBeFalse()
        ->and(pwire()->models())->toBe(['gpt-a'])
        // The step is HELD: only the prompt is in the thread, and the
        // journal row of the call that went pending.
        ->and(array_column(pendingRows(), 'type'))->toBe(['journal', 'user']);
    Event::assertDispatched(RunAwaitingTool::class, fn (RunAwaitingTool $event): bool => $event->toolCallIds === ['fc_w']
        && $event->deadlineAt === 1_800_000_900);
    Event::assertNotDispatched(RunFinished::class);

    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_600));
    $outcome = $session->completeTool(probe()->capabilities[0], 'report written: 12 pages');

    expect($outcome)->toBe(CompleteOutcome::Ok)
        ->and(probe()->starts)->toBe(1)
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a'])
        // The resumed request carries the completed result as the call's own.
        ->and(pwire()->sent[1]['body'])->toContain('report written: 12 pages')
        ->and($session->pendingTools())->toBe([]);
    $results = array_values(array_filter(pendingRows(), fn (array $row): bool => $row['type'] === 'tool_result'));
    expect($results)->toHaveCount(1)
        ->and($results[0]['payload']['tool_results'][0]['result'])->toBe('report written: 12 pages')
        ->and($results[0]['payload']['tool_results'][0]['tool_call_id'])->toBe('fc_w')
        ->and(array_column(pendingRows(), 'type'))->toBe(['user', 'assistant', 'tool_result', 'assistant']);
    Event::assertDispatched(RunFinished::class, 1);
    // The resumed turn answered: it ends completed, never empty.
    Event::assertDispatched(RunFinished::class, fn (RunFinished $event): bool => $event->outcome === 'completed'
        && $event->stopReason === 'end_turn' && $event->blankContinuations === 0);

    // A second completion with the same capability writes nothing.
    expect($session->completeTool(probe()->capabilities[0], 'again'))->toBe(CompleteOutcome::Unknown)
        ->and(pwire()->models())->toHaveCount(2);
});

it('refuses a duplicate, a forged, a malformed and another session\'s capability', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $mine = pendingSession('mine');
    $mine->send('write');
    $theirs = pendingSession('theirs');
    $theirs->send('write');
    [$capMine, $capTheirs] = probe()->capabilities;

    expect($mine->completeTool('phc_'.str_repeat('a', 64), 'forged'))->toBe(CompleteOutcome::Unknown)
        ->and($mine->completeTool('phc_'.bin2hex(random_bytes(32)), 'guessed'))->toBe(CompleteOutcome::Unknown)
        ->and($mine->completeTool(' '.$capMine, 'padded'))->toBe(CompleteOutcome::Unknown)
        ->and($mine->completeTool(strtoupper($capMine), 'upper'))->toBe(CompleteOutcome::Unknown)
        ->and($mine->completeTool($capMine."\u{200B}", 'zero width'))->toBe(CompleteOutcome::Unknown)
        ->and($mine->completeTool($capTheirs, 'cross session'))->toBe(CompleteOutcome::Unknown)
        ->and($mine->pendingTools()[0]['status'])->toBe('pending');

    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'ok'));
    expect($mine->completeTool($capMine, 'done'))->toBe(CompleteOutcome::Ok);
});

it('returns already_done for a second completion while a sibling call is still pending', function (): void {
    pwire()->reply('gpt-a', 200, ['id' => 'resp_2', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-a', 'usage' => openaiUsage(), 'output' => [
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"a"}', 'call_id' => 'call_a', 'name' => 'write_report'],
        ['id' => 'fc_2', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"b"}', 'call_id' => 'call_b', 'name' => 'write_report'],
    ]])->install();
    $session = pendingSession();
    $response = $session->send('write two');

    expect(array_column($response->awaitingTool(), 'toolCallId'))->toBe(['fc_1', 'fc_2']);
    [$a, $b] = probe()->capabilities;
    expect($session->completeTool($a, 'A'))->toBe(CompleteOutcome::Ok)
        ->and($session->completeTool($a, 'A again'))->toBe(CompleteOutcome::AlreadyDone)
        ->and(pwire()->models())->toBe(['gpt-a']);

    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'both done'));
    expect($session->completeTool($b, 'B'))->toBe(CompleteOutcome::Ok)
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
    $result = array_values(array_filter(pendingRows(), fn (array $row): bool => $row['type'] === 'tool_result'))[0];
    expect(array_column($result['payload']['tool_results'], 'result'))->toBe(['A', 'B']);
});

it('settles a call past its deadline as expired and the turn continues', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'it timed out'))->install();
    $session = pendingSession();
    $session->send('write');

    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_900));
    expect($session->completeTool(probe()->capabilities[0], 'late'))->toBe(CompleteOutcome::Expired)
        ->and(pwire()->sent[1]['body'])->toContain(PendingTools::EXPIRED_TEXT)
        ->and(pwire()->sent[1]['body'])->not->toContain('late');
});

it('expires pending calls on request and resumes once', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'expired'))->install();
    $session = pendingSession();
    $session->send('write');

    expect($session->expirePendingTools())->toBe(0);
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_001_000));
    expect($session->expirePendingTools())->toBe(1)
        ->and($session->expirePendingTools())->toBe(0)
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
});

it('refuses a deadline outside 1..86400 seconds and never starts the tool', function (int $deadline): void {
    probe()->deadline = $deadline;
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'refused'))->install();
    $session = pendingSession();

    $response = $session->send('write');

    expect(probe()->starts)->toBe(0)
        ->and($response->awaitingTool())->toBe([])
        ->and(pwire()->sent[1]['body'])->toContain(PendingTools::BAD_DEADLINE)
        ->and($session->pendingToolRecord())->toBeNull();
})->with(['zero' => 0, 'negative' => -5, 'over a day' => 86401]);

it('refuses a malformed handle and never starts the tool', function (string $handle): void {
    probe()->handle = $handle;
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'refused'))->install();
    $session = pendingSession();

    $session->send('write');

    expect(probe()->starts)->toBe(0)->and(pwire()->sent[1]['body'])->toContain('handle is malformed');
})->with(['empty' => '', 'space' => 'job 1', 'trailing space' => 'job-1 ', 'zero width' => "job\u{200B}1", 'too long' => str_repeat('a', 129)]);

it('drops the call when its start throws, reads it as interrupted, and never echoes the error', function (): void {
    probe()->throwOnStart = true;
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'failed'))->install();
    $session = pendingSession();

    $response = $session->send('write');

    expect($response->awaitingTool())->toBe([])
        ->and(pwire()->sent[1]['body'])->toContain('Tool call was interrupted, it may have run')
        ->and(pwire()->sent[1]['body'])->not->toContain('phc_')
        ->and($session->pendingToolRecord())->toBeNull()
        ->and($session->run()['status'])->toBe('completed');
});

it('refuses a pending tool outside a harness model step', function (): void {
    $result = app(PendingTools::class)->open(null, 'write_report', PendingTool::start(function (): void {
        probe()->starts++;
    }));

    expect($result)->toBe(PendingTools::NOT_HERE)->and(probe()->starts)->toBe(0);
});

it('refuses every new turn while a call is pending, with no run row', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');
    $runId = $session->run()['id'];

    $refusals = [];
    foreach ([
        fn () => $session->send('something else'),
        fn () => $session->send(''),
        fn () => iterator_to_array($session->stream('streamed')),
    ] as $attempt) {
        try {
            $attempt();
        } catch (RunNotPermitted $refused) {
            $refusals[] = $refused->code();
        }
    }

    expect($refusals)->toBe(['awaiting_tool', 'awaiting_tool', 'awaiting_tool'])
        ->and($session->run()['id'])->toBe($runId)
        ->and($session->run()['status'])->toBe('awaiting_tool')
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(array_column(pendingRows(), 'type'))->toBe(['journal', 'user']);
});

it('settles expired calls first when a new message arrives after the deadline', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'moved on'))->install();
    $session = pendingSession();
    $session->send('write');

    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_002_000));
    $response = $session->send('never mind');

    expect($response->text())->toBe('moved on')
        ->and(pwire()->sent[1]['body'])->toContain(PendingTools::EXPIRED_TEXT)
        ->and($session->pendingToolRecord())->toBeNull();
});

it('holds a claimed task: never reclaimed, never lease-expired, never released by a worker', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'done'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $task = $tasks->add('write q3');
    $claimed = $tasks->claim('worker-1', 60);

    // The run acts for worker-1 (review F11): only its claims are held.
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $held = $tasks->find($task->id);
    expect($held?->state)->toBe(TaskState::Held)
        ->and($held?->heldCall)->toBe('fc_w')
        ->and($held?->heldUntil)->toBe(1_800_000_900)
        ->and($held?->toArray())->toHaveKeys(['held_run', 'held_call', 'held_until'])
        ->and($tasks->claim('worker-2', 60))->toBeNull();
    expect(fn () => $tasks->release($claimed, 'worker-1', TaskOutcome::Done))->toThrow(TaskNotReleasable::class);

    // Past the worker's lease, the hold still stands.
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_300));
    expect($tasks->find($task->id)?->state)->toBe(TaskState::Held)
        ->and($tasks->claim('worker-2', 60))->toBeNull();

    // Completed: back to its worker with a fresh lease.
    $session->completeTool(probe()->capabilities[0], 'ok');
    $back = $tasks->find($task->id);
    expect($back?->state)->toBe(TaskState::Claimed)
        ->and($back?->claimedBy)->toBe('worker-1')
        ->and($back?->toArray())->not->toHaveKey('held_run');
});

it('reads a held task past its hold as the claim it was', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $task = $tasks->add('write q3');
    $tasks->claim('worker-1', 60);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));

    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_900));
    $read = $tasks->find($task->id);
    expect($read?->state)->toBe(TaskState::Claimed)->and($read?->claimedBy)->toBe('worker-1');
});

it('shows a pending call in a stream with the fixed text, never the mark', function (): void {
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
    $call = ['id' => 'fc_w', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"q3"}', 'call_id' => 'call_w', 'name' => 'write_report'];
    pwire()->reply('gpt-a', 200, $sse([
        ['type' => 'response.created', 'response' => ['id' => 'resp_s', 'model' => 'gpt-a', 'created_at' => 1]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$call, 'status' => 'in_progress', 'arguments' => '']],
        ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_w', 'output_index' => 0, 'delta' => '{"topic":"q3"}'],
        ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_w', 'output_index' => 0, 'arguments' => '{"topic":"q3"}'],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $call],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_s', 'model' => 'gpt-a', 'status' => 'completed', 'usage' => openaiUsage(), 'output' => [$call]]],
    ]), ['Content-Type' => 'text/event-stream'])->install();
    $session = pendingSession();
    Event::fake([RunAwaitingTool::class, RunFinished::class]);

    $results = [];
    foreach ($session->stream('write') as $event) {
        if ($event instanceof ToolResultEvent) {
            $results[] = $event->toolResult->result;
        }
    }

    expect($results)->toBe([PendingTools::PENDING_TEXT])
        ->and($session->run()['status'])->toBe('awaiting_tool')
        ->and(probe()->starts)->toBe(1);
    Event::assertDispatched(RunAwaitingTool::class, 1);
    Event::assertNotDispatched(RunFinished::class);
});

it('never lets the raw capability reach an event, a log, the store, the thread or a provider', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'all done'))->install();
    $session = pendingSession();
    $captured = [];
    Event::listen('*', function (string $name, array $payload) use (&$captured): void {
        // Every harness event, every public field of it.
        foreach ($payload as $value) {
            if (is_object($value) && str_starts_with($value::class, 'Prism\\')) {
                $captured[] = $name.json_encode(get_object_vars($value), JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }
    });
    Log::listen(function ($message) use (&$captured): void {
        $captured[] = $message->message.json_encode($message->context);
    });

    $response = $session->send('write');
    $captured[] = serialize($response->awaitingTool());
    $captured[] = json_encode($session->pendingToolRecord());
    $captured[] = json_encode($session->pendingTools());
    $captured[] = json_encode($session->run());
    $capability = probe()->capabilities[0];
    $record = $session->pendingToolRecord();
    expect($record['calls'][0]['hash'])->toBe(hash('sha256', $capability));

    $session->completeTool($capability, 'ok');
    $captured[] = json_encode(pendingRows());
    $captured[] = json_encode($session->run());
    foreach (pwire()->sent as $sent) {
        $captured[] = $sent['body'].json_encode($sent['headers']);
    }
    $haystack = implode("\n", $captured);

    foreach ([$capability, substr($capability, 4), base64_encode($capability), bin2hex($capability), rawurlencode($capability)] as $form) {
        expect(str_contains($haystack, $form))->toBeFalse();
    }
    expect(str_contains($haystack, hash('sha256', $capability)))->toBeTrue();
});
