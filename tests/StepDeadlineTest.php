<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Prism\Harness\Events\RunCancelled;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\StepDeadlineExceeded;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Support\StepDeadline;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismInvalidStreamDeadlineException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Tool;
use Psr\Http\Message\RequestInterface;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/CallBudgetFixtures.php';

/*
 * G-430: a per-step deadline, from the caller, else the run's remaining
 * max_seconds. Every test here reads what reached the TRANSPORT: the options
 * Laravel's HTTP client handed its handler, behind a real provider handler,
 * or (for the step loop) the clientOptions() core received per request.
 */

afterEach(function (): void {
    StreamDeadline::useClock(null);
});

function deadlineSession(): Session
{
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');

    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Deadline']))->session('chat');
}

function deadlineAnthropicSse(array $deltas = ['done']): string
{
    $events = [
        ['message_start', ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 5, 'output_tokens' => 1]]]],
        ['content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]],
        ...array_map(fn (string $text): array => ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]]], $deltas),
        ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]],
        ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]]],
        ['message_stop', ['type' => 'message_stop']],
    ];

    return implode('', array_map(fn (array $e): string => 'event: '.$e[0]."\ndata: ".json_encode($e[1])."\n\n", $events));
}

function deadlineAnthropicText(string $text = 'done'): string
{
    return (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 5, 'output_tokens' => 2]]);
}

/**
 * Fake the transport, recording the options of every request it is handed.
 *
 * @param  ArrayObject<int, array<string, mixed>>  $seen
 */
function deadlineRecordTransport(ArrayObject $seen, bool $stream, ?Closure $during = null, array $deltas = ['done']): void
{
    Http::fake(['*' => function (HttpRequest $request, array $options) use ($seen, $stream, $during, $deltas) {
        $seen[] = $options;
        if ($during !== null) {
            $during();
        }

        return $stream
            ? Http::response(deadlineAnthropicSse($deltas), 200, ['Content-Type' => 'text/event-stream'])
            : Http::response(deadlineAnthropicText(), 200);
    }]);
}

function deadlineDrainStream(Session $session, ?RunContext $context = null): void
{
    foreach ($session->stream('go', context: $context) as $event) {
    }
}

it('sends a mode\'s step deadline to the transport on send()', function (): void {
    config()->set('prism-harness.agent.modes.chat.step_deadline', 840);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: false);

    deadlineSession()->send('go');

    expect($seen)->toHaveCount(1)
        ->and($seen[0]['timeout'])->toEqual(840)
        ->and($seen[0]['stream_deadline'])->toEqual(840);
});

it('sends the per-call deadline to a streamed step, past the app-wide 300 s', function (): void {
    config()->set('prism.stream_deadline', 300);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true);

    deadlineDrainStream(deadlineSession()->withStepDeadline(840));

    expect($seen)->toHaveCount(1)
        ->and($seen[0]['stream_deadline'])->toEqual(840)
        // Core lowers timeout and read_timeout to the deadline, never above it.
        ->and((float) $seen[0]['timeout'])->toBeLessThanOrEqual(840.0);
});

it('sends the app-wide harness step deadline on sendStructured()', function (): void {
    config()->set('prism-harness.agent.step_deadline', '840.5');
    $seen = new ArrayObject;
    Http::fake(['*' => function (HttpRequest $request, array $options) use ($seen) {
        $seen[] = $options;

        return Http::response(deadlineAnthropicText('{"ok":true}'), 200);
    }]);

    deadlineSession()->sendStructured('go', new ObjectSchema('answer', 'Answer', [new BooleanSchema('ok', 'Done')], ['ok']));

    expect($seen)->toHaveCount(1)->and($seen[0]['timeout'])->toEqual(840.5)->and($seen[0]['stream_deadline'])->toEqual(840.5);
});

it('lets the per-call override outrank the mode, and the mode outrank the app', function (): void {
    config()->set('prism-harness.agent.step_deadline', 100);
    config()->set('prism-harness.agent.modes.chat.step_deadline', 200);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: false);

    $session = deadlineSession();
    $session->send('mode');
    $session->withStepDeadline(300)->send('call');
    $session->withStepDeadline(null)->send('mode again');

    expect(array_map(fn (array $o): mixed => $o['stream_deadline'], $seen->getArrayCopy()))->toEqual([200, 300, 200]);
});

it('never lets a step outlive the run: a caller deadline above the remaining max_seconds is cut to it', function (): void {
    config()->set('prism-harness.agent.max_seconds', 60);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true);

    deadlineDrainStream(deadlineSession()->withStepDeadline(840));

    expect($seen)->toHaveCount(1)
        ->and((float) $seen[0]['stream_deadline'])->toBeLessThanOrEqual(60.0)->toBeGreaterThan(55.0)
        ->and((float) $seen[0]['timeout'])->toBeLessThanOrEqual(60.0);
});

it('falls back to the run\'s remaining max_seconds when nobody set a deadline', function (): void {
    // The operator's stream deadline off, so the remaining time is the only bound.
    config()->set('prism.stream_deadline', 0);
    config()->set('prism-harness.agent.max_seconds', 840);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true);

    deadlineDrainStream(deadlineSession());

    expect((float) $seen[0]['stream_deadline'])->toBeLessThanOrEqual(840.0)->toBeGreaterThan(835.0);
});

it('holds a huge run budget fallback to core\'s one-day maximum rather than handing core a value it refuses', function (): void {
    config()->set('prism.stream_deadline', 0);
    config()->set('prism-harness.agent.max_seconds', 10_000_000);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true);

    deadlineDrainStream(deadlineSession());

    expect($seen[0]['stream_deadline'])->toEqual(86400);
});

it('sets nothing when there is no deadline and no run time budget, leaving core\'s defaults as they were', function (): void {
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: false);

    deadlineSession()->send('go');

    expect($seen[0])->not->toHaveKey('stream_deadline')
        ->and($seen[0]['timeout'])->toEqual((int) config('prism.request_timeout'));
});

it('gives every step of a multi-step run its own deadline, on the plain and the capped paths', function (string $shape, bool $capped): void {
    $session = callBudgetSession('deadline-'.$shape.($capped ? '-capped' : ''));
    $session->withStepDeadline(120);
    $fake = Prism::fake(callBudgetResponses($shape, true, [0.04, 0.04, 0.04]));
    $run = $capped ? callBudgetContext(10.0) : RunContext::root('deadline-root', new RunBudget(10, maxSeconds: 600));

    callBudgetRun($shape, $session, $run);

    $fake->assertRequest(function (array $requests): void {
        expect($requests)->toHaveCount(3);
        foreach ($requests as $request) {
            expect($request->clientOptions()['stream_deadline'])->toEqual(120)
                ->and($request->clientOptions()['timeout'])->toEqual(120);
        }
    });
})->with(['text', 'structured', 'stream'])->with(['uncapped' => false, 'capped' => true]);

it('refuses a hostile per-call deadline before anything is sent', function (float|int $value): void {
    Http::fake();
    $session = deadlineSession();

    expect(fn () => $session->withStepDeadline($value))->toThrow(InvalidArgumentException::class, 'step_deadline');
    Http::assertNothingSent();
})->with([
    'huge' => [1e9],
    'one past a day' => [86400.001],
    'infinite' => [INF],
    'negative infinite' => [-INF],
    'not a number' => [NAN],
    'zero' => [0],
    'negative zero' => [-0.0],
    'negative' => [-1],
    'below a millisecond' => [0.0001],
]);

