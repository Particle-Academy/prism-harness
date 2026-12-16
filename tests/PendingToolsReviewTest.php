<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Enums\TaskState;
use Prism\Harness\Events\RunCancelled;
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
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\PendingTools;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ProviderRateLimit;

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
function offeredTools(int $request): array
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
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->reply('gpt-a', 200, openaiText('gpt-a', 'done'))->install();
    $session = pendingSession('pending', ['write_report', 'tick']);

    $session->send('write', ['write_report']);
    $session->completeTool(probe()->capabilities[0], 'written');

    expect(pwire()->models())->toBe(['gpt-a', 'gpt-a'])
        ->and(offeredTools(0))->toBe(['write_report'])
        // Never the mode's whole ceiling: tick was not offered to the turn.
        ->and(offeredTools(1))->toBe(['write_report']);
});

it('counts the resumed turn against what the run had left of its cap', function (): void {
    // $0.10 reserved per call, $0.01 spent: 0.095 is left after the first
    // call, less than the second call's reservation. A fresh cap would allow it.
    capConfig(0.105);
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->reply('gpt-a', 200, openaiText('gpt-a', 'never'))->install();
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
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->install();
    $session = pendingSession();

    $session->send('write', context: fallbackContext(cap: 1.0));
    expect($session->completeTool(probe()->capabilities[0], 'written'))->toBe(CompleteOutcome::Ok)
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and($session->pendingTools())->toBe([]);

    // The host resumes with its own context.
    pwire()->reply('gpt-a', 200, openaiText('gpt-a', 'resumed by the host'));
    expect($session->send('', context: fallbackContext(cap: 1.0))->text())->toBe('resumed by the host');
});

// F2: the capability is never an argument a trace keeps.
it('keeps the capability out of a stack trace taken with arguments on', function (): void {
    $previous = ini_set('zend.exception_ignore_args', '0');
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->install();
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
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->install();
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
        ->and($results[0]['payload']['tool_results'][0]['result'])->toBe(PendingTools::CANCELLED_TEXT)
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
    pwire()->reply('gpt-a', 200, openaiCall('flaky', 'call_f', '{}'))->reply('gpt-b', 200, openaiText('gpt-b', 'fell back'))->install();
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
        ->reply('gpt-b', 200, openaiText('gpt-b', 'done'))
        ->reply('gpt-c', 200, openaiText('gpt-c', 'next'))->install();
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
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->install();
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
    pwire()->reply('gpt-a', 200, openaiCall('write_report'))->install();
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
    pwire()->reply('claude-a', 529, overloaded())->reply('gpt-a', 200, openaiText('gpt-a', 'ok'))->install();
    $session = fallbackSession('anthropic', 'claude-a', [['provider' => 'openai', 'model' => 'gpt-a']]);

    $session->send('go', context: fallbackContext());

    expect(app(FallbackTimer::class)->waits)->toBe([5000]);
});
