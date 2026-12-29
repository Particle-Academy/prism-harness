<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Enums\TaskState;
use Prism\Harness\Events\HeldToolsCancelled;
use Prism\Harness\Events\RunAwaitingTool;
use Prism\Harness\Events\RunCancelled;
use Prism\Harness\Events\RunCancelRequested;
use Prism\Harness\Events\RunFellBack;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Fallback\FallbackBinding;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Flow\PrismLlmClient;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\CancelGuardedTool;
use Prism\Harness\Tools\PendingTool;
use Prism\Harness\Tools\PendingTools;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ProviderRateLimit;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/PendingFixtures.php';

// The independent review of G-391.6 (BLOCK, F1..F11). Each row enters where
// a host enters (send, completeTool, cancel, a flow client) and reads the wire.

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

/** @return list<string> the tool names one request offered */
function pendingOfferedTools(int $request): array
{
    $body = json_decode(pwire()->sent[$request]['body'], true);

    return array_values(array_map(static fn (array $tool): string => (string) ($tool['name'] ?? ''), $body['tools'] ?? []));
}

function capConfig(float $cap): void
{
    config()->set('prism-harness.pricing', fallbackPricing());
    config()->set('prism-harness.agent.max_cost_usd', $cap);
    config()->set('prism-harness.agent.max_output_tokens_per_call', 10);
}

// F1: the resumed turn keeps the run's narrowed offer and its budget.
it('resumes with the narrowed tool offer of the run that went pending', function (): void {
    capConfig(1.0);
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'done'))->install();
    $session = pendingSession('pending', ['write_report', 'tick']);

    $session->send('write', ['write_report']);
    $session->completeTool(probe()->capabilities[0], 'written');

    expect(pwire()->models())->toBe(['gpt-a', 'gpt-a'])
        ->and(pendingOfferedTools(0))->toBe(['write_report'])
        // Never the mode's whole ceiling: tick was not offered to the turn.
        ->and(pendingOfferedTools(1))->toBe(['write_report']);
});

it('counts the resumed turn against what the run had left of its cap', function (): void {
    // $0.10 reserved per call, $0.01 spent: 0.095 is left after the first
    // call, less than the second call's reservation. A fresh cap would allow it.
    capConfig(0.105);
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'never'))->install();
    $session = pendingSession();

    $session->send('write');
    $outcome = $session->completeTool(probe()->capabilities[0], 'written');

    expect($outcome)->toBe(CompleteOutcome::Ok)
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and($session->pendingTools())->toBe([]);
    // The completed result is recorded all the same.
    expect(json_encode(pendingRows()))->toContain('written');
});

it('leaves the resume to the host when the run had a host context', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();

    $session->send('write', context: fallbackContext(cap: 1.0));
    expect($session->completeTool(probe()->capabilities[0], 'written'))->toBe(CompleteOutcome::Ok)
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and($session->pendingTools())->toBe([]);

    // The host resumes with its own context.
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed by the host'));
    expect($session->send('', context: fallbackContext(cap: 1.0))->text())->toBe('resumed by the host');
});

// F2: the capability is never an argument a trace keeps.
it('keeps the capability out of a stack trace taken with arguments on', function (): void {
    $previous = ini_set('zend.exception_ignore_args', '0');
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');
    $capability = probe()->capabilities[0];
    $release = pendingSession()->holdFencedLock(30, 0);

    try {
        $session->completeTool($capability, 'written');
        $trace = null;
    } catch (SessionLocked $locked) {
        $trace = $locked;
    } finally {
        $release();
        ini_set('zend.exception_ignore_args', (string) $previous);
    }

    expect($trace)->not->toBeNull();
    // Every argument every frame kept: a string as itself, anything else by class.
    $args = [];
    foreach ($trace->getTrace() as $frame) {
        foreach ($frame['args'] ?? [] as $arg) {
            $args[] = is_scalar($arg) ? (string) $arg : get_debug_type($arg);
        }
    }
    $dump = implode("\n", $args).$trace->getTraceAsString();
    expect(str_contains($dump, $capability))->toBeFalse()
        ->and(str_contains($dump, substr($capability, 4, 40)))->toBeFalse()
        // Arguments ARE captured (the control): the redacted value is there.
        ->and(str_contains($dump, 'SensitiveParameterValue'))->toBeTrue();
});