it('refuses a malformed mode or app deadline before any provider call or run row', function (string $key, mixed $value): void {
    config()->set($key, $value);
    Http::fake();
    $started = 0;
    Event::listen(RunStarted::class, function () use (&$started): void {
        $started++;
    });

    expect(fn () => deadlineSession()->send('go'))->toThrow(InvalidArgumentException::class, 'step_deadline');
    Http::assertNothingSent();
    expect($started)->toBe(0);
})->with(function (): array {
    $cases = [];
    foreach (['mode' => 'prism-harness.agent.modes.chat.step_deadline', 'app' => 'prism-harness.agent.step_deadline'] as $where => $key) {
        foreach (['word' => 'abc', 'negative' => '-5', 'exponent' => '8.4e2', 'padded' => ' 840', 'trailing' => '840 ',
            'fullwidth digits' => '８４０', 'bool' => true, 'zero' => 0, 'list' => [840], 'nan' => NAN, 'infinite' => INF,
            'huge' => 1e9, 'too precise' => '840.0001', 'hex' => '0x348'] as $label => $value) {
            $cases[$where.' '.$label] = [$key, $value];
        }
    }

    return $cases;
});

it('treats an empty HARNESS_STEP_DEADLINE as unset', function (): void {
    config()->set('prism-harness.agent.step_deadline', '');
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: false);

    deadlineSession()->send('go');

    expect($seen[0])->not->toHaveKey('stream_deadline');
});

it('bounds a step by its own deadline when the app-wide PRISM_STREAM_DEADLINE is malformed', function (): void {
    config()->set('prism.stream_deadline', 'abc');
    config()->set('prism-harness.agent.modes.chat.step_deadline', 120);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true);

    deadlineDrainStream(deadlineSession());

    expect($seen)->toHaveCount(1)->and($seen[0]['stream_deadline'])->toEqual(120);
});

it('fails closed, never unbounded, on a malformed PRISM_STREAM_DEADLINE with no step deadline', function (): void {
    config()->set('prism.stream_deadline', 'abc');
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true);

    $caught = null;
    try {
        deadlineDrainStream(deadlineSession());
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    $chain = [];
    for ($f = $caught; $f instanceof Throwable; $f = $f->getPrevious()) {
        $chain[] = $f::class;
    }
    expect($chain)->toContain(PrismInvalidStreamDeadlineException::class)
        ->and($seen)->toHaveCount(0);
});

it('ends a streamed step that passed its deadline with step_deadline_exceeded, and records nothing it read late', function (): void {
    config()->set('prism-harness.agent.modes.chat.step_deadline', 120);
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true, during: function () use (&$now): void {
        $now = 121.0;
    });
    $session = deadlineSession();

    $caught = null;
    try {
        deadlineDrainStream($session);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($caught)->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($caught->code())->toBe('step_deadline_exceeded')
        ->and($caught->seconds)->toEqual(120.0)
        ->and($session->thread()->storedMessages()->where('type', 'assistant')->count())->toBe(0);
});

it('ends a non-streamed step whose transport timed out at its deadline with step_deadline_exceeded', function (): void {
    config()->set('prism-harness.agent.modes.chat.step_deadline', 120);
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    Http::fake(['*' => function () use (&$now) {
        $now = 120.5;

        throw new ConnectionException('cURL error 28: Operation timed out');
    }]);

    expect(fn () => deadlineSession()->send('go'))->toThrow(StepDeadlineExceeded::class);
});

it('leaves an early transport failure as it was: not every timeout is the step deadline', function (): void {
    config()->set('prism-harness.agent.modes.chat.step_deadline', 120);
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    Http::fake(['*' => function () use (&$now) {
        $now = 3.0;

        throw new ConnectionException('Connection refused');
    }]);

    $caught = null;
    try {
        deadlineSession()->send('go');
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($caught)->not->toBeNull()->not->toBeInstanceOf(StepDeadlineExceeded::class);
});

it('takes the config key on its own, with HARNESS_STEP_DEADLINE unset (Moic ships config files, never env)', function (string $key): void {
    putenv('HARNESS_STEP_DEADLINE');
    unset($_ENV['HARNESS_STEP_DEADLINE'], $_SERVER['HARNESS_STEP_DEADLINE']);
    expect(getenv('HARNESS_STEP_DEADLINE'))->toBeFalse()
        ->and(config('prism-harness.agent.step_deadline'))->toBeNull();
    config()->set($key, 840);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true);

    deadlineDrainStream(deadlineSession());

    expect($seen[0]['stream_deadline'])->toEqual(840);
})->with(['app' => 'prism-harness.agent.step_deadline', 'mode' => 'prism-harness.agent.modes.chat.step_deadline']);

/**
 * Stream a run, moving the injected clock to $at[n] when the nth text delta arrives.
 *
 * @param  array<int, float>  $at
 * @return array{0: ?Throwable, 1: list<string>}
 */
function deadlineStreamWithClock(Session $session, ?RunContext $context, array $at, float &$now, ?Closure $onDelta = null): array
{
    $texts = [];
    $caught = null;
    try {
        $first = true;
        foreach ($session->stream('go', context: $context) as $event) {
            if ($first && $onDelta !== null) {
                // 0: the step's first event, before the first read between chunks.
                $onDelta(0);
            }
            $first = false;
            if ($event instanceof TextDeltaEvent) {
                $texts[] = $event->delta;
                $now = $at[count($texts)] ?? $now;
                if ($onDelta !== null) {
                    $onDelta(count($texts));
                }
            }
        }
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    return [$caught, $texts];
}

it('ends a run whose remaining max_seconds runs out mid-stream EXACTLY as a spent time budget, keeping the partial text', function (): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true, deltas: ['The answer ', 'so far', ' never arrives']);
    $failed = [];
    Event::listen(RunFailed::class, function ($event) use (&$failed): void {
        $failed[] = $event;
    });
    $session = deadlineSession()->withStepDeadline(840);

    // The step asked for 840 s; the run has 60 s left, so the run's time is what bounds it.
    [$caught, $texts] = deadlineStreamWithClock($session, RunContext::root('time-root', new RunBudget(10, maxSeconds: 60)), [2 => 61.0], $now);

    expect($caught)->toBeInstanceOf(RunNotPermitted::class)
        ->and($caught)->not->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($caught->code())->toBe('run_not_permitted')
        ->and($caught->reason())->toStartWith('time budget exhausted (')
        ->and($caught->getMessage())->toStartWith('This run may not proceed: time budget exhausted (')
        ->and($caught->partialText())->toBe('The answer so far')
        ->and($texts)->toBe(['The answer ', 'so far'])
        ->and($session->run()['status'] ?? null)->toBe('failed')
        ->and($session->run()['failure'] ?? null)->toBe('budget')
        ->and($failed)->toHaveCount(1)
        // Never recorded as an answer that would replay as finished.
        ->and($session->thread()->storedMessages()->where('type', 'assistant')->count())->toBe(0);
});

it('ends a run as the between-steps time check does: the same refusal, status and event', function (): void {
    // The reference: a run with no time left is refused before its step.
    $failed = [];
    Event::listen(RunFailed::class, function ($event) use (&$failed): void {
        $failed[] = $event;
    });
    Http::fake();
    $session = deadlineSession();
    $root = RunContext::root('spent-root', new RunBudget(10, maxSeconds: 0));
    $caught = null;
    try {
        deadlineDrainStream($session, $root);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($caught)->toBeInstanceOf(RunNotPermitted::class)
        ->and($caught->code())->toBe('run_not_permitted')
        ->and($caught->reason())->toStartWith('time budget exhausted (')
        ->and($session->run()['failure'] ?? null)->toBe('budget');
});

it('ends a step whose OWN deadline ran out mid-stream with step_deadline_exceeded, keeping the partial text', function (): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true, deltas: ['partial ', 'text', ' lost']);
    $session = deadlineSession()->withStepDeadline(120);

    [$caught, $texts] = deadlineStreamWithClock($session, RunContext::root('own-root', new RunBudget(10, maxSeconds: 3600)), [2 => 121.0], $now);

    expect($caught)->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($caught->code())->toBe('step_deadline_exceeded')
        ->and($caught->partialText())->toBe('partial text')
        ->and($session->thread()->storedMessages()->where('type', 'assistant')->count())->toBe(0);
});

