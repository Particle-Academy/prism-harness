<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Events\PendingToolSettled;
use Prism\Harness\Events\RunCancelled;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Support\ClassLabel;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/PendingFixtures.php';

// Completing a turn's last pending tool and resuming that turn are one locked
// turn. Each row enters where a host enters (Session::completeTool /
// Session::expirePendingTools); a later request is made at the first
// session-lock acquire after the tool completes.

final class ResumeLockStore extends DatabaseSessionStore
{
    /** Set once the held calls are settled. */
    public static bool $armed = false;

    /** The session whose lock is watched. */
    public static string $key = '';

    /** @var null|Closure(): void run once, at the first session-lock acquire after the settle */
    public static ?Closure $afterSettle = null;

    /** @var null|Closure(array<array-key, mixed>): bool a write it holds true for throws */
    public static ?Closure $refuseWrite = null;

    public function putIfOwned(string $sessionKey, string $token, array $payload, ?int $ttlSeconds = null): bool
    {
        if (self::$refuseWrite !== null && (self::$refuseWrite)($payload)) {
            throw new RuntimeException('The store refused the write.');
        }

        return parent::putIfOwned($sessionKey, $token, $payload, $ttlSeconds);
    }

    public function acquireFencedLock(string $key, int $ttlSeconds, int $waitSeconds): string
    {
        if (self::$armed && self::$afterSettle !== null && $key === self::$key) {
            $hook = self::$afterSettle;
            self::$afterSettle = null;
            $hook();
        }

        return parent::acquireFencedLock($key, $ttlSeconds, $waitSeconds);
    }
}

final class ResumeLockOutcomes
{
    /** @var list<string> */
    public static array $outcomes = [];
}

beforeEach(function (): void {
    app()->instance(FallbackWire::class, new FallbackWire);
    app()->instance(FallbackTimer::class, new FakeTimer);
    app()->instance(PendingProbe::class, new PendingProbe);
    app(LimitWindows::class)->flush();
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
    ResumeLockStore::$armed = false;
    ResumeLockStore::$afterSettle = null;
    ResumeLockStore::$key = '';
    ResumeLockStore::$refuseWrite = null;
    ResumeLockOutcomes::$outcomes = [];
    $store = new ResumeLockStore(DB::connection(), 'harness_session_state');
    (fn () => $this->resolved['ephemeral'] = $store)->call(app(SessionStoreManager::class));
    Event::listen(PendingToolSettled::class, function (): void {
        ResumeLockStore::$armed = true;
    });
});

afterEach(function (): void {
    Carbon::setTestNow();
    ResumeLockStore::$armed = false;
    ResumeLockStore::$afterSettle = null;
});

/** @param list<string> $tools */
function resumeLockTurn(string $prompt, array $tools = ['write_report']): Closure
{
    return function () use ($prompt, $tools): void {
        try {
            pendingSession('pending', $tools)->send($prompt);
            ResumeLockOutcomes::$outcomes[] = 'ran';
        } catch (SessionLocked) {
            ResumeLockOutcomes::$outcomes[] = 'locked';
        }
    };
}

/**
 * How the last pending call settles: completed by its worker, or expired
 * past its deadline on request.
 *
 * @return Closure(Session): void
 */
function resumeLockSettle(string $how): Closure
{
    return $how === 'complete'
        ? static function (Session $session): void {
            expect($session->completeTool(probe()->capabilities[0], 'report written'))->toBe(CompleteOutcome::Ok);
        }
    : static function (Session $session): void {
        Carbon::setTestNow(Carbon::createFromTimestamp(1_800_001_000));
        expect($session->expirePendingTools())->toBe(1);
    };
}

/** @return list<string> */
function resumeLockRows(): array
{
    return array_map(static function (array $row): string {
        $payload = is_array($row['payload']) ? $row['payload'] : [];

        return match ($row['type']) {
            'user' => 'user:'.($payload['content'] ?? ''),
            'assistant' => 'assistant:'.($payload['content'] ?? '').' calls='.count($payload['tool_calls'] ?? []),
            'tool_result' => 'tool_result:'.implode('|', array_map(static fn (array $result): string => (string) ($result['result'] ?? ''), $payload['tool_results'] ?? [])),
            default => $row['type'],
        };
    }, pendingRows());
}