// F3: a cancel settles the pending calls, never resumes, and kills the capability.
it('settles every pending call when the waiting run is cancelled, and never resumes', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $task = $tasks->add('write q3');
    $tasks->claim('worker-1', 60);
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $runId = $session->run()['id'];
    Event::fake([RunCancelled::class]);

    expect($session->cancel($runId))->toBe(CancelOutcome::Ok);

    $results = array_values(array_filter(pendingRows(), fn (array $row): bool => $row['type'] === 'tool_result'));
    expect($results)->toHaveCount(1)
        ->and($results[0]['payload']['tool_results'][0]['result'])->toBe('Tool call was interrupted, it may have run')
        ->and($session->pendingTools())->toBe([])
        ->and($session->run()['status'])->toBe('cancelled')
        ->and($tasks->find($task->id)?->state)->toBe(TaskState::Claimed)
        ->and($session->completeTool(probe()->capabilities[0], 'late'))->toBe(CompleteOutcome::AlreadyDone)
        ->and(pwire()->models())->toBe(['gpt-a']);
    expect(json_encode(pendingRows()))->not->toContain('late');
    Event::assertDispatched(RunCancelled::class, 1);
});

// F4: a tool this package cannot count, which ran and threw a transport error.
it('never falls back after an uncounted tool ran and threw a connection error', function (): void {
    $flaky = new class extends Tool
    {
        public int $runs = 0;
    };
    $flaky->as('flaky')->for('Flaky')->using(function () use ($flaky): string {
        $flaky->runs++;

        throw new ConnectionException('cURL error 7: tool backend down');
    })->withoutErrorHandling();
    // A scripted secondary, so a fallback would visibly succeed.
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('flaky', 'call_f', '{}'))->reply('gpt-b', 200, fakeOpenaiText('gpt-b', 'fell back'))->install();
    $session = fallbackSession('openai', 'gpt-a', [['provider' => 'openai', 'model' => 'gpt-b']], ['flaky'], 'flaky');
    app(ToolRegistry::class)->register($flaky);
    Event::fake([RunFellBack::class]);

    expect(fn () => $session->send('go', context: fallbackContext()))->toThrow(ConnectionException::class);
    expect($flaky->runs)->toBe(1)->and(pwire()->models())->toBe(['gpt-a']);
    Event::assertNotDispatched(RunFellBack::class);
});

// F6/F7: a step another binding answered is portable even with no plan.
it('strips another binding\'s own content from history when the turn has no fallback plan', function (): void {
    pwire()->reply('gpt-a', 200, openaiTick('gpt-a'))
        ->reply('gpt-a', 500, ['error' => ['message' => 'boom', 'type' => 'server_error']])
        ->reply('gpt-b', 200, fakeOpenaiText('gpt-b', 'done'))
        ->reply('gpt-c', 200, fakeOpenaiText('gpt-c', 'next'))->install();
    $session = fallbackSession('openai', 'gpt-a', [['provider' => 'openai', 'model' => 'gpt-b']]);
    $session->send('go', context: fallbackContext());

    // Next turn, in a new process: no fallback list, another model.
    foreach ([PrismHarness::class, AgentRuntime::class, ModeRegistry::class] as $class) {
        app()->forgetInstance($class);
    }
    $next = fallbackSession('openai', 'gpt-c', []);
    $next->send('again', context: fallbackContext());

    $body = pwire()->sent[3]['body'];
    expect(pwire()->models())->toBe(['gpt-a', 'gpt-a', 'gpt-b', 'gpt-c'])
        ->and($body)->not->toContain('ENC-OWN-gpt-a')
        ->and($body)->not->toContain('rs_OWN_gpt-a')
        // The pairing id stays, or the output names no call (F7 as ruled
        // would send call_id null, which a provider refuses).
        ->and($body)->toContain('"call_id":"call_1"')
        ->and($body)->not->toContain('"call_id":null')
        ->and($body)->toContain('function_call_output')
        ->and($body)->toContain('ticked');
});