it('reads the cancel flag at most once per 250 ms of the injected clock while a step streams', function (): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true, deltas: array_fill(0, 12, 'x'));
    $root = RunContext::root('poll-root', new RunBudget(10));
    $reads = 0;
    $root->ledger->watchCancel(function () use (&$reads): bool {
        $reads++;

        return false;
    });
    $at = [];
    $session = deadlineSession();

    // Every chunk of the step inside 250 ms: one read, between its first event and its last chunk.
    [$caught] = deadlineStreamWithClock($session, $root, [], $now, function (int $n) use (&$reads, &$at): void {
        $at[$n] = $reads;
    });
    expect($caught)->toBeNull()->and($at[12] - $at[0])->toBe(1);

    // The same chunks 300 ms apart: a read after each.
    $now = 0.0;
    $at = [];
    [$caught] = deadlineStreamWithClock($session, $root, array_combine(range(1, 12), array_map(fn (int $i): float => $i * 0.3, range(1, 12))), $now,
        function (int $n) use (&$reads, &$at): void {
            $at[$n] = $reads;
        });
    expect($caught)->toBeNull()->and($at[12] - $at[1])->toBe(11);
});

it('stops a streamed step within one chunk after the next cancel read', function (): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true, deltas: ['a', 'b', 'c', 'd', 'e', 'f']);
    $runId = null;
    Event::listen(RunStarted::class, function (RunStarted $event) use (&$runId): void {
        $runId = $event->runId;
    });
    $session = deadlineSession();
    $cancelled = [];
    Event::listen(RunCancelled::class, function ($event) use (&$cancelled): void {
        $cancelled[] = $event;
    });

    // Stop at chunk 2; the clock reaches the next read at chunk 3.
    [$caught, $texts] = deadlineStreamWithClock($session, null, [3 => 0.3], $now, function (int $n) use (&$runId, $session): void {
        if ($n === 2) {
            expect($session->cancel((string) $runId)->value)->toBe('ok');
        }
    });

    expect($caught)->toBeInstanceOf(RunNotPermitted::class)
        ->and($caught->code())->toBe('run_cancelled')
        ->and($texts)->toBe(['a', 'b', 'c'])
        ->and($caught->partialText())->toBe('abc')
        ->and($session->run()['status'] ?? null)->toBe('cancelled')
        ->and($cancelled)->toHaveCount(1);
});

it('stops a streamSteps() step cancelled while it was being asked for, at its first chunk, and records none of it', function (): void {
    $runId = null;
    Event::listen(RunStarted::class, function (RunStarted $event) use (&$runId): void {
        $runId = $event->runId;
    });
    $session = deadlineSession();
    $outcome = null;
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true, during: function () use (&$runId, &$outcome, $session): void {
        $outcome = $session->cancel((string) $runId);
    }, deltas: ['never ', 'kept']);

    $caught = null;
    try {
        iterator_to_array($session->streamSteps('go'), false);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($outcome?->value)->toBe('ok')
        ->and($caught)->toBeInstanceOf(RunNotPermitted::class)
        ->and($caught->code())->toBe('run_cancelled')
        ->and($caught->partialText())->toBeNull()
        ->and($session->run()['status'] ?? null)->toBe('cancelled')
        ->and($session->thread()->storedMessages()->where('type', 'assistant')->count())->toBe(0);
});

it('labels a step the one-day cap bound as the step\'s own deadline, not the run\'s time running out', function (): void {
    config()->set('prism.stream_deadline', 0);
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true, deltas: ['a', 'b']);

    [$caught] = deadlineStreamWithClock(deadlineSession(), RunContext::root('cap-root', new RunBudget(10, maxSeconds: 10_000_000)), [1 => 86401.0], $now);

    expect($seen[0]['stream_deadline'])->toEqual(86400)
        ->and($caught)->toBeInstanceOf(StepDeadlineExceeded::class);
});

it('keeps partial text out of the refusal\'s trace arguments, on both bounds', function (string $bound): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true, deltas: ['SECRETPART', 'XY', ' lost']);
    $session = deadlineSession()->withStepDeadline($bound === 'step' ? 120 : 840);
    $budget = $bound === 'step' ? 3600 : 60;

    [$caught] = deadlineStreamWithClock($session, RunContext::root('trace-'.$bound, new RunBudget(10, maxSeconds: $budget)), [2 => 900.0], $now);

    expect($caught)->not->toBeNull()->and($caught->partialText())->toBe('SECRETPARTXY');
    $arguments = [];
    foreach ($caught->getTrace() as $frame) {
        foreach ($frame['args'] ?? [] as $argument) {
            if (is_string($argument)) {
                $arguments[] = $argument;
            }
        }
    }
    expect(implode('|', $arguments))->not->toContain('SECRETPART')
        ->and((string) $caught)->not->toContain('SECRETPART');
})->with(['step', 'run']);

it('never discards a completed streamed step: a cancel read after its stream end keeps its answer', function (): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $runId = null;
    Event::listen(RunStarted::class, function (RunStarted $event) use (&$runId): void {
        $runId = $event->runId;
    });
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true, deltas: ['kept ', 'answer']);
    $session = deadlineSession();

    $caught = null;
    try {
        foreach ($session->stream('go') as $event) {
            if ($event instanceof StreamEndEvent) {
                expect($session->cancel((string) $runId)->value)->toBe('ok');
                $now += 1.0;
            }
        }
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($session->run()['status'] ?? null)->toBe('cancelled')
        ->and($session->thread()->storedMessages()->where('type', 'assistant')->count())->toBe(1)
        ->and($caught?->getMessage() ?? '')->not->toContain('kept answer');
});

// -- G-430 review: only a deadline is relabelled -------------------------------

/** @return array{0: ?Throwable, 1: list<object>} */
function deadlineSendFailingLate(Session $session, ?RunContext $context, Closure $failure, float $at): array
{
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    Http::fake(['*' => function () use (&$now, $failure, $at) {
        $now = $at;

        return $failure();
    }]);
    $failed = [];
    Event::listen(RunFailed::class, function ($event) use (&$failed): void {
        $failed[] = $event;
    });
    $caught = null;
    try {
        $session->send('go', context: $context);
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    return [$caught, $failed];
}

it('fails the run on a late transport failure that is not a timeout', function (int $requested, ?int $maxSeconds, Closure $failure): void {
    $session = deadlineSession()->withStepDeadline($requested);
    $context = $maxSeconds === null ? null : RunContext::root('late-'.$requested, new RunBudget(10, maxSeconds: $maxSeconds));

    [$caught, $failed] = deadlineSendFailingLate($session, $context, $failure, 1000.0);

    expect($caught)->not->toBeNull()
        ->and($caught)->not->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($caught)->not->toBeInstanceOf(RunNotPermitted::class)
        ->and($failed)->toHaveCount(1)
        ->and($session->run()['status'] ?? null)->toBe('failed')
        ->and($session->run()['failure'] ?? null)->not->toBe('budget')
        ->and($session->run())->not->toHaveKey('deadline_failure');
})->with([
    'step-bound, refused connection' => [120, null, fn () => throw new ConnectionException('Connection refused')],
    'run-bound, refused connection' => [840, 60, fn () => throw new ConnectionException('Connection refused')],
    'step-bound, 401' => [120, null, fn () => Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)],
    'run-bound, 401' => [840, 60, fn () => Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)],
]);