dataset('settled by', ['completed' => 'complete', 'expired' => 'expire']);

it('completes the tool and resumes its run in one locked turn', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'second answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    ResumeLockStore::$key = $session->key();
    ResumeLockStore::$afterSettle = resumeLockTurn('another prompt');

    resumeLockSettle($how)($session);

    $rows = resumeLockRows();
    expect(ResumeLockOutcomes::$outcomes)->not->toContain('ran')
        ->and(probe()->starts)->toBe(1)
        ->and($rows[0])->toBe('user:write the q3 report')
        ->and($rows[1])->toBe('assistant: calls=1')
        ->and($rows[2])->toStartWith('tool_result:')
        // The resumed answer follows the settled result directly.
        ->and($rows[3])->toBe('assistant:resumed answer calls=0')
        ->and($rows)->toHaveCount(4)
        ->and($session->run()['status'])->toBe('completed')
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a']);

    // A later turn follows the resumed one.
    ResumeLockStore::$afterSettle = null;
    resumeLockTurn('another prompt')();
    expect(ResumeLockOutcomes::$outcomes)->toContain('ran')
        ->and(resumeLockRows()[4])->toBe('user:another prompt');
})->with('settled by');

it('leaves a later turn\'s own approvals to that turn', function (string $how): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['tick']);
    // The next step asks for a call that needs a person.
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, openaiTick('gpt-a', 'call_tick'))
        ->reply('gpt-a', 200, openaiTick('gpt-a', 'call_tick2'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'answer'))->install();
    $session = pendingSession('pending', ['write_report', 'tick']);
    $session->send('write the q3 report');
    ResumeLockStore::$key = $session->key();
    ResumeLockStore::$afterSettle = resumeLockTurn('asks for tick', ['write_report', 'tick']);

    resumeLockSettle($how)($session);

    $thread = pendingSession('pending', ['write_report', 'tick'])->thread();
    $superseded = [];
    foreach (pendingRows() as $row) {
        foreach ($row['type'] === 'assistant' ? ($row['payload']['tool_approval_requests'] ?? []) : [] as $request) {
            if ($session->approvalStatus($request['approval_id']) === 'superseded') {
                $superseded[] = $request['approval_id'];
            }
        }
    }
    expect(implode("\n", resumeLockRows()))->not->toContain('No approval response provided')
        ->and($superseded)->toBe([])
        ->and($thread->approvalDecisions())->toBe([])
        ->and(pwire()->ran)->toBe(0)
        // The resumed turn follows the settled result and waits on its person.
        ->and(resumeLockRows()[3])->toBe('assistant: calls=1')
        ->and(pendingSession('pending', ['write_report', 'tick'])->thread()->pendingApprovalIds())->toHaveCount(1)
        ->and(ResumeLockOutcomes::$outcomes)->not->toContain('ran');
})->with('settled by');

it('finishes the resumed run when a later request wants the session', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    ResumeLockStore::$key = $session->key();
    $release = null;
    ResumeLockStore::$afterSettle = function () use (&$release): void {
        $release = pendingSession()->holdFencedLock(30, 0);
    };

    try {
        resumeLockSettle($how)($session);
    } finally {
        if ($release !== null) {
            $release();
        }
    }

    $run = $session->run();
    // The run reads awaiting_tool only while it lists a pending call.
    expect(($run['status'] ?? null) === 'awaiting_tool' && $session->pendingTools() === [])->toBeFalse()
        ->and($run['status'] ?? null)->toBe('completed')
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a'])
        ->and(resumeLockRows()[3])->toBe('assistant:resumed answer calls=0');
})->with('settled by');

it('keeps the call pending when the session is busy, and resumes on retry', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $rows = resumeLockRows();
    $release = pendingSession()->holdFencedLock(30, 0);

    try {
        expect(fn () => resumeLockSettle($how)($session))->toThrow(SessionLocked::class);
    } finally {
        $release();
    }

    expect(resumeLockRows())->toBe($rows)
        ->and($session->run()['status'])->toBe('awaiting_tool')
        ->and($session->pendingTools())->toHaveCount(1)
        ->and(pwire()->models())->toBe(['gpt-a']);

    resumeLockSettle($how)($session);

    expect($session->run()['status'])->toBe('completed')
        ->and($session->pendingTools())->toBe([])
        ->and(resumeLockRows()[3])->toBe('assistant:resumed answer calls=0');
})->with('settled by');