// F8: a workflow and a new conversation wait too.
it('refuses a flow model call and a new conversation while a call is pending', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');

    $codes = [];
    foreach ([
        fn () => (new PrismLlmClient('openai', 'gpt-a', $session))->complete('hi'),
        fn () => $session->newConversation(),
    ] as $attempt) {
        try {
            $attempt();
        } catch (RunNotPermitted $refused) {
            $codes[] = $refused->code();
        }
    }

    expect($codes)->toBe(['awaiting_tool', 'awaiting_tool'])
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(Thread::query()->count())->toBe(1);
});

// F10: an empty window with no reset is not forever; endpoints never share.
it('reads an empty window with no reset again after the default retry time', function (): void {
    $windows = app(LimitWindows::class);
    $now = 1_800_000_000;
    $windows->useClock(function () use (&$now): int {
        return $now;
    });
    $binding = new FallbackBinding('openai', 'gpt-a');
    $windows->observe($binding, [new ProviderRateLimit('requests', 100, 0, null)]);

    expect($windows->state($binding))->toBe(LimitWindows::EXHAUSTED);
    $now += LimitWindows::DEFAULT_RETRY_SECONDS;
    expect($windows->state($binding))->toBe(LimitWindows::UNKNOWN);
});

it('keeps the windows of two endpoints of one provider apart', function (): void {
    $windows = app(LimitWindows::class);
    $binding = new FallbackBinding('openai', 'gpt-a');
    config()->set('prism.providers.openai.url', 'https://tenant-a.example/v1');
    $windows->observe($binding, [new ProviderRateLimit('requests', 100, 0, Carbon::now()->addHour())]);
    expect($windows->state($binding))->toBe(LimitWindows::EXHAUSTED);

    config()->set('prism.providers.openai.url', 'https://tenant-b.example/v1');
    expect($windows->state($binding))->toBe(LimitWindows::UNKNOWN);
});

// F11: only the run's own worker's claims, until the LAST deadline.
it('holds only the claims of the run\'s worker, until its last deadline', function (): void {
    probe()->deadlines = [600, 1200];
    pwire()->reply('gpt-a', 200, ['id' => 'resp_2', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-a', 'usage' => openaiUsage(), 'output' => [
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"a"}', 'call_id' => 'call_a', 'name' => 'write_report'],
        ['id' => 'fc_2', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"b"}', 'call_id' => 'call_b', 'name' => 'write_report'],
    ]])->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $mine = $tasks->add('mine');
    $tasks->claim('worker-1', 60);
    $theirs = $tasks->add('theirs');
    $tasks->claim('worker-2', 60);

    $session->send('write two', context: RunContext::metadata(null, 'worker-1'));

    expect($tasks->find($mine->id)?->state)->toBe(TaskState::Held)
        ->and($tasks->find($mine->id)?->heldUntil)->toBe(1_800_001_200)
        ->and($tasks->find($theirs->id)?->state)->toBe(TaskState::Claimed);
});

it('holds no claim for a run that names no worker', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $task = $tasks->add('x');
    $tasks->claim('worker-1', 60);

    $session->send('write');

    expect($tasks->find($task->id)?->state)->toBe(TaskState::Claimed);
});

// Info: the wait between attempts is capped; it is taken holding the lock.
it('caps the wait between attempts', function (): void {
    config()->set('prism-harness.agent.fallback_backoff_ms', 600000);
    pwire()->reply('claude-a', 529, overloaded())->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'ok'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);

    $session->send('go', context: fallbackContext());

    expect(app(FallbackTimer::class)->waits)->toBe([5000]);
});