it('records the replaced failure\'s class on the run row and in a warning, never its message', function (int $requested, ?int $maxSeconds, string $status, string $failure): void {
    Log::spy();
    $secret = 'cURL error 28: Operation timed out talking to secret-host.internal';
    $session = deadlineSession()->withStepDeadline($requested);
    $context = $maxSeconds === null ? null : RunContext::root('label-'.$requested, new RunBudget(10, maxSeconds: $maxSeconds));

    [$caught] = deadlineSendFailingLate($session, $context, fn () => throw new ConnectionException($secret), 1000.0);

    expect($caught)->toBeInstanceOf($requested === 120 ? StepDeadlineExceeded::class : RunNotPermitted::class)
        ->and($session->run()['status'] ?? null)->toBe($status)
        ->and($session->run()['failure'] ?? null)->toBe($failure)
        ->and($session->run()['deadline_failure'] ?? null)->toBe('Illuminate\Http\Client\ConnectionException')
        ->and(json_encode($session->run()))->not->toContain('secret-host');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'ConnectionException')
        && ! str_contains($message, 'secret-host'))->once();
})->with([
    'step-bound' => [120, null, 'failed', 'Prism\Harness\Exceptions\StepDeadlineExceeded'],
    'run-bound' => [840, 60, 'failed', 'budget'],
]);

it('refuses a per-call deadline past a float\'s range', function (mixed $value): void {
    expect(fn () => deadlineSession()->withStepDeadline($value))->toThrow(InvalidArgumentException::class);
})->with([
    '1e400' => [1e400],
    '10 ** 400' => [10 ** 400],
    'PHP_INT_MAX' => [PHP_INT_MAX],
]);

it('refuses a mode or app deadline past a float\'s range as malformed, before anything is sent', function (string $key, mixed $value): void {
    config()->set($key, $value);
    $started = 0;
    Event::listen(RunStarted::class, function () use (&$started): void {
        $started++;
    });
    Http::fake();

    expect(fn () => deadlineSession()->send('go'))->toThrow(InvalidArgumentException::class, 'step_deadline')
        ->and($started)->toBe(0);
    Http::assertNothingSent();
})->with(function (): array {
    $cases = [];
    foreach (['mode' => 'prism-harness.agent.modes.chat.step_deadline', 'app' => 'prism-harness.agent.step_deadline'] as $where => $key) {
        foreach (['1e400' => 1e400, '10 ** 400' => 10 ** 400, 'PHP_INT_MAX' => PHP_INT_MAX, 'string 1e400' => '1e400',
            'long digits' => '99999999999999999999999'] as $label => $value) {
            $cases[$where.' '.$label] = [$key, $value];
        }
    }

    return $cases;
});

