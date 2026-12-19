<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\FencedSessionStore;
use Prism\Harness\Enums\Durability;
use Prism\Harness\Events\RunFellBack;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Support\RunLeases;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;
use Tests\Support\G360;

require_once __DIR__.'/Support/PendingFixtures.php';

// A run renews its session lease at each model step and tool call, so a turn
// of many short steps outlasts one lock_ttl, while a single call longer than
// it, or a lease another worker took, ends the run with nothing more
// written. The clock is the application's: each tool moves it, no sleeping.

final class LeaseClock
{
    /** @var list<Closure(): void> what each call of the `work` tool does, in order */
    public array $calls = [];

    public int $ran = 0;
}

function leaseClock(): LeaseClock
{
    return app(LeaseClock::class);
}

function advanceClock(int $seconds): void
{
    Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
}

function leaseSession(): Session
{
    config()->set('prism-harness.agent.lock_ttl', 60);
    $session = fallbackSession('openai', 'gpt-a', [], ['work'], 'renewal');
    $registry = app(ToolRegistry::class);
    if (! in_array('work', $registry->names(), true)) {
        $registry->register((new Tool)->as('work')->for('Work')->withStringParameter('topic', 'Topic')
            ->using(function (string $topic): string {
                $clock = leaseClock();
                $step = array_shift($clock->calls);
                $clock->ran++;
                if ($step !== null) {
                    $step();
                }

                return 'worked';
            }));
    }

    return $session;
}

function leaseRowCount(): int
{
    return (int) DB::table('harness_thread_messages')->count();
}

/** A reply in the form the entry asks for: a body for send(), an event stream for stream(). */
function leaseCall(string $entry, string $id): void
{
    if ($entry === 'send') {
        pwire()->reply('gpt-a', 200, fakeOpenaiCall('work', $id));

        return;
    }
    $call = ['id' => 'fc_'.$id, 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"topic":"q3"}', 'call_id' => $id, 'name' => 'work'];
    pwire()->reply('gpt-a', 200, leaseSse([
        ['type' => 'response.created', 'response' => ['id' => 'resp_'.$id, 'model' => 'gpt-a', 'created_at' => 1]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$call, 'status' => 'in_progress', 'arguments' => '']],
        ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_'.$id, 'output_index' => 0, 'delta' => '{"topic":"q3"}'],
        ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_'.$id, 'output_index' => 0, 'arguments' => '{"topic":"q3"}'],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $call],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_'.$id, 'model' => 'gpt-a', 'status' => 'completed', 'usage' => openaiUsage(), 'output' => [$call]]],
    ]), ['Content-Type' => 'text/event-stream']);
}

function leaseText(string $entry, string $text): void
{
    if ($entry === 'send') {
        pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', $text));

        return;
    }
    $message = ['id' => 'msg_t', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]];
    pwire()->reply('gpt-a', 200, leaseSse([
        ['type' => 'response.created', 'response' => ['id' => 'resp_t', 'model' => 'gpt-a', 'created_at' => 1]],
        ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$message, 'status' => 'in_progress', 'content' => []]],
        ['type' => 'response.output_text.delta', 'item_id' => 'msg_t', 'output_index' => 0, 'content_index' => 0, 'delta' => $text],
        ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $message],
        ['type' => 'response.completed', 'response' => ['id' => 'resp_t', 'model' => 'gpt-a', 'status' => 'completed', 'usage' => openaiUsage(), 'output' => [$message]]],
    ]), ['Content-Type' => 'text/event-stream']);
}

/** @param list<array<string, mixed>> $events */
function leaseSse(array $events): string
{
    return implode('', array_map(fn (array $event): string => 'event: '.$event['type'].chr(10).'data: '.json_encode($event).chr(10).chr(10), $events));
}

function leaseRun(Session $session, string $entry): void
{
    $entry === 'send' ? $session->send('go') : iterator_to_array($session->stream('go'), false);
}