// Review round 2 (BLOCK): the structured seam, a run that fails after its
// step was held, the stream seam's actor, and a forged resume budget.

/** @return list<array<string, mixed>> every function_call_output a request carried */
function outputsSent(int $request): array
{
    $input = json_decode(pwire()->sent[$request]['body'], true)['input'] ?? [];

    return array_values(array_filter($input, fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === 'function_call_output'));
}

it('holds a structured turn whose call went pending, and records only the real output', function (bool $capped): void {
    if ($capped) {
        capConfig(1.0);
    }
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', '{"ok":true}'))->install();
    $session = pendingSession();
    $schema = new ObjectSchema('answer', 'Answer', [new BooleanSchema('ok', 'Done')], ['ok']);

    $response = $session->sendStructured('write', $schema);

    expect($response->awaitingTool())->toHaveCount(1)
        ->and($response->awaitingTool()[0]['toolCallId'])->toBe('fc_w')
        ->and($response->outcome())->toBe('awaiting_tool')
        ->and($response->stopReason())->toBe('end_turn')
        ->and($response->isEmpty())->toBeFalse()
        ->and($session->run()['status'])->toBe('awaiting_tool')
        ->and(json_encode(pendingRows()))->not->toContain(PendingTools::MARKER);
    expect(fn () => $session->send('hello'))->toThrow(RunNotPermitted::class);

    expect($session->completeTool(probe()->capabilities[0], 'written'))->toBe(CompleteOutcome::Ok);

    // The resumed request carries the real output, paired, and no marker went anywhere.
    expect(pwire()->models())->toBe(['gpt-a', 'gpt-a'])
        ->and(outputsSent(1))->toHaveCount(1)
        ->and(outputsSent(1)[0]['call_id'])->toBe('call_w')
        ->and(outputsSent(1)[0]['output'])->toBe('written');
    foreach (pwire()->sent as $sent) {
        expect(str_contains($sent['body'], PendingTools::MARKER))->toBeFalse();
    }
    expect(json_encode(pendingRows()))->toContain('written')->not->toContain(PendingTools::MARKER);
})->with(['uncapped' => false, 'capped' => true]);

it('lets a cancel unblock a session whose run failed after its step was held', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'after'))->install();
    $session = pendingSession();
    Event::listen(RunAwaitingTool::class, function (): void {
        throw new RuntimeException('listener down');
    });

    expect(fn () => $session->send('write'))->toThrow(RuntimeException::class);
    $runId = $session->run()['id'];
    expect($session->run()['status'])->toBe('failed');

    expect($session->cancel($runId))->toBe(CancelOutcome::Ok);

    $results = array_values(array_filter(pendingRows(), fn (array $row): bool => $row['type'] === 'tool_result'));
    expect($results)->toHaveCount(1)
        ->and($results[0]['payload']['tool_results'][0]['result'])->toBe('Tool call was interrupted, it may have run')
        ->and($session->pendingTools())->toBe([])
        ->and($session->completeTool(probe()->capabilities[0], 'late'))->toBe(CompleteOutcome::AlreadyDone)
        // Nothing resumed it.
        ->and(pwire()->models())->toBe(['gpt-a']);
    expect($session->send('next')->text())->toBe('after');
});

it('holds the actor\'s claim when a streamed run goes pending', function (): void {
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
    $call = ['id' => 'fc_w', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"q3"}', 'call_id' => 'call_w', 'name' => 'write_report'];
    pwire()->reply('gpt-a', 200, $sse([
        ['type' => 'response.created', 'response' => ['id' => 'resp_s', 'model' => 'gpt-a', 'created_at' => 1]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$call, 'status' => 'in_progress', 'arguments' => '']],
        ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_w', 'output_index' => 0, 'arguments' => '{"topic":"q3"}'],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $call],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_s', 'model' => 'gpt-a', 'status' => 'completed', 'usage' => openaiUsage(), 'output' => [$call]]],
    ]), ['Content-Type' => 'text/event-stream'])->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $task = $tasks->add('write q3');
    $tasks->claim('worker-1', 60);

    foreach ($session->stream('write', context: RunContext::metadata(null, 'worker-1')) as $event) {
    }

    expect($session->run()['status'])->toBe('awaiting_tool')
        ->and($tasks->find($task->id)?->state)->toBe(TaskState::Held)
        ->and($tasks->claim('worker-2', 60))->toBeNull();
});