it('charges a child step stopped by its deadline in full, so the parent\'s cost cap fails closed, and hands the parent no partial text', function (): void {
    require_once __DIR__.'/Support/CallBudgetFixtures.php';
    config()->set('prism.providers.anthropic.api_key', 'synthetic-test-key');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'budget-model');
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.skills', []);
    config()->set('prism-harness.agent.modes.chat.max_steps', 8);
    config()->set('prism-harness.agent.modes.child', [
        'system_prompt' => 'A synthetic child.', 'tools' => [], 'skills' => [], 'max_steps' => 2, 'step_deadline' => 30,
    ]);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_child' => ['description' => 'Run a synthetic child.', 'mode' => 'child', 'max_steps' => 2],
    ]);
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $requests = [];
    // Each call reserves $0.10 and reports $0.02. The cap fits the parent's
    // first call and the child's together ($0.20), and a second parent call
    // only if the child is charged what a finished call reports ($0.02 + $0.02
    // + $0.10 <= $0.21), never if it is charged its full reservation (fail closed).
    $context = callBudgetContext(0.21);
    Http::fake(function (HttpRequest $wire) use (&$requests, &$now) {
        $requests[] = $wire->data();
        if (count($requests) === 2) {
            $now += 31;

            throw new ConnectionException('cURL error 28: Operation timed out PARTIAL-CHILD-TEXT');
        }

        return Http::response(['id' => 'p'.count($requests), 'type' => 'message', 'role' => 'assistant', 'model' => 'budget-model',
            'content' => [['type' => 'tool_use', 'id' => 'delegate-'.count($requests), 'name' => 'run_child', 'input' => ['task' => 'dig']]],
            'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]], 200);
    });
    $session = app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Deadline']))->session('deadline-tree');

    $caught = null;
    try {
        $session->send('go', context: $context);
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    // The child's stopped step is charged its full reservation, never what
    // it reported (nothing): the parent's next call no longer fits the cap.
    expect($requests)->toHaveCount(2)
        ->and($requests[1]['system'][0]['text'] ?? null)->toBe('A synthetic child.')
        ->and($context->ledger->costUsd())->toEqualWithDelta(0.12, 0.0001)
        ->and($caught)->toBeInstanceOf(RunNotPermitted::class)
        ->and($caught->getMessage())->toContain('cost')
        ->and(json_encode($session->thread()->storedMessages()->pluck('payload')))->not->toContain('PARTIAL-CHILD-TEXT')
        ->and($session->thread()->storedMessages()->where('type', 'tool_result')->count())->toBeGreaterThan(0);
});

// -- G-430 review round 3: only the transport's own chain, only this step's deadline

it('never reads a deadline out of a tool\'s exception chain', function (int $requested, ?int $maxSeconds, float $at, Closure $failure): void {
    $session = deadlineSession()->withStepDeadline($requested);
    $context = $maxSeconds === null ? null : RunContext::root('tool-'.$requested.'-'.$at, new RunBudget(10, maxSeconds: $maxSeconds));

    [$caught, $failed] = deadlineSendFailingLate($session, $context, $failure, $at);

    expect($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($caught)->not->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($caught)->not->toBeInstanceOf(RunNotPermitted::class)
        ->and($failed)->toHaveCount(1)
        ->and($session->run()['failure'] ?? null)->not->toBe('budget')
        ->and($session->run())->not->toHaveKey('deadline_failure');
})->with([
    'step-bound, nested core deadline, early' => [120, null, 0.0,
        fn () => throw new RuntimeException('tool failed', 0, new PrismStreamDeadlineExceededException(120.0, 120.0))],
    'run-bound, nested core deadline, early' => [840, 900, 0.0,
        fn () => throw new RuntimeException('tool failed', 0, new PrismStreamDeadlineExceededException(900.0, 900.0))],
    'step-bound, nested timeout, late' => [120, null, 1000.0,
        fn () => throw new RuntimeException('tool failed', 0, new ConnectionException('cURL error 28: Operation timed out'))],
    'run-bound, nested timeout, late' => [840, 60, 1000.0,
        fn () => throw new RuntimeException('tool failed', 0, new ConnectionException('cURL error 28: Operation timed out'))],
]);

it('reads core\'s deadline as this step\'s only when it is this step\'s and has passed', function (float $deadline, float $at, bool $relabelled): void {
    [$caught] = deadlineSendFailingLate(deadlineSession()->withStepDeadline(120), null,
        fn () => throw new PrismStreamDeadlineExceededException($deadline, $at), $at);

    expect($caught)->toBeInstanceOf($relabelled ? StepDeadlineExceeded::class : PrismStreamDeadlineExceededException::class);
})->with([
    'a nested call\'s own deadline, after this step\'s passed' => [5.0, 1000.0, false],
    'this step\'s deadline, before it could have passed' => [120.0, 3.0, false],
    'this step\'s deadline, passed' => [120.0, 120.5, true],
]);

it('reads a real Guzzle timeout by the number in its text', function (string $class, string $text, bool $deadline): void {
    // Core puts an exception of its own in the place of Guzzle's and keeps only
    // cURL's number from the text, so the class is lost. Guzzle 7 (the lowest
    // supported) has no ConnectTimeoutException. Only that major skips: on
    // Guzzle 8 a missing class fails the test.
    if (! class_exists($class) && constant('GuzzleHttp\\ClientInterface::MAJOR_VERSION') < 8) {
        $this->markTestSkipped($class.' is not in Guzzle 7.');
    }
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    Http::fake(['*' => function (HttpRequest $request) use (&$now, $class, $text) {
        $now = 1000.0;

        throw new $class($text, $request->toPsrRequest());
    }]);
    $caught = null;
    $session = deadlineSession()->withStepDeadline(120);
    try {
        $session->send('go');
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->not->toBeNull();
    if ($deadline) {
        expect($caught)->toBeInstanceOf(StepDeadlineExceeded::class);
    } else {
        expect($caught)->not->toBeInstanceOf(StepDeadlineExceeded::class);
    }
    if ($class === ConnectTimeoutException::class && ! $deadline) {
        expect($caught)->toBeInstanceOf(ConnectionException::class)
            ->and($session->run()['status'] ?? null)->toBe('failed')
            ->and($session->run() ?? [])->not->toHaveKey('deadline_failure');
    }
})->with([
    'a connect timeout' => [ConnectTimeoutException::class, 'cURL error 28: Connection timed out after 5001 milliseconds', true],
    // A known limit: without the number nothing says that it was a timeout.
    'a connect timeout whose text has no number' => [ConnectTimeoutException::class, 'the transfer stopped', false],
    'could not connect' => [ConnectException::class, 'the transfer stopped', false],
]);

it('reads a timeout by what core passes on, never by an errno it dropped', function (int $errno, bool $deadline): void {
    Http::preventStrayRequests();
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    Http::fake(['*' => function (HttpRequest $request) use (&$now, $errno) {
        $now = 1000.0;

        // A Guzzle exception whose handler context carries cURL's errno, and
        // whose message does not say "cURL error 28:" (Guzzle 7's shape).
        throw new class('the transfer stopped', $request->toPsrRequest(), $errno) extends ConnectException
        {
            public function __construct(string $message, RequestInterface $request, private int $errno)
            {
                parent::__construct($message, $request);
            }

            public function getHandlerContext(): array
            {
                return ['errno' => $this->errno];
            }
        };
    }]);
    $caught = null;
    $session = deadlineSession()->withStepDeadline(120);
    try {
        $session->send('go');
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->not->toBeNull();
    if ($deadline) {
        expect($caught)->toBeInstanceOf(StepDeadlineExceeded::class);
    } else {
        expect($caught)->not->toBeInstanceOf(StepDeadlineExceeded::class);
    }
    if ($errno === 28) {
        expect($session->run()['status'] ?? null)->toBe('failed')
            ->and($session->run() ?? [])->not->toHaveKey('deadline_failure');
    }
})->with([
    'errno 28 that the message does not show' => [28, false],
    'errno 7, could not connect' => [7, false],
]);

it('refuses a zero or out-of-range deadline handed straight to a step, so core\'s deadline is never turned off', function (float $value): void {
    expect(fn () => StepDeadline::start($value, RunContext::root('direct', new RunBudget(10, maxSeconds: 60))))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'zero' => [0.0],
    'negative' => [-1.0],
    'infinite' => [INF],
]);

// -- G-430 review round 4: a tool's own failure is never the step's deadline ---

/** @return array{0: ?Throwable, 1: ?array<string, mixed>} */
function deadlineRunWithFailingTool(bool $stream, ?int $maxSeconds, int $deadline, Closure $toolFailure): array
{
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $tools = app(ToolRegistry::class);
    $tool = (new Tool)->as('fetch_page')->for('Fetches a page')->withStringParameter('url', 'u')
        ->using(function (string $url) use (&$now, $toolFailure): string {
            // The TOOL's own call fails, after the step deadline has passed.
            $now = 1000.0;

            return $toolFailure();
        })->withoutErrorHandling();
    in_array('fetch_page', $tools->names(), true) ? $tools->replace($tool, 'legacy') : $tools->register($tool);
    config()->set('prism-harness.agent.modes.chat.tools', ['fetch_page']);
    // Each reply gives its call an id of its own, as a provider does.
    $count = 0;
    if ($stream) {
        Http::fake(['*' => function () use (&$count) {
            $count++;
            $events = [
                ['message_start', ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 5, 'output_tokens' => 1]]]],
                ['content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'tu_'.$count, 'name' => 'fetch_page', 'input' => new stdClass]]],
                ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"url":"https://x.test"}']]],
                ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]],
                ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 2]]],
                ['message_stop', ['type' => 'message_stop']],
            ];
            $sse = implode('', array_map(fn (array $e): string => 'event: '.$e[0]."\ndata: ".json_encode($e[1])."\n\n", $events));

            return Http::response($sse, 200, ['Content-Type' => 'text/event-stream']);
        }]);
    } else {
        Http::fake(['*' => function () use (&$count) {
            $count++;

            return Http::response((string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                'content' => [['type' => 'tool_use', 'id' => 'tu_'.$count, 'name' => 'fetch_page', 'input' => ['url' => 'https://x.test']]],
                'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]), 200);
        }]);
    }
    $session = deadlineSession()->withStepDeadline($deadline);
    $context = $maxSeconds === null ? null : RunContext::root('tool-'.($stream ? 's' : 'n').$maxSeconds.'-'.$deadline, new RunBudget(10, maxSeconds: $maxSeconds));
    $caught = null;
    try {
        if ($stream) {
            foreach ($session->stream('go', context: $context) as $event) {
            }
        } else {
            $session->send('go', context: $context);
        }
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    return [$caught, $session->run()];
}

it('never relabels a real tool\'s own transport failure as the step\'s deadline', function (bool $stream, ?int $maxSeconds, int $deadline, Closure $toolFailure, ?string $class): void {
    [$caught, $run] = deadlineRunWithFailingTool($stream, $maxSeconds, $deadline, $toolFailure);

    // A raw transport failure escapes the tool and fails the run as itself;
    // core answers a Prism exception from a tool as the tool's result. Either
    // way, never as the step's deadline or the run's time.
    if ($class === null) {
        expect($caught)->toBeNull();
    } else {
        expect($caught)->toBeInstanceOf($class)
            ->and($run['status'] ?? null)->toBe('failed');
    }
    expect($caught)->not->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($caught)->not->toBeInstanceOf(RunNotPermitted::class)
        ->and($run['failure'] ?? null)->not->toBe('budget')
        ->and($run ?? [])->not->toHaveKey('deadline_failure');
})->with(function (): array {
    $timeout = fn () => throw new ConnectionException('cURL error 28: Operation timed out after 5000 milliseconds');
    $wrapped = fn () => throw new PrismException('nested call failed', previous: new ConnectionException('cURL error 28: Operation timed out'));
    $coreDeadline = fn () => throw new PrismStreamDeadlineExceededException(120.0, 1000.0);
    $cases = [];
    foreach (['send' => false, 'stream' => true] as $shape => $stream) {
        foreach (['step-bound' => [null, 120], 'run-bound' => [60, 840]] as $bound => [$max, $d]) {
            $cases["$shape, $bound, raw timeout"] = [$stream, $max, $d, $timeout, ConnectionException::class];
            $cases["$shape, $bound, wrapped timeout"] = [$stream, $max, $d, $wrapped, null];
        }
        $cases["$shape, step-bound, a nested call's core deadline equal to D"] = [$stream, null, 120, $coreDeadline, null];
    }

    return $cases;
});

// -- G-430 review round 5: the remaining time only lowers; the step that sent it

it('only ever lowers the operator\'s bounds with the run\'s remaining time', function (bool $stream, int $maxSeconds, mixed $streamDeadline, int $requestTimeout, array $expected): void {
    config()->set('prism.stream_deadline', $streamDeadline);
    config()->set('prism.request_timeout', $requestTimeout);
    config()->set('prism-harness.agent.max_seconds', $maxSeconds);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: $stream);

    $stream ? deadlineDrainStream(deadlineSession()) : deadlineSession()->send('go');

    expect($seen)->toHaveCount(1);
    foreach ($expected as $option => [$low, $high]) {
        expect((float) $seen[0][$option])->toBeGreaterThan($low)->toBeLessThanOrEqual($high);
    }
})->with([
    // Ten minutes left never raises the operator's 30 s timeout or 300 s stream deadline.
    'streamed, plenty of time left' => [true, 600, null, 30, ['stream_deadline' => [299.9, 300.0], 'timeout' => [29.9, 30.0]]],
    'sent, plenty of time left' => [false, 600, null, 30, ['timeout' => [29.9, 30.0]]],
    // Less time left than either bound lowers both to it.
    'streamed, little time left' => [true, 5, 20, 10, ['stream_deadline' => [4.0, 5.0], 'timeout' => [4.0, 5.0]]],
    'sent, little time left' => [false, 5, 20, 10, ['timeout' => [4.0, 5.0]]],
    // A bound the operator turned off is the remaining time, which only lowers it.
    'streamed, operator bounds off' => [true, 600, 0, 0, ['stream_deadline' => [595.0, 600.0], 'timeout' => [595.0, 600.0]]],
]);

it('lets a deadline the caller asked for replace the operator\'s bounds', function (): void {
    config()->set('prism-harness.agent.max_seconds', 3600);
    $seen = new ArrayObject;
    deadlineRecordTransport($seen, stream: true);

    deadlineDrainStream(deadlineSession()->withStepDeadline(600));

    expect((float) $seen[0]['stream_deadline'])->toEqual(600.0)
        ->and((float) $seen[0]['timeout'])->toEqual(600.0);
});

it('leaves the operator\'s own bound firing as the failure it is, not the run\'s time', function (Closure $failure, float $at, string $class): void {
    [$caught, $failed] = deadlineSendFailingLate(deadlineSession(), RunContext::root('op-'.$at, new RunBudget(10, maxSeconds: 600)), $failure, $at);

    expect($caught)->toBeInstanceOf($class)
        ->and($caught)->not->toBeInstanceOf(RunNotPermitted::class)
        ->and($failed)->toHaveCount(1)
        ->and(deadlineSession()->run() ?? [])->not->toHaveKey('deadline_failure');
})->with([
    'the request timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 30.5, ConnectionException::class],
    'the stream deadline' => [fn () => throw new PrismStreamDeadlineExceededException(300.0, 300.5), 300.5, PrismStreamDeadlineExceededException::class],
]);

it('names a timeout after the passed deadline as the deadline, wherever the exception was built', function (int $requested, ?int $maxSeconds, bool $inFiber): void {
    $session = deadlineSession()->withStepDeadline($requested);
    $context = $maxSeconds === null ? null : RunContext::root('prebuilt-'.$requested.($inFiber ? 'f' : 'p'), new RunBudget(10, maxSeconds: $maxSeconds));
    // Built BEFORE the step, and thrown by its transport. Core's cleaned error
    // no longer says where it was built, and the deadline had passed.
    $built = $inFiber
        ? (new Fiber(fn () => Fiber::suspend(new ConnectionException('cURL error 28: Operation timed out'))))->start()
        : new ConnectionException('cURL error 28: Operation timed out');

    [$caught, $failed] = deadlineSendFailingLate($session, $context, fn () => throw $built, 1000.0);

    expect($caught)->toBeInstanceOf($maxSeconds === null ? StepDeadlineExceeded::class : RunNotPermitted::class)
        ->and($failed)->toHaveCount(1)
        ->and($session->run()['status'] ?? null)->toBe('failed')
        ->and($session->run()['deadline_failure'] ?? null)->toBe(ConnectionException::class);
})->with([
    'step-bound, built in a Fiber' => [120, null, true],
    'run-bound, built in a Fiber' => [840, 60, true],
    'step-bound, built before the run' => [120, null, false],
    'run-bound, built before the run' => [840, 60, false],
]);

/** @return array{0: ?Throwable, 1: array<string, mixed>, 2: int} */
function deadlineRunWithTimingOutChild(bool $stream, ?int $maxSeconds, ?int $childDeadline): array
{
    config()->set('prism.providers.anthropic.api_key', 'synthetic-test-key');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.skills', []);
    config()->set('prism-harness.agent.modes.chat.max_steps', 4);
    config()->set('prism-harness.agent.modes.child', array_filter([
        'system_prompt' => 'A synthetic child.', 'tools' => [], 'skills' => [], 'max_steps' => 2, 'step_deadline' => $childDeadline,
    ], fn (mixed $value): bool => $value !== null));
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_child' => ['description' => 'Run a synthetic child.', 'mode' => 'child', 'max_steps' => 2],
    ]);
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $requests = 0;
    $delegate = ['id' => 'tu_1', 'name' => 'run_child', 'input' => ['task' => 'dig']];
    Http::fake(function (HttpRequest $wire) use (&$requests, &$now, $stream, $delegate) {
        $requests++;
        if ($requests === 2) {
            // The CHILD's own step: it times out, after its deadline.
            $now = 1000.0;

            throw new ConnectionException('cURL error 28: Operation timed out');
        }
        if ($requests === 1 && $stream) {
            $events = [
                ['message_start', ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 5, 'output_tokens' => 1]]]],
                ['content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'run_child', 'input' => new stdClass]]],
                ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"task":"dig"}']]],
                ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]],
                ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 2]]],
                ['message_stop', ['type' => 'message_stop']],
            ];

            return Http::response(implode('', array_map(fn (array $e): string => 'event: '.$e[0]."\ndata: ".json_encode($e[1])."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
        }
        if ($requests === 1) {
            return Http::response((string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                'content' => [['type' => 'tool_use', ...$delegate]], 'stop_reason' => 'tool_use', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]), 200);
        }

        return $stream
            ? Http::response(deadlineAnthropicSse(['parent done']), 200, ['Content-Type' => 'text/event-stream'])
            : Http::response(deadlineAnthropicText('parent done'), 200);
    });
    $session = app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Deadline']))->session('deadline-child');
    $context = $maxSeconds === null ? null : RunContext::root('child-'.($stream ? 's' : 'n').$maxSeconds, new RunBudget(20, maxSeconds: $maxSeconds));
    $caught = null;
    try {
        if ($stream) {
            foreach ($session->stream('go', context: $context) as $event) {
            }
        } else {
            $session->send('go', context: $context);
        }
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }
    $payload = json_decode((string) json_encode($session->thread()->storedMessages()->where('type', 'tool_result')->pluck('payload')->first()), true);
    $result = json_decode((string) ($payload['tool_results'][0]['result'] ?? ''), true);

    return [$caught, is_array($result) ? $result : [], $requests];
}