it('ends the run as failed when its resumed run cannot begin', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    // The resumed run cannot begin: the session's mode no longer resolves.
    (fn () => $this->config['modes'] = [])->call(app(ModeRegistry::class));
    $failed = [];
    Event::listen(RunFailed::class, function (RunFailed $event) use (&$failed, $session): void {
        // Announced once the end is stored.
        $failed[] = [$event, $session->runStatus($event->runId)];
    });

    resumeLockSettle($how)($session);

    // Its end is announced once, for the run that settled, naming only the
    // failure's class: no run that never began is announced.
    expect($failed)->toHaveCount(1)
        ->and($failed[0][0]->runId)->toBe($parked)
        ->and($failed[0][1])->toBe('failed')
        ->and($failed[0][0]->exception)->toBe(ClassLabel::of(new InvalidArgumentException('x')))
        ->and($failed[0][0]->sessionKey)->toBe($session->key())
        ->and($failed[0][0]->parentRunId)->toBeNull()
        ->and($failed[0][0]->rootRunId)->toBe($parked)
        ->and($failed[0][0]->harnessAgent)->toBe($session->agent());

    $run = $session->run();
    expect($run['id'])->toBe($parked)
        ->and($run['status'])->toBe('failed')
        ->and($session->pendingTools())->toBe([])
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(resumeLockRows()[2])->toStartWith('tool_result:');
})->with('settled by');

it('re-reads the run under the lock and resumes only the run that is still awaiting its tools', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    // The run is cancelled while its completion is announced.
    Event::listen(PendingToolSettled::class, function () use ($parked): void {
        pendingSession()->cancel($parked);
    });
    Exceptions::fake();

    resumeLockSettle($how)($session);

    // Nothing was attempted, so nothing was reported.
    Exceptions::assertNothingReported();
    expect($session->run()['id'])->toBe($parked)
        ->and($session->run()['status'])->toBe('cancelled')
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(resumeLockRows())->toHaveCount(3);
})->with('settled by');

it('records a resumed run that fails as that run\'s own failure', function (string $how): void {
    // Nothing is scripted for the resumed step: its provider call fails.
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    Exceptions::fake();

    resumeLockSettle($how)($session);

    $run = $session->run();
    Exceptions::assertReportedCount(1);
    expect($run['id'])->not->toBe($parked)
        ->and($run['status'])->toBe('failed')
        ->and($session->pendingTools())->toBe([]);
})->with('settled by');

/**
 * A new message of each kind a host can send: the outcome it met.
 *
 * @param  list<string>  $tools
 */
function resumeLockMessage(string $kind, string $prompt, array $tools = ['write_report', 'tick']): Closure
{
    return function () use ($kind, $prompt, $tools): void {
        $session = pendingSession('pending', $tools);
        try {
            match ($kind) {
                'send' => $session->send($prompt),
                'stream' => iterator_to_array($session->stream($prompt), false),
                'structured' => $session->sendStructured($prompt, new ObjectSchema('answer', 'An answer', [new StringSchema('text', 'Text')], ['text'])),
            };
            ResumeLockOutcomes::$outcomes[] = 'ran';
        } catch (SessionLocked) {
            ResumeLockOutcomes::$outcomes[] = 'locked';
        } catch (Throwable $other) {
            ResumeLockOutcomes::$outcomes[] = 'other:'.$other::class;
        }
    };
}

dataset('message kind', ['send', 'stream', 'structured']);