it('never lets a forged resume record lift the configured cost cap', function (): void {
    // $0.10 reserved per call, $0.01 spent. Under the configured $0.105 cap
    // a resumed turn could make one call at most.
    capConfig(0.105);
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, openaiTick('gpt-a', 'call_t'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'over the cap'))->install();
    $session = pendingSession('pending', ['write_report', 'tick']);
    $session->send('write');
    $record = $session->pendingToolRecord();
    $record['resume'] = ['actor' => null, 'steps_left' => 10, 'cost_left' => 1e9];
    $session->putPendingToolRecord($record);

    try {
        $session->completeTool(probe()->capabilities[0], 'written');
    } catch (RunNotPermitted) {
    }

    expect(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
});

// A cancelled pending call had STARTED (its start returned before the step
// was held), so it may have run: never "Not run". A call the cancel reached
// before its tool ran never starts, and says so.
it('tells the model a cancelled call that never started was not run, and starts nothing', function (): void {
    $session = pendingSession('pending', ['stopper', 'write_report']);
    app(ToolRegistry::class)->register((new Tool)->as('stopper')->for('Stop')->using(function () use ($session): string {
        $session->cancel($session->run()['id']);

        return 'stopped';
    }));
    pwire()->reply('gpt-a', 200, ['id' => 'resp_two', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-a', 'usage' => openaiUsage(), 'output' => [
        ['id' => 'fc_s', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{}', 'call_id' => 'call_s', 'name' => 'stopper'],
        ['id' => 'fc_w', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"q3"}', 'call_id' => 'call_w', 'name' => 'write_report'],
    ]])->install();

    try {
        $session->send('write');
    } catch (RunNotPermitted) {
    }

    $results = [];
    foreach (pendingRows() as $row) {
        foreach ($row['type'] === 'tool_result' ? $row['payload']['tool_results'] : [] as $result) {
            $results[$result['tool_name']] = $result['result'];
        }
    }
    expect(probe()->starts)->toBe(0)
        ->and($results['write_report'] ?? null)->toStartWith('Not run: this run was stopped before this call was started.')
        ->and($session->pendingTools())->toBe([])
        ->and($session->run()['status'])->toBe('cancelled');
});

// Review round 3 (PASS WITH WARNINGS, fixed to green).

/** @return ArrayObject<int, string> each cancel event, by class and state, as it fires */
function cancelEvents(): ArrayObject
{
    $seen = new ArrayObject;
    Event::listen([RunCancelRequested::class, RunCancelled::class, HeldToolsCancelled::class], function (object $event) use ($seen): void {
        $seen[] = match (true) {
            $event instanceof RunCancelRequested => 'requested:'.$event->state,
            $event instanceof HeldToolsCancelled => 'held-cancelled:'.implode(',', $event->toolCallIds),
            default => 'cancelled',
        };
    });

    return $seen;
}

// R3-F1: a cancel that lands inside the tool's own handle() starts nothing.
it('starts nothing when the run is cancelled inside the pending tool\'s handle', function (): void {
    $session = pendingSession('pending', ['cancel_then_pend']);
    app(ToolRegistry::class)->register((new Tool)->as('cancel_then_pend')->for('Cancels, then pends')
        ->using(function () use ($session): PendingTool {
            $session->cancel($session->run()['id']);

            return PendingTool::start(function (string $capability): void {
                probe()->starts++;
                probe()->capabilities[] = $capability;
            }, 900);
        }));
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('cancel_then_pend', 'call_c', '{}'))->install();

    try {
        $session->send('go');
    } catch (RunNotPermitted) {
    }

    $results = [];
    foreach (pendingRows() as $row) {
        foreach ($row['type'] === 'tool_result' ? $row['payload']['tool_results'] : [] as $result) {
            $results[] = $result['result'];
        }
    }
    expect(probe()->starts)->toBe(0)
        ->and($results)->toBe([CancelGuardedTool::REFUSAL])
        ->and($session->pendingToolRecord())->toBeNull()
        ->and($session->run()['status'])->toBe('cancelled');
});