beforeEach(function (): void {
    app()->instance(FallbackWire::class, new FallbackWire);
    app()->instance(FallbackTimer::class, new FakeTimer);
    app()->instance(PendingProbe::class, new PendingProbe);
    app()->instance(LeaseClock::class, new LeaseClock);
    app(LimitWindows::class)->flush();
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('completes a turn of steps that together outlast one lock_ttl', function (string $entry): void {
    leaseCall($entry, 'call_1');
    leaseCall($entry, 'call_2');
    leaseText($entry, 'all done');
    pwire()->install();
    $session = leaseSession();
    // 40 seconds each: 80 in all, past the 60-second lock_ttl, none alone.
    leaseClock()->calls = [fn () => advanceClock(40), fn () => advanceClock(40)];

    leaseRun($session, $entry);

    expect(leaseClock()->ran)->toBe(2)
        ->and(pwire()->models())->toBe(['gpt-a', 'gpt-a', 'gpt-a'])
        ->and($session->run()['status'])->toBe('completed');
})->with(['send', 'stream']);

it('refuses a run whose single call outlasted lock_ttl, writing nothing after it', function (string $entry): void {
    leaseCall($entry, 'call_1');
    leaseText($entry, 'never asked');
    pwire()->install();
    $session = leaseSession();
    $rows = null;
    leaseClock()->calls = [function () use (&$rows): void {
        $rows = leaseRowCount();
        advanceClock(61);
    }];

    $thrown = null;
    try {
        leaseRun($session, $entry);
    } catch (SessionLockLost $lost) {
        $thrown = $lost;
    }

    expect($thrown)->toBeInstanceOf(SessionLockLost::class)
        ->and(pwire()->models())->toBe(['gpt-a'])
        ->and(leaseRowCount())->toBe($rows);
})->with(['send', 'stream']);

it('refuses a renewal once another worker took the session, writing nothing after it', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('work', 'call_1'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'never asked'))->install();
    $session = leaseSession();
    $rows = null;
    leaseClock()->calls = [function () use ($session, &$rows): void {
        $rows = leaseRowCount();
        RunLeases::take($session->key(), 'another-worker', RunLeases::nowMs() + 600_000);
    }];

    expect(fn () => $session->send('go'))->toThrow(SessionLockLost::class);
    expect(pwire()->models())->toBe(['gpt-a'])
        ->and(leaseRowCount())->toBe($rows)
        ->and(DB::table('harness_run_leases')->value('token'))->toBe('another-worker');
});

it('renews only a lease its token still holds unexpired, never one lapsed or retaken', function (): void {
    $key = 'session:renewal';
    $lease = ['key' => $key, 'token' => 'mine'];
    RunLeases::take($key, 'mine', RunLeases::nowMs() + 60_000);

    advanceClock(30);
    RunLeases::renew($lease, 60);
    expect(DB::table('harness_run_leases')->value('lease_until'))->toBe(RunLeases::nowMs() + 60_000);

    // Lapsed: refused, and the row is as it was.
    advanceClock(61);
    $lapsed = (array) DB::table('harness_run_leases')->first();
    expect(fn () => RunLeases::renew($lease, 60))->toThrow(SessionLockLost::class);
    expect((array) DB::table('harness_run_leases')->first())->toBe($lapsed);

    // Retaken: refused, and the other worker's lease is as it was.
    RunLeases::take($key, 'theirs', RunLeases::nowMs() + 60_000);
    $theirs = (array) DB::table('harness_run_leases')->first();
    expect(fn () => RunLeases::renew($lease, 60))->toThrow(SessionLockLost::class);
    expect((array) DB::table('harness_run_leases')->first())->toBe($theirs);
});

// A subagent's run holds its own session, and its parent's turn waits on it
// as on one tool call. Each of the child's steps renews the parent's lease
// too, so a child of many short steps never costs its parent the session.
it('renews the parent run\'s lease at each step of its subagent', function (): void {
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.lock_ttl', 60);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.max_steps', 8);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'worker' => ['description' => 'Work.', 'mode' => 'work', 'max_steps' => 4],
    ]);
    config()->set('prism-harness.agent.modes.work', [
        'system_prompt' => 'Work.', 'tools' => ['slow'], 'skills' => [], 'max_steps' => 8, 'requires_approval' => [],
    ]);
    app(ToolRegistry::class)->register((new Tool)->as('slow')->for('Slow.')->withStringParameter('text', 'Text')
        ->using(function (string $text): string {
            advanceClock(40);

            return $text;
        }));
    G360::calls([['worker', ['task' => 'Go']]]);   // parent
    G360::calls([['slow', ['text' => 'one']]]);     // child: 40 seconds
    G360::calls([['slow', ['text' => 'two']]]);     // child: 40 more, 80 in all
    G360::text('Child done.');                      // child
    G360::text('Parent done.');                     // parent
    $parent = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');

    $parent->send('Go');

    expect($parent->run()['status'])->toBe('completed')
        ->and(G360::threadText())->toContain('Parent done.');
});