it('refuses a new message of any kind while the resumed run holds the session', function (string $kind, string $how): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['tick']);
    // Whichever turn runs next asks for a call that needs a person; the
    // one after it answers.
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, openaiTick('gpt-a', 'call_tick'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', '{"text":"one"}'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', '{"text":"two"}'))->install();
    $session = pendingSession('pending', ['write_report', 'tick']);
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    ResumeLockStore::$key = $session->key();
    // A new message at the first session-lock acquire after the tool
    // completes, and again once the resumed run has begun.
    ResumeLockStore::$afterSettle = resumeLockMessage($kind, 'a new message');
    $begun = false;
    Event::listen(RunStarted::class, function (RunStarted $event) use ($parked, $kind, &$begun): void {
        if (! $begun && $event->runId !== $parked && ResumeLockStore::$armed) {
            $begun = true;
            resumeLockMessage($kind, 'a new message')();
        }
    });

    resumeLockSettle($how)($session);

    $thread = pendingSession('pending', ['write_report', 'tick'])->thread();
    $superseded = [];
    foreach (pendingRows() as $row) {
        foreach ($row['type'] === 'assistant' ? ($row['payload']['tool_approval_requests'] ?? []) : [] as $request) {
            if ($session->approvalStatus($request['approval_id']) === 'superseded') {
                $superseded[] = $request['approval_id'];
            }
        }
    }
    expect(ResumeLockOutcomes::$outcomes)->not->toBe([])
        ->and(array_unique(ResumeLockOutcomes::$outcomes))->toBe(['locked'])
        ->and(implode("\n", resumeLockRows()))->not->toContain('No approval response provided')
        ->and($superseded)->toBe([])
        ->and($thread->approvalDecisions())->toBe([])
        ->and(pwire()->ran)->toBe(0)
        // The park and the resumed step: no other model step.
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a'])
        ->and(resumeLockRows()[3])->toBe('assistant: calls=1');
})->with('message kind')->with('settled by');

it('resumes only when the newest row is the run\'s own', function (string $row, string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    // The host records a row while the completion is announced.
    Event::listen(PendingToolSettled::class, function () use ($row): void {
        pendingSession()->thread()->record([$row === 'user'
            ? new UserMessage('A note from the host.')
            : new AssistantMessage('', [new ToolCall('fc_host', 'tick', [], 'call_host')])]);
    });
    Exceptions::fake();

    resumeLockSettle($how)($session);

    Exceptions::assertNothingReported();
    expect($session->run()['id'])->toBe($parked)
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(resumeLockRows())->toHaveCount(4);
})->with(['a host message' => 'user', 'a host step with an open call' => 'assistant'])->with('settled by');

it('resumes only when nothing in the thread is unresolved', function (bool $asked, string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    // A row the store holds as the run's own newest row carries a call with
    // no outcome, asked for or not.
    Event::listen(PendingToolSettled::class, function () use ($asked): void {
        $rows = Thread::query()->firstOrFail()->storedMessages();
        $newest = $rows->orderByDesc('position')->firstOrFail();
        $row = $newest->replicate();
        $row->position = (int) Thread::query()->firstOrFail()->storedMessages()->max('position') + 1;
        $row->type = MessageMapper::TYPE_ASSISTANT;
        $row->payload = MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_open', 'tick', [], 'call_open')], [],
            $asked ? [new ToolApprovalRequest('apr_01MA4B4TWZ939Q8Z39EJZVXK7C', 'fc_open')] : []));
        $row->save();
    });
    Exceptions::fake();

    resumeLockSettle($how)($session);

    Exceptions::assertNothingReported();
    expect($session->run()['id'])->toBe($parked)
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(resumeLockRows())->toHaveCount(4);
})->with(['an open call' => false, 'an asked call' => true])->with('settled by');

it('resumes only the run the stored run slot and pending record still describe', function (string $change, string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    // The stored state changes while the completion is announced, inside the
    // hold the completion took.
    Event::listen(PendingToolSettled::class, function () use ($session, $change, $parked): void {
        if ($change === 'a pending record') {
            $session->putPendingToolRecord(['run_id' => $parked, 'held' => [], 'calls' => []]);

            return;
        }
        (function () use ($change): void {
            $run = $this->storedRun();
            $this->write('run', [...$run, ...match ($change) {
                'another run id' => ['id' => 'run_'.str_repeat('0', 24)],
                'not resumable' => ['resumable' => false],
                'a child run' => ['parent_run_id' => 'run_'.str_repeat('1', 24)],
            }]);
        })->call($session);
    });
    Exceptions::fake();

    resumeLockSettle($how)($session);

    Exceptions::assertNothingReported();
    expect(pwire()->models())->toBe(['gpt-a'])
        ->and(resumeLockRows())->toHaveCount(3);
})->with(['another run id', 'not resumable', 'a child run', 'a pending record'])->with('settled by');