// R3-F2: the mark check runs before anything about the step is written.
it('writes no record and holds no claim when a mark is found outside the held step', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'unused'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $task = $tasks->add('write q3');
    $tasks->claim('worker-1', 60);
    $runtime = app(AgentRuntime::class);
    $marks = new ReflectionProperty(PendingTools::class, 'marks');
    $marks->setValue(null, ['n1' => 'run_x', 'n2' => 'run_x']);
    $record = ['run_id' => 'run_x', 'held' => [], 'journal' => [], 'tool_names' => [], 'calls' => [
        ['id' => 'n2', 'hash' => str_repeat('a', 64), 'tool_call_id' => null, 'tool_name' => 'write_report', 'deadline_at' => 1_800_000_900, 'handle' => null, 'status' => 'starting', 'output' => null],
    ]];
    $session->putPendingToolRecord($record);
    $call = fn (string $id): AssistantMessage => new AssistantMessage('', [new ToolCall($id, 'write_report', [])]);
    $result = fn (string $id, string $nonce): ToolResultMessage => new ToolResultMessage([new ToolResult($id, 'write_report', [], PendingTools::MARKER.$nonce)]);
    $readers = new ReflectionProperty(AgentRuntime::class, 'readingRuns');
    $readers->getValue($runtime)['run_x'] = RunContext::metadata(null, 'worker-1');
    $hold = new ReflectionMethod(AgentRuntime::class, 'holdPendingStep');

    expect(fn () => $hold->invoke($runtime, $session, 'run_x', [$call('a'), $result('a', 'n1'), $call('b'), $result('b', 'n2')], []))
        ->toThrow(LogicException::class);
    expect($session->pendingToolRecord())->toBe($record)
        ->and($tasks->find($task->id)?->state)->toBe(TaskState::Claimed);
});

// R3-F3 (ruling): an ended run holding a step. What is cancelled is the held
// tool, not the run: it keeps the status it ended with (its answer may have
// reached the person; billing reads it), and the pair closes with
// HeldToolsCancelled, never RunCancelled (G-285: that replaces a run's end).
it('cancels the held tools of an ended run, which keeps its status', function (string $ended): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');
    $runId = $session->run()['id'];
    $ended === 'failed' ? $session->failRun($runId, 'listener') : $session->completeRun($runId, 'stop');
    $seen = cancelEvents();

    expect($session->cancel($runId))->toBe(CancelOutcome::Ok);

    expect($seen->getArrayCopy())->toBe(['requested:ended_holding', 'held-cancelled:fc_w'])
        ->and($session->run()['status'])->toBe($ended)
        ->and($session->run()['held_cancelled'] ?? null)->toBeTrue()
        ->and($session->cancelRequestedFor($runId))->toBeFalse()
        ->and($session->pendingTools())->toBe([])
        ->and($session->cancel($runId))->toBe(CancelOutcome::NotRunning)
        ->and($session->completeTool(probe()->capabilities[0], 'late'))->toBe(CompleteOutcome::AlreadyDone)
        ->and(pwire()->models())->toBe(['gpt-a']);
})->with(['failed', 'completed']);

// R3-F4: a start that dispatched and then threw may have run.
it('reads a start that dispatched then threw as interrupted, never not run', function (): void {
    probe()->throwOnStart = true;
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'after'))->install();
    $session = pendingSession();

    $session->send('write');

    expect(probe()->starts)->toBe(1)
        ->and(outputsSent(1)[0]['output'])->toBe('Tool call was interrupted, it may have run')
        ->and(pwire()->sent[1]['body'])->not->toContain('Not run');
});

