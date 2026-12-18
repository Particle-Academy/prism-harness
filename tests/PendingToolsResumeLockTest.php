<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Events\PendingToolSettled;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Stores\DatabaseSessionStore;

require_once __DIR__.'/Support/PendingFixtures.php';

// Settling a turn's last pending tool and resuming that turn happen under one
// hold of the session lock. Each row enters where a host enters
// (Session::completeTool / Session::expirePendingTools) and puts another
// request at the first session-lock acquire after the settle: it must never
// run between the two, and the turn must never be left waiting on nothing.

final class ResumeLockStore extends DatabaseSessionStore
{
    /** Set once the held calls are settled. */
    public static bool $armed = false;

    /** The session whose lock is watched. */
    public static string $key = '';

    /** @var null|Closure(): void run once, at the first session-lock acquire after the settle */
    public static ?Closure $afterSettle = null;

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

it('resumes the turn before any other request can run on the session', function (string $how): void {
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

    // The session is free once the resumed turn ends.
    ResumeLockStore::$afterSettle = null;
    resumeLockTurn('another prompt')();
    expect(ResumeLockOutcomes::$outcomes)->toContain('ran')
        ->and(resumeLockRows()[4])->toBe('user:another prompt');
})->with('settled by');

it('never answers an approval another request is waiting on', function (string $how): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['tick']);
    // Whichever turn runs next asks for a call that needs a person.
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

it('never leaves the turn waiting on nothing when another request takes the session', function (string $how): void {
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
    // Either the turn resumed, or it still lists what it waits on and a
    // later completion resumes it: never awaiting a tool with none pending.
    expect(($run['status'] ?? null) === 'awaiting_tool' && $session->pendingTools() === [])->toBeFalse()
        ->and($run['status'] ?? null)->toBe('completed')
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a'])
        ->and(resumeLockRows()[3])->toBe('assistant:resumed answer calls=0');
})->with('settled by');

it('refuses a settle while another request holds the session, writing nothing, and resumes on retry', function (string $how): void {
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

it('ends the settled run when its resume cannot begin, never leaving it waiting on nothing', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    // The resumed run cannot begin: the session's mode no longer resolves.
    (fn () => $this->config['modes'] = [])->call(app(ModeRegistry::class));

    resumeLockSettle($how)($session);

    $run = $session->run();
    expect($run['id'])->toBe($parked)
        ->and($run['status'])->toBe('failed')
        ->and($session->pendingTools())->toBe([])
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(resumeLockRows()[2])->toStartWith('tool_result:');
})->with('settled by');

it('resumes nothing once the settled run is no longer the one awaiting its tools', function (string $how): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'resumed answer'))->install();
    $session = pendingSession();
    $session->send('write the q3 report');
    $parked = $session->run()['id'];
    // A cancel lands while the settle is announced, before the resume.
    Event::listen(PendingToolSettled::class, function () use ($parked): void {
        pendingSession()->cancel($parked);
    });
    Exceptions::fake();

    resumeLockSettle($how)($session);

    // Refused before it was tried: no resume was attempted and failed.
    Exceptions::assertNothingReported();
    expect($session->run()['id'])->toBe($parked)
        ->and($session->run()['status'])->toBe('cancelled')
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(resumeLockRows())->toHaveCount(3);
})->with('settled by');

it('leaves a resume that began and failed to its own run, ending nothing else', function (string $how): void {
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