it('recognises a subagent child\'s own deadline, though the child runs inside its parent\'s tool', function (bool $stream, ?int $maxSeconds, ?int $childDeadline, string $outcome, string $reason): void {
    Log::spy();

    [$caught, $toolResult, $requests] = deadlineRunWithTimingOutChild($stream, $maxSeconds, $childDeadline);

    // The child ended by ITS deadline: its step's own one, or the tree's time.
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'stopped by its '.($childDeadline === null ? 'run' : 'step').' deadline'))->once();
    // The parent got the child's framed outcome as its tool result, and went on.
    expect($caught)->toBeNull()
        ->and($requests)->toBe(3)
        ->and($toolResult['subagent'] ?? null)->toBe('run_child')
        ->and($toolResult['outcome'] ?? null)->toBe($outcome)
        ->and($toolResult['reason'] ?? null)->toBe($reason)
        ->and(json_encode($toolResult))->not->toContain('ConnectionException');
})->with(function (): array {
    $cases = [];
    foreach (['send' => false, 'stream' => true] as $shape => $stream) {
        $cases["$shape parent, the child's step deadline"] = [$stream, null, 30, 'failed',
            'The [run_child] subagent failed before it made a call.'];
        $cases["$shape parent, the tree's remaining time"] = [$stream, 60, null, 'exhausted', 'the subagent stopped: its run budget is spent'];
    }

    return $cases;
});

// -- G-430 review round 6: another step run inside this step's own work ----------