// R3-F5: with an uncounted tool offered, no failure of the step falls back,
// a provider-mapped one included: the tool may have raised it. Core turns a
// bare PrismException from a tool into its result, so the one that escapes
// the step is a tool's own error carrying the 429 as its previous.
it('never falls back after an uncounted tool raised a provider-mapped 429', function (): void {
    $flaky = new class extends Tool
    {
        public int $runs = 0;
    };
    $flaky->as('flaky')->for('Flaky')->using(function () use ($flaky): string {
        $flaky->runs++;

        throw new RuntimeException('tool backend said 429', 0, PrismRateLimitedException::make([], 30));
    })->withoutErrorHandling();
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('flaky', 'call_f', '{}'))->reply('gpt-b', 200, fakeOpenaiText('gpt-b', 'fell back'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'retried'))->install();
    // Its own account: the 429 cannot mark the secondary's window exhausted,
    // so nothing but the uncounted-tool rule stands between it and a fallback.
    $session = fallbackSession('openai', 'gpt-a', [['provider' => 'openai', 'model' => 'gpt-b', 'account' => 'other']], ['flaky'], 'flaky');
    app(ToolRegistry::class)->register($flaky);
    Event::fake([RunFellBack::class]);

    expect(fn () => $session->send('go', context: fallbackContext()))->toThrow(RuntimeException::class, 'tool backend said 429');
    expect($flaky->runs)->toBe(1)->and(pwire()->models())->toBe(['gpt-a']);
    Event::assertNotDispatched(RunFellBack::class);
});

// R3-F7, superseded by G-489: the stored record names no actor a resume acts
// for. One forged there is ignored, and the turn resumes as whoever completed
// the call (here none, so no claims), never as the turn that went pending.
it('ignores an actor forged into the resume record, and resumes as the completer', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed'))->install();
    $session = pendingSession();
    $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    $record = $session->pendingToolRecord();
    $record['resume']['actor'] = 'worker-2';
    $session->putPendingToolRecord($record);

    expect($session->completeTool(probe()->capabilities[0], 'written'))->toBe(CompleteOutcome::Ok)
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a'])
        ->and(json_encode(pendingRows()))->toContain('written');
});

// G-489 delta review: the run row still says which run may resume on its own,
// so a resume forged into the record never resumes a host-context run.
it('never resumes a host-context run on a resume forged into its record', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'never'))->install();
    $session = pendingSession();
    $session->send('write', context: fallbackContext(cap: 1.0));
    $record = $session->pendingToolRecord();
    $record['resume'] = ['steps_left' => 10, 'cost_left' => null];
    $session->putPendingToolRecord($record);

    expect($session->completeTool(probe()->capabilities[0], 'written'))->toBe(CompleteOutcome::Ok)
        ->and(pwire()->models())->toBe(['gpt-a']);
});

// Review round 4 (PASS WITH WARNINGS, fixed to green).

/**
 * Run `$interleave` once, as another process would, right after the session's
 * pending record is next read: inside cancel()'s first look at the run.
 */
function interleaveAfterPendingRead(Session $session, Closure $interleave): void
{
    $fired = false;
    DB::listen(function ($query) use ($session, $interleave, &$fired): void {
        if ($fired || ! in_array($session->key().':pending-tools', $query->bindings, true) || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            return;
        }
        $fired = true;
        $interleave();
    });
}

// R4-1: the held cancel never writes the whole state outside the session
// lock, so a turn that began meanwhile is never overwritten with a stale row.
it('never restores a stale run row when a new turn begins during an ended run\'s held cancel', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');
    $x = $session->run()['id'];
    $session->failRun($x, 'listener');
    $y = 'run_'.str_repeat('b', 24);
    interleaveAfterPendingRead($session, function () use ($y): void {
        // Another process: the job completed and a new turn began.
        $other = pendingSession();
        $other->putPendingToolRecord(null);
        $other->beginRun($y, 'chat', 'openai', 'gpt-a');
    });

    $session->cancel($x);

    $fresh = pendingSession();
    expect($fresh->run()['id'])->toBe($y)
        ->and($fresh->run()['status'])->toBe('running')
        ->and($fresh->cancel($y))->toBe(CancelOutcome::Ok);
});