it('resumes only when the newest row was written by the run itself', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    // A row the host wrote, tagged with the run's id.
    Event::listen(PendingToolSettled::class, function (): void {
        $rows = Thread::query()->firstOrFail()->storedMessages();
        $row = $rows->orderByDesc('position')->firstOrFail()->replicate();
        $row->position = (int) Thread::query()->firstOrFail()->storedMessages()->max('position') + 1;
        $row->type = MessageMapper::TYPE_USER;
        $row->payload = MessageMapper::toArray(new UserMessage('A note from the host.'));
        $row->harness_written = false;
        $row->save();
    });
    Exceptions::fake();

    resumeLockSettle($how)($session);

    Exceptions::assertNothingReported();
    expect($session->run()['id'])->toBe($parked)
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(resumeLockRows())->toHaveCount(4);
})->with('settled by');

it('announces nothing for a run whose end could not be stored', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    (fn () => $this->config['modes'] = [])->call(app(ModeRegistry::class));
    ResumeLockStore::$refuseWrite = static fn (array $state): bool => is_array($state['run'] ?? null)
        && ($state['run']['id'] ?? null) === $parked && ($state['run']['status'] ?? null) === 'failed';
    $failed = [];
    Event::listen(RunFailed::class, function (RunFailed $event) use (&$failed): void {
        $failed[] = $event->runId;
    });
    Exceptions::fake();

    resumeLockSettle($how)($session);
    ResumeLockStore::$refuseWrite = null;

    Exceptions::assertReported(fn (RuntimeException $reported): bool => str_starts_with($reported->getMessage(), 'A settled run could not be ended'));
    expect($failed)->toBe([])
        ->and($session->run()['status'])->toBe('awaiting_tool');
})->with('settled by');

it('announces one end for a run cancelled before its resumed run begins', function (int $nth, string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    // Another process cancels the run at the nth query after its tool
    // completes: one of them lands before the resumed run begins.
    $armed = false;
    $count = 0;
    $busy = false;
    Event::listen(PendingToolSettled::class, function () use (&$armed): void {
        $armed = true;
    });
    DB::listen(function () use (&$armed, &$count, &$busy, $nth, $parked): void {
        if (! $armed || $busy || ++$count !== $nth) {
            return;
        }
        $busy = true;
        try {
            pendingSession()->cancel($parked);
        } finally {
            $busy = false;
        }
    });
    $ends = [];
    Event::listen([RunFailed::class, RunCancelled::class], function (RunFailed|RunCancelled $event) use (&$ends, $parked): void {
        if ($event->runId === $parked) {
            $ends[] = class_basename($event);
        }
    });

    resumeLockSettle($how)($session);

    expect(count($ends))->toBeLessThanOrEqual(1);
    if ($session->runStatus($parked) === 'cancelled') {
        expect($ends)->toBe(['RunCancelled']);
    }
})->with(range(1, 16))->with('settled by');

it('announces the end of a named agent\'s run under that agent', function (string $how): void {
    config()->set('prism-harness.agents', ['scout' => ['default' => 'chat', 'owner' => 'host.resume-test', 'modes' => ['chat' => ['tools' => ['write_report']]]]]);
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    pendingSession();
    $writer = (fn () => $this->tools['write_report'])->call(app(ToolRegistry::class));
    app(ToolRegistry::class)->forAgent('scout')->register($writer, 'host.resume-test');
    $session = app(PrismHarness::class)->forAgent('scout')->for(Participant::firstOrCreate(['name' => 'Fallback']))->session('pending');
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    (fn () => $this->config['modes'] = [])->call(app(ModeRegistry::class)->forAgent('scout'));
    $failed = [];
    Event::listen(RunFailed::class, function (RunFailed $event) use (&$failed): void {
        $failed[] = $event;
    });

    resumeLockSettle($how)($session);

    expect($session->agent())->toBe('scout')
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->runId)->toBe($parked)
        ->and($failed[0]->harnessAgent)->toBe('scout')
        ->and($failed[0]->rootRunId)->toBe($parked);
})->with('settled by');