it('refuses a subagent\'s next step once another worker took its parent\'s session', function (): void {
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.lock_ttl', 60);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.max_steps', 8);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'worker' => ['description' => 'Work.', 'mode' => 'work', 'max_steps' => 4],
    ]);
    config()->set('prism-harness.agent.modes.work', [
        'system_prompt' => 'Work.', 'tools' => ['takeover'], 'skills' => [], 'max_steps' => 8, 'requires_approval' => [],
    ]);
    $parent = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $seen = ['requests' => null, 'rows' => null];
    app(ToolRegistry::class)->register((new Tool)->as('takeover')->for('Takeover.')->withStringParameter('text', 'Text')
        ->using(function (string $text) use ($parent, &$seen): string {
            // Another worker takes the PARENT's session while the child works.
            RunLeases::take($parent->key(), 'another-worker', RunLeases::nowMs() + 600_000);
            $seen = ['requests' => count(Http::recorded()), 'rows' => leaseRowCount()];

            return $text;
        }));
    G360::calls([['worker', ['task' => 'Go']]]);       // parent
    G360::calls([['takeover', ['text' => 'one']]]);     // child
    G360::text('Child never asked again.');             // child: must not be requested
    G360::text('Parent never asked again.');

    expect(fn () => $parent->send('Go'))->toThrow(SessionLockLost::class);
    expect(count(Http::recorded()))->toBe($seen['requests'])
        ->and(leaseRowCount())->toBe($seen['rows'])
        ->and(DB::table('harness_run_leases')->where('session_hash', hash('sha256', $parent->key()))->value('token'))->toBe('another-worker');
});

/** The database store behind a wrapper that is fenced but cannot renew its lock. */
function nonRenewingSession(): Session
{
    leaseSession();
    $inner = new DatabaseSessionStore(DB::connection());
    $store = new class($inner) implements FencedSessionStore
    {
        public function __construct(private readonly DatabaseSessionStore $inner) {}

        public function get(string $key): ?array
        {
            return $this->inner->get($key);
        }

        public function put(string $key, array $payload, ?int $ttlSeconds = null): void
        {
            $this->inner->put($key, $payload, $ttlSeconds);
        }

        public function forget(string $key): void
        {
            $this->inner->forget($key);
        }

        public function withLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
        {
            return $this->inner->withLock($key, $callback, $ttlSeconds, $waitSeconds);
        }

        public function durability(): Durability
        {
            return $this->inner->durability();
        }

        public function withFencedLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
        {
            return $this->inner->withFencedLock($key, $callback, $ttlSeconds, $waitSeconds);
        }

        public function putIfOwned(string $sessionKey, string $token, array $payload, ?int $ttlSeconds = null): bool
        {
            return $this->inner->putIfOwned($sessionKey, $token, $payload, $ttlSeconds);
        }
    };

    return new Session(Participant::firstOrCreate(['name' => 'Fallback']), 'renewal-fixed', $store, $inner, runtime: app(AgentRuntime::class));
}

it('fences a run on a store that cannot renew, so a step past lock_ttl fails closed', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('work', 'call_1'))
        ->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'never asked'))->install();
    $session = nonRenewingSession();
    $rows = null;
    leaseClock()->calls = [function () use (&$rows): void {
        $rows = leaseRowCount();
        advanceClock(61);
    }];

    expect(fn () => $session->send('go'))->toThrow(SessionLockLost::class);
    expect(pwire()->models())->toBe(['gpt-a'])
        ->and(leaseRowCount())->toBe($rows);
});

it('keeps a run on a store that cannot renew to lock_ttl from its start, extending nothing', function (): void {
    leaseCall('send', 'call_1');
    leaseCall('send', 'call_2');
    leaseText('send', 'never asked');
    pwire()->install();
    $session = nonRenewingSession();
    // 40 seconds each: neither alone outlasts lock_ttl, but nothing extends it.
    leaseClock()->calls = [fn () => advanceClock(40), fn () => advanceClock(40)];

    expect(fn () => $session->send('go'))->toThrow(SessionLockLost::class);
    expect(pwire()->models())->toBe(['gpt-a', 'gpt-a']);
});

it('checks the lease before a fallback attempt, so a run that lost it asks no other provider', function (bool $capped): void {
    pwire()->reply('gpt-a', 500, ['error' => ['message' => 'boom', 'type' => 'server_error']])
        ->reply('gpt-b', 200, fakeOpenaiText('gpt-b', 'never asked'))->install();
    $session = fallbackSession('openai', 'gpt-a', [['provider' => 'openai', 'model' => 'gpt-b']], ['tick'], 'renewal-fallback');
    $rows = null;
    // Between the failed attempt and the next: another worker takes the session.
    Event::listen(RunFellBack::class, function () use ($session, &$rows): void {
        $rows = leaseRowCount();
        RunLeases::take($session->key(), 'another-worker', RunLeases::nowMs() + 600_000);
    });

    expect(fn () => $session->send('go', context: $capped ? fallbackContext() : RunContext::root('renewal-uncapped', new RunBudget(8), fallbackPricing())))->toThrow(SessionLockLost::class);
    expect(pwire()->models())->toBe(['gpt-a'])
        ->and($rows)->not->toBeNull()
        ->and(leaseRowCount())->toBe($rows)
        ->and(DB::table('harness_run_leases')->value('token'))->toBe('another-worker');
})->with(['uncapped' => false, 'capped' => true]);