it('ends a streamed step as its own deadline when that has passed, also when another step inside its transport failed, and a sent step never', function (bool $stream, bool $inFiber): void {
    config()->set('prism-harness.agent.step_deadline', null);
    config()->set('prism-harness.agent.max_seconds', null);
    $harness = app(PrismHarness::class);
    $who = Participant::firstOrCreate(['name' => 'Deadline']);
    deadlineSession();
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    // A sibling session's step, with no deadline of its own, run while this
    // step's request is in flight: directly, or in a Fiber resumed there.
    $sibling = fn () => $harness->for($who)->session('sibling')->send('inner');
    $fiber = $inFiber ? new Fiber(function () use ($sibling): void {
        Fiber::suspend();
        $sibling();
    }) : null;
    $fiber?->start();
    $calls = 0;
    Http::fake(['*' => function () use (&$calls, &$now, $sibling, $fiber) {
        $calls++;
        if ($calls === 1) {
            $fiber === null ? $sibling() : $fiber->resume();
        }
        // The SIBLING's request: a timeout, long after this step's deadline.
        $now = 1000.0;

        throw new ConnectionException('cURL error 28: Operation timed out');
    }]);
    $session = $harness->for($who)->session('parent')->withStepDeadline(5);
    $caught = null;
    try {
        $stream ? deadlineDrainStream($session) : $session->send('go');
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($calls)->toBe(2)
        ->and($caught)->not->toBeNull()
        ->and($caught)->not->toBeInstanceOf(RunNotPermitted::class)
        ->and($session->run()['status'] ?? null)->toBe('failed');
    if ($stream) {
        // Core judges a stream: a transport failure after the passed deadline is the deadline.
        expect($caught)->toBeInstanceOf(StepDeadlineExceeded::class)
            ->and($session->run())->toHaveKey('deadline_failure');
    } else {
        expect($caught)->not->toBeInstanceOf(StepDeadlineExceeded::class)
            ->and($session->run())->not->toHaveKey('deadline_failure');
    }
})->with([
    'send' => [false, false],
    'stream' => [true, false],
    'send, the sibling in a Fiber resumed in the transport' => [false, true],
    'stream, the sibling in a Fiber resumed in the transport' => [true, true],
]);

it('still judges a step run inside another step\'s transport against its OWN deadline', function (bool $innerStreams, bool $parentDeadline): void {
    config()->set('prism-harness.agent.step_deadline', null);
    config()->set('prism-harness.agent.max_seconds', null);
    $harness = app(PrismHarness::class);
    $who = Participant::firstOrCreate(['name' => 'Deadline']);
    deadlineSession();
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $calls = 0;
    $inner = null;
    $innerRun = null;
    Http::fake(['*' => function () use (&$calls, &$now, &$inner, &$innerRun, $harness, $who, $innerStreams) {
        $calls++;
        if ($calls === 1) {
            // Inside the parent's transport: a step with its own 5 s deadline.
            $session = $harness->for($who)->session('inner')->withStepDeadline(5);
            try {
                $innerStreams ? deadlineDrainStream($session) : $session->send('inner');
            } catch (Throwable $thrown) {
                $inner = $thrown;
            }
            $innerRun = $session->run();
            $now = 0.0;

            return Http::response(deadlineAnthropicText(), 200);
        }
        // The inner step's own request: a timeout, after its own 5 s.
        $now = 1000.0;

        throw new ConnectionException('cURL error 28: Operation timed out');
    }]);
    $parent = $harness->for($who)->session('parent');
    $parent = $parentDeadline ? $parent->withStepDeadline(60) : $parent;

    $parent->send('go');

    expect($calls)->toBe(2)
        ->and($inner)->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($innerRun['status'] ?? null)->toBe('failed')
        ->and($innerRun['deadline_failure'] ?? null)->not->toBeNull()
        ->and($parent->run()['status'] ?? null)->toBe('completed');
})->with([
    'sent, parent without a deadline' => [false, false],
    'sent, parent with a deadline' => [false, true],
    'streamed, parent without a deadline' => [true, false],
    'streamed, parent with a deadline' => [true, true],
]);

it('names a timeout after the passed deadline as the deadline, however long its chain of causes', function (): void {
    [$caught] = deadlineSendFailingLate(deadlineSession()->withStepDeadline(120), null, function (): never {
        $chain = new RuntimeException('root');
        for ($i = 0; $i < 9; $i++) {
            $chain = new RuntimeException('link '.$i, 0, $chain);
        }

        throw new ConnectionException('cURL error 28: Operation timed out', 0, $chain);
    }, 1000.0);

    expect($caught)->toBeInstanceOf(StepDeadlineExceeded::class);
});

// -- G-430 review round 8: identified by run, judged by the stack at catch time --

it('records a nested step\'s own deadline refusal on the parent as a plain failure, never as the parent\'s deadline', function (string $parentLimit, bool $innerRunBound): void {
    config()->set('prism-harness.agent.step_deadline', null);
    config()->set('prism-harness.agent.max_seconds', null);
    $harness = app(PrismHarness::class);
    $who = Participant::firstOrCreate(['name' => 'Deadline']);
    deadlineSession();
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $calls = 0;
    Http::fake(['*' => function () use (&$calls, &$now, $harness, $who, $innerRunBound) {
        $calls++;
        if ($calls === 1) {
            // A step run inside the parent's transport, NOT caught: its own
            // deadline refusal escapes into the parent's run.
            $inner = $harness->for($who)->session('inner');
            $innerRunBound
                ? $inner->send('inner', context: RunContext::root('z-inner-'.uniqid(), new RunBudget(5, maxSeconds: 5)))
                : $inner->withStepDeadline(5)->send('inner');
        }
        $now = 1000.0;

        throw new ConnectionException('cURL error 28: Operation timed out');
    }]);
    $parent = $harness->for($who)->session('parent');
    $parent = $parentLimit === 'deadline' ? $parent->withStepDeadline(60) : $parent;
    $context = $parentLimit === 'budget' ? RunContext::root('z-parent-'.uniqid(), new RunBudget(5, maxSeconds: 3600)) : null;
    $caught = null;
    try {
        $parent->send('go', context: $context);
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }
    $run = $parent->run();

    expect($calls)->toBe(2)
        ->and($caught)->toBeInstanceOf($innerRunBound ? RunNotPermitted::class : StepDeadlineExceeded::class)
        ->and($run['status'] ?? null)->toBe('failed')
        ->and($run['failure'] ?? null)->toBe($innerRunBound ? RunNotPermitted::class : StepDeadlineExceeded::class)
        ->and($run)->not->toHaveKey('deadline_failure');
})->with(function (): array {
    $cases = [];
    foreach (['no limit' => 'none', 'a step deadline' => 'deadline', 'a run budget' => 'budget'] as $label => $limit) {
        $cases["parent with $label, inner step-bound"] = [$limit, false];
        $cases["parent with $label, inner run-bound"] = [$limit, true];
    }

    return $cases;
});

/** One SSE event per chunk of a lazily read body; $onChunk(i) runs inside the transport as chunk i is read. */
function deadlineLazySse(array $deltas, Closure $onChunk): FulfilledPromise
{
    $events = [
        ['message_start', ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [], 'stop_reason' => null, 'usage' => ['input_tokens' => 5, 'output_tokens' => 1]]]],
        ['content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']]],
        ...array_map(fn (string $t): array => ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $t]]], $deltas),
        ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]],
        ['message_delta', ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 2]]],
        ['message_stop', ['type' => 'message_stop']],
    ];
    $chunks = array_map(fn (array $e): string => 'event: '.$e[0]."\ndata: ".json_encode($e[1])."\n\n", $events);
    $i = 0;
    $body = new PumpStream(function () use (&$i, $chunks, $onChunk) {
        if ($i >= count($chunks)) {
            return false;
        }
        $onChunk($i);

        return $chunks[$i++];
    });

    return new FulfilledPromise(new Response(200, ['Content-Type' => 'text/event-stream'], $body));
}

