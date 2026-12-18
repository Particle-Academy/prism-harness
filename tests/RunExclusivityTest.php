<?php

declare(strict_types=1);

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HeldSessionLocks;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\DatabaseAddressIndex;
use Prism\Harness\Sessions\IndexedSessionStore;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionAddress;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Stores\RedisSessionStore;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\Subagent;
use Prism\Harness\Subagents\SubagentOutcome;
use Prism\Harness\Subagents\SubagentResult;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Support\RunLeases;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;
use Tests\Support\G360;

/** Redis commands on one clock, enough for a fenced lock: SET NX EX, GET, SETEX and the store's scripts. */
final class OxRedisCommands
{
    /** @var array<string, string> */
    public array $values = [];

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, string $value, mixed ...$options): bool
    {
        if ($options !== [] && isset($this->values[$key])) {
            return false;
        }
        $this->values[$key] = $value;

        return true;
    }

    public function setex(string $key, int $ttl, string $value): bool
    {
        $this->values[$key] = $value;

        return true;
    }

    public function eval(string $script, int $keyCount, string ...$arguments): int
    {
        if ($keyCount === 1) {
            // Compare-and-delete: only the token that holds the lock.
            if (($this->values[$arguments[0]] ?? null) !== $arguments[1]) {
                return 0;
            }
            unset($this->values[$arguments[0]]);

            return 1;
        }
        [$lock, $state, $token, $payload] = $arguments;
        if (($this->values[$lock] ?? null) !== $token) {
            return 0;
        }
        $this->values[$state] = $payload;

        return 1;
    }
}

// One running turn per session, and a session lock only its holder gives up.
//
// A runner start is let through by a gate that reads the child's delegation
// count, whose hold is not renewed while a turn runs; the session's own lock
// is what keeps a second run out, so a start the gate lets through over a
// live turn must still be refused by that lock. And a request that times out
// waiting for a lock (SessionLocked) must leave the lock with its holder: a
// second request, a decision say, still cannot land inside the held turn.

beforeEach(function (): void {
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    config()->set('prism-harness.agent.modes.chat.max_steps', 8);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'worker' => ['description' => 'Work.', 'mode' => 'work', 'max_steps' => 3],
    ]);
    config()->set('prism-harness.agent.modes.work', [
        'system_prompt' => 'Work.', 'tools' => ['weather'], 'skills' => [], 'max_steps' => 8, 'requires_approval' => ['weather'],
    ]);
    $this->ran = 0;
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran++;

                return 'Sunny';
            }),
    ]);
});