// R4-2: a completion that settles the record while the cancel decides leaves
// nothing half-open: no mark, no requested event, NotRunning.
it('opens no cancel pair when a completion settles the held step during the cancel', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');
    $x = $session->run()['id'];
    $session->failRun($x, 'listener');
    $capability = probe()->capabilities[0];
    interleaveAfterPendingRead($session, function () use ($capability): void {
        expect(pendingSession()->completeTool($capability, 'written'))->toBe(CompleteOutcome::Ok);
    });
    $seen = cancelEvents();

    expect($session->cancel($x))->toBe(CancelOutcome::NotRunning);

    $fresh = pendingSession();
    expect($seen->getArrayCopy())->toBe([])
        ->and($fresh->heldCancelRequestedFor($x))->toBeFalse()
        ->and($fresh->run()['status'])->toBe('failed')
        ->and(json_encode(pendingRows()))->toContain('written');
});

// R4 info: a pending tool refused at open reads as refused in the step stream.
it('labels a pending tool refused at open as refused in the step stream', function (): void {
    $sse = fn (array $events): string => implode('', array_map(fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
    $call = ['id' => 'fc_w', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"q3"}', 'call_id' => 'call_w', 'name' => 'write_report'];
    $answer = ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'ok', 'annotations' => []]]];
    pwire()->reply('gpt-a', 200, $sse([
        ['type' => 'response.created', 'response' => ['id' => 'resp_s', 'model' => 'gpt-a', 'created_at' => 1]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$call, 'status' => 'in_progress', 'arguments' => '']],
        ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_w', 'output_index' => 0, 'arguments' => '{"topic":"q3"}'],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $call],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_s', 'model' => 'gpt-a', 'status' => 'completed', 'usage' => openaiUsage(), 'output' => [$call]]],
    ]), ['Content-Type' => 'text/event-stream'])->reply('gpt-a', 200, $sse([
        ['type' => 'response.created', 'response' => ['id' => 'resp_t', 'model' => 'gpt-a', 'created_at' => 2]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$answer, 'status' => 'in_progress', 'content' => []]],
        ['type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0, 'delta' => 'ok'],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $answer],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_t', 'model' => 'gpt-a', 'status' => 'completed', 'usage' => openaiUsage(), 'output' => [$answer]]],
    ]), ['Content-Type' => 'text/event-stream'])->install();
    probe()->deadline = 0;
    $session = pendingSession();

    $results = array_values(array_filter(iterator_to_array($session->streamSteps('write'), false),
        fn (RunStep $step): bool => $step->type === RunStep::TOOL_RESULT));

    expect(probe()->starts)->toBe(0)
        ->and($results)->toHaveCount(1)
        ->and($results[0]->data['refused'])->toBeTrue();
});

// R5: cancelling an ended run's held tools takes the session lock. Busy:
// SessionLocked, nothing written, nothing announced; calling again works.
it('throws SessionLocked having written nothing when the session lock is held', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');
    $x = $session->run()['id'];
    $session->failRun($x, 'listener');
    $seen = cancelEvents();
    $release = pendingSession()->holdFencedLock(30, 0);

    try {
        expect(fn () => $session->cancel($x))->toThrow(SessionLocked::class);
    } finally {
        $release();
    }

    expect($seen->getArrayCopy())->toBe([])
        ->and(pendingSession()->heldCancelRequestedFor($x))->toBeFalse()
        ->and(pendingSession()->run())->not->toHaveKey('held_cancelled');
    // Called again once the lock is free, it goes through.
    expect($session->cancel($x))->toBe(CancelOutcome::Ok)
        ->and($seen->getArrayCopy())->toBe(['requested:ended_holding', 'held-cancelled:fc_w']);
});