it('judges a streamed step started inside another step\'s transport, and read on at top level, by the stack it is caught on', function (): void {
    config()->set('prism-harness.agent.step_deadline', null);
    config()->set('prism-harness.agent.max_seconds', null);
    $harness = app(PrismHarness::class);
    $who = Participant::firstOrCreate(['name' => 'Deadline']);
    deadlineSession();
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $route = 'q';
    $stream = null;
    $session = $harness->for($who)->session('p')->withStepDeadline(5);
    $armed = false;
    Http::fake(['*' => function () use (&$route, &$now, &$armed, &$stream, $session) {
        if ($route === 'q') {
            // Inside Q's transport: P's stream is started, its first event read.
            $stream = $session->stream('go');
            $route = 'p';
            $stream->current();

            return Http::response(deadlineAnthropicText(), 200);
        }

        return deadlineLazySse(['a', 'b', 'c'], function (int $i) use (&$armed, &$now): void {
            if ($armed && $i >= 3) {
                // P's OWN transport times out, read at top level.
                $now = 1000.0;

                throw new ConnectionException('cURL error 28: Operation timed out');
            }
        });
    }]);
    $harness->for($who)->session('q')->send('outer');
    $armed = true;
    $caught = null;
    try {
        while ($stream->valid()) {
            $stream->next();
        }
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($session->run()['deadline_failure'] ?? null)->not->toBeNull();
});

it('judges a step in a Fiber started inside another step\'s transport, and resumed at top level, by the stack it is caught on', function (bool $siblingRuns): void {
    config()->set('prism-harness.agent.step_deadline', null);
    config()->set('prism-harness.agent.max_seconds', null);
    $harness = app(PrismHarness::class);
    $who = Participant::firstOrCreate(['name' => 'Deadline']);
    deadlineSession();
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $route = 'q';
    $session = $harness->for($who)->session('p')->withStepDeadline(5);
    $caught = null;
    $fiber = new Fiber(function () use ($session, &$caught): void {
        try {
            $session->send('go');
        } catch (Throwable $thrown) {
            $caught = $thrown;
        }
    });
    $sibling = fn () => $harness->for($who)->session('s')->send('inner');
    Http::fake(['*' => function () use (&$route, &$now, $fiber, $sibling, $siblingRuns) {
        if ($route === 'q') {
            $route = 'p';
            $fiber->start();

            return Http::response(deadlineAnthropicText(), 200);
        }
        if ($route === 'p') {
            Fiber::suspend();
            if ($siblingRuns) {
                $route = 's';
                $sibling();
            }
        }
        $now = 1000.0;

        throw new ConnectionException('cURL error 28: Operation timed out');
    }]);
    $harness->for($who)->session('q')->send('outer');
    $fiber->resume();

    // P's own timeout is P's deadline; a sibling's, run in P's transport, is not.
    expect($caught)->toBeInstanceOf($siblingRuns ? ConnectionException::class : StepDeadlineExceeded::class);
})->with([
    'P\'s own timeout' => [false],
    'a sibling\'s timeout inside P\'s transport' => [true],
]);

// -- G-430 review round 9: a failure is judged by when it happened, not when it was caught

it('never takes a streamed timeout that came before the deadline as the deadline because the host caught it late', function (): void {
    config()->set('prism-harness.agent.step_deadline', null);
    config()->set('prism-harness.agent.max_seconds', null);
    deadlineSession();
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    Http::fake(['*' => fn () => deadlineLazySse(['a', 'b', 'c'], function (int $i) use (&$now): void {
        if ($i === 3) {
            // The step's own read times out at 4 s, before its 5 s deadline:
            // core passes it through as the transport's failure.
            $now = 4.0;

            throw new ConnectionException('cURL error 28: Operation timed out');
        }
    })]);
    $session = deadlineSession()->withStepDeadline(5);
    $caught = null;
    try {
        foreach ($session->stream('go') as $event) {
            if ($event instanceof ErrorEvent) {
                // The host takes two seconds over the error event: the step
                // catches the failure past its deadline.
                $now = 6.0;
            }
        }
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->not->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($session->run()['status'] ?? null)->toBe('failed')
        ->and($session->run())->not->toHaveKey('deadline_failure');
});

it('judges core\'s deadline by the time core measured, not by when it was caught', function (float $coreElapsed, float $caughtAt, bool $relabelled): void {
    [$caught] = deadlineSendFailingLate(deadlineSession()->withStepDeadline(120), null,
        fn () => throw new PrismStreamDeadlineExceededException(120.0, $coreElapsed), $caughtAt);

    expect($caught)->toBeInstanceOf($relabelled ? StepDeadlineExceeded::class : PrismStreamDeadlineExceededException::class);
})->with([
    'core measured it past the deadline' => [120.5, 120.5, true],
    'core measured it before the deadline, caught after' => [119.0, 200.0, false],
]);

// -- G-430 review round 10: the harness clock must agree; what core does not bound

it('never believes a core deadline whose own elapsed contradicts the harness clock', function (): void {
    // Thrown at harness elapsed 0, reporting 999 s of its own.
    [$caught] = deadlineSendFailingLate(deadlineSession()->withStepDeadline(5), null,
        fn () => throw new PrismStreamDeadlineExceededException(5.0, 999.0), 0.0);

    expect($caught)->toBeInstanceOf(PrismStreamDeadlineExceededException::class);
});

it('fails a streamed step whose provider fell back to a non-streamed request that timed out, as a plain failure (G-480)', function (): void {
    // Today's behaviour, pinned: Azure falls back to a non-streamed request
    // when its streams send nothing, and core's stream deadline does not
    // bound that request. Its timeout fails the run as the connection
    // failure it is. Core item G-480 bounds it; this test then changes.
    config()->set('prism.providers.azure.api_key', 'synthetic-test-key');
    config()->set('prism.providers.azure.url', 'https://probe.openai.azure.com/openai/deployments/probe');
    config()->set('prism.providers.azure.api_version', '2024-10-21');
    config()->set('prism-harness.agent.provider', 'azure');
    config()->set('prism-harness.agent.model', 'probe');
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $calls = 0;
    Http::fake(['*' => function (HttpRequest $request) use (&$calls, &$now) {
        $calls++;
        if ($calls <= 2) {
            return new FulfilledPromise(new Response(200, ['Content-Type' => 'text/event-stream'], ''));
        }
        $now = 6.0;

        return Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out after 5000 milliseconds', $request->toPsrRequest()));
    }]);
    $session = app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Deadline']))->session('azure-fallback')->withStepDeadline(5);
    $caught = null;
    try {
        foreach ($session->stream('go') as $event) {
        }
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($calls)->toBe(3)
        ->and($caught)->toBeInstanceOf(ConnectionException::class)
        ->and($session->run()['status'] ?? null)->toBe('failed')
        ->and($session->run())->not->toHaveKey('deadline_failure');
});

// -- the deadline is one instant, never a subtraction ----------------------------
//
// A transport times out at the instant its deadline falls: the step's start
// plus D, on the same clock. For a D binary cannot represent, (start + D) -
// start can come out below D (1000.0 + 0.3 - 1000.0 < 0.3), so a deadline
// decided by subtraction left such a timeout as the transport's own failure.

it('reads a transport timeout at exactly its deadline instant as the deadline', function (float $seconds): void {
    Http::preventStrayRequests();
    expect((1000.0 + $seconds) - 1000.0)->toBeLessThan($seconds);
    $now = 1000.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    Http::fake(['*' => function () use (&$now, $seconds) {
        $now += $seconds;

        throw new ConnectionException('cURL error 28: Operation timed out');
    }]);
    $caught = null;
    try {
        deadlineSession()->withStepDeadline($seconds)->send('go');
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->toBeInstanceOf(StepDeadlineExceeded::class)
        ->and($caught->getPrevious())->toBeInstanceOf(ConnectionException::class);
})->with([
    '0.3' => [0.3],
    '2.3' => [2.3],
]);