function oxRoot(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function oxChild(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::worker');
}

function oxWorker(): Subagent
{
    return new Subagent('worker', 'Work.', 'work', new RunBudget(3));
}

/** The child parks on weather after one step in a first root turn. */
function oxParkedChild(): void
{
    G360::calls([['worker', ['task' => 'Go']]]);
    G360::calls([['weather', ['city' => 'Paris']]]);
    G360::text('Asked.');
    oxRoot()->send('Go');
    expect(oxChild()->thread()->pendingApprovalIds())->toHaveCount(1);
}

/** Every live hold on the child's delegation count, dated older than lock_ttl: the gate reads it as lapsed. */
function oxAgeDelegationHolds(): int
{
    $key = oxChild()->key().':delegation-steps';
    $row = DB::table('harness_session_state')->where('key', $key)->first();
    $state = json_decode((string) $row->payload, true);
    $aged = 0;
    foreach ($state['holds'] as $runId => $hold) {
        $state['holds'][$runId]['at'] = $hold['at'] - 10_000;
        $aged++;
    }
    DB::table('harness_session_state')->where('key', $key)->update(['payload' => json_encode($state)]);

    return $aged;
}

function oxLeaseToken(Session $session): ?string
{
    $token = DB::table('harness_run_leases')->where('session_hash', hash('sha256', $session->key()))->value('token');

    return is_string($token) ? $token : null;
}

/** @return array<string, string> */
function oxSnapshot(): array
{
    $out = [];
    foreach (DB::table('harness_session_state')->orderBy('key')->get() as $row) {
        $out['state '.$row->key] = (string) $row->payload;
    }
    foreach (DB::table('harness_thread_messages')->orderBy('id')->get() as $row) {
        $out['row '.$row->id] = (string) json_encode($row);
    }
    foreach (DB::table('harness_run_leases')->orderBy('session_hash')->get() as $row) {
        $out['lease '.$row->session_hash] = (string) json_encode($row);
    }

    return $out;
}

it('refuses a runner start over a live turn on the child even once the gate reads its count hold as lapsed', function (): void {
    oxParkedChild();
    $pending = oxChild()->thread()->pendingApprovalIds();
    for ($i = 0; $i < 5; $i++) {
        G360::calls([['weather', ['city' => 'Paris']]]);
    }
    $probe = null;
    G360::$onRequest = function () use (&$probe): void {
        if ($probe !== null) {
            return;
        }
        $probe = [];
        G360::$onRequest = null;
        // The host's turn on the child is live: it holds the child's lock
        // and lease, and its count hold now reads as lapsed.
        $probe['aged'] = oxAgeDelegationHolds();
        $probe['busy'] = app(RunTrees::class)->delegationBusy(oxChild());
        $probe['token'] = oxLeaseToken(oxChild());
        $probe['requests'] = count(Http::recorded());
        $probe['before'] = oxSnapshot();
        $probe['result'] = app(SubagentRunner::class)->run(oxWorker(), oxRoot(), RunContext::root('run_root', new RunBudget(8)), 'run_root', 'Start over');
        $probe['after'] = oxSnapshot();
        $probe['requests_after'] = count(Http::recorded());
        $probe['token_after'] = oxLeaseToken(oxChild());
    };
    G360::$queue = [];
    G360::calls([['weather', ['city' => 'Paris']]]);
    G360::text('Host turn done.');
    try {
        oxChild()->approve($pending[0]);
    } catch (Throwable) {
    }
    G360::$onRequest = null;

    /** @var SubagentResult $result */
    $result = $probe['result'];
    expect($probe['aged'])->toBeGreaterThan(0)
        // The gate no longer sees the turn: only the session lock stands.
        ->and($probe['busy'])->toBeFalse()
        ->and($probe['token'])->not->toBeNull()
        ->and($result->outcome)->not->toBe(SubagentOutcome::Completed)
        ->and((string) $result->reason)->toContain('SessionLocked')
        ->and($probe['after'])->toBe($probe['before'])
        ->and($probe['requests_after'])->toBe($probe['requests'])
        ->and($probe['token_after'])->toBe($probe['token']);
});

it('lets a runner start take a child whose live turn lost its lock, and that turn then writes and asks nothing more', function (): void {
    oxParkedChild();
    $pending = oxChild()->thread()->pendingApprovalIds();
    $probe = null;
    G360::$onRequest = function () use (&$probe): void {
        if ($probe !== null) {
            return;
        }
        $probe = [];
        G360::$onRequest = null;
        $child = oxChild();
        $probe['host_run'] = $child->run()['id'] ?? null;
        // The host's single call outlives lock_ttl: its store lock and its
        // run lease lapse, and its count hold reads as lapsed.
        oxAgeDelegationHolds();
        DB::table('harness_session_state')->where('key', 'lock:'.$child->key())->update(['expires_at' => '2000-01-01 00:00:00']);
        DB::table('harness_run_leases')->where('session_hash', hash('sha256', $child->key()))->update(['lease_until' => RunLeases::nowMs() - 1]);
        $probe['result'] = app(SubagentRunner::class)->run(oxWorker(), oxRoot(), RunContext::root('run_root', new RunBudget(8)), 'run_root', 'Start over');
        $probe['slot'] = oxChild()->run();
        $probe['rows'] = DB::table('harness_thread_messages')->count();
        // Any model request from here on is a new one the host's turn made.
        $probe['later'] = [];
        G360::$onRequest = function (int $request) use (&$probe): void {
            $probe['later'][] = $request;
        };
    };
    G360::$queue = [];
    // The start's own turn answers first (it asks while the host's request
    // is still out), then the host's call returns with a further call.
    G360::text('Started over.');
    G360::calls([['weather', ['city' => 'Rome']]]);
    G360::text('Host turn done.');
    $thrown = null;
    try {
        oxChild()->approve($pending[0]);
    } catch (Throwable $failure) {
        $thrown = $failure;
    }
    G360::$onRequest = null;

    /** @var SubagentResult $result */
    $result = $probe['result'];
    expect($result->outcome)->toBe(SubagentOutcome::Completed)
        ->and($probe['slot']['id'] ?? null)->toBe($result->runId)
        ->and($probe['host_run'])->not->toBe($result->runId)
        // The host's turn, once its call returned, wrote no row, asked the
        // model nothing more, and left the start's run in the slot.
        ->and($thrown)->toBeInstanceOf(SessionLockLost::class)
        ->and(DB::table('harness_thread_messages')->count())->toBe($probe['rows'])
        ->and($probe['later'])->toBe([])
        ->and(oxChild()->run()['id'] ?? null)->toBe($result->runId)
        ->and(oxChild()->run()['status'] ?? null)->toBe('completed');
});

it('keeps a decision out of a live turn however many decisions time out waiting for it', function (): void {
    $root = oxRoot();
    G360::calls([['weather', ['city' => 'Paris']]]);
    $pending = $root->send('Weather?')->pendingApprovals()[0];
    $probe = null;
    G360::$onRequest = function () use (&$probe, $pending): void {
        if ($probe !== null) {
            return;
        }
        $probe = ['rows' => DB::table('harness_thread_messages')->count(), 'token' => oxLeaseToken(oxRoot()), 'caught' => []];
        G360::$onRequest = null;
        foreach ([0, 0, 1] as $wait) {
            config()->set('prism-harness.agent.lock_wait', $wait);
            try {
                oxRoot()->decide([new ToolApprovalResponse($pending->approvalId, false, 'no')]);
                $probe['caught'][] = 'landed';
            } catch (Throwable $failure) {
                $probe['caught'][] = $failure::class;
            }
        }
        config()->set('prism-harness.agent.lock_wait', 0);
        $probe['rows_after'] = DB::table('harness_thread_messages')->count();
        $probe['token_after'] = oxLeaseToken(oxRoot());
    };
    G360::text('A new answer.');
    $response = oxRoot()->send('Never mind, tell me a joke.');

    expect($probe['caught'])->toBe([SessionLocked::class, SessionLocked::class, SessionLocked::class])
        ->and($probe['rows_after'])->toBe($probe['rows'])
        ->and($probe['token'])->not->toBeNull()
        ->and($probe['token_after'])->toBe($probe['token'])
        ->and($response->text())->toBe('A new answer.')
        ->and($this->ran)->toBe(0);
});

/** @return array<string, Closure(): array{0: HeldSessionLocks, 1: Closure(string): ?string}> */
function oxStores(): array
{
    $database = static fn (): array => [
        new DatabaseSessionStore(DB::connection()),
        static function (string $key): ?string {
            $payload = DB::table('harness_session_state')->where('key', 'lock:'.$key)->value('payload');

            return is_string($payload) ? (json_decode($payload, true)['owner'] ?? null) : null;
        },
    ];

    return [
        'database' => $database,
        'redis' => static function (): array {
            $commands = new OxRedisCommands;
            $factory = Mockery::mock(RedisFactory::class);
            $factory->shouldReceive('connection')->andReturn($commands);

            return [
                new RedisSessionStore($factory),
                static fn (string $key): ?string => $commands->values['harness:lock:'.$key] ?? null,
            ];
        },
        'indexed database' => static function () use ($database): array {
            [$inner, $owner] = $database();
            $participant = Participant::query()->firstOrCreate(['name' => 'Ada']);

            return [new IndexedSessionStore($inner, new DatabaseAddressIndex(DB::connection()), SessionAddress::forParticipant($participant, 'exclusive', 'exclusive-agent'), 'ephemeral'), $owner];
        },
    ];
}

it('never gives up or takes a held lock for a waiter that timed out', function (string $name): void {
    [$store, $owner] = oxStores()[$name]();
    $key = 'session:exclusive';
    $holder = $store->acquireFencedLock($key, 60, 0);
    $caught = [];
    $attempts = [
        static fn () => $store->withFencedLock($key, static fn () => 'ran', 60, 0),
        static fn () => $store->withLock($key, static fn () => 'ran', 60, 0),
        static fn () => $store->acquireFencedLock($key, 60, 0),
        static fn () => $store->withFencedLock($key, static fn () => 'ran', 60, 1),
        static fn () => $store->acquireFencedLock($key, 60, 0),
    ];
    foreach ($attempts as $attempt) {
        try {
            $caught[] = $attempt();
        } catch (Throwable $failure) {
            $caught[] = $failure::class;
        }
    }

    expect($caught)->toBe(array_fill(0, 5, SessionLocked::class))
        ->and($owner($key))->toBe($holder)
        ->and($store->putIfOwned($key, $holder, ['mid' => 'turn'], 60))->toBeTrue()
        ->and($store->putIfOwned($key, 'not-the-holder', ['late' => 'write'], 60))->toBeFalse()
        ->and($store->get($key.':ephemeral'))->toBe(['mid' => 'turn']);

    $store->releaseFencedLock($key, 'not-the-holder');
    expect($owner($key))->toBe($holder);
    $store->releaseFencedLock($key, $holder);
    expect($store->withFencedLock($key, static fn () => 'ran', 60, 0))->toBe('ran');
})->with(['database', 'redis', 'indexed database']);
