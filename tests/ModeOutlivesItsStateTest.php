<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Enums\Durability;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/AskedPayments.php';

// The short-lived state of a session can expire or be flushed. Its mode stays
// all the same: "strict" asks before each payment, the default mode "chat"
// pays without asking.

beforeEach(function (): void {
    paySetUp($this);
    $chat = config('prism-harness.agent.modes.chat');
    config()->set('prism-harness.agent.modes', ['chat' => [...$chat, 'requires_approval' => []], 'strict' => $chat, 'other' => $chat]);
    $this->names = [];
});

/** The short-lived state is gone, under both keys it can have. */
function lastingLose(): void
{
    $store = app(SessionStoreManager::class)->ephemeral();
    $store->forget(paySession()->key().':ephemeral');
    $store->forget(paySession()->key());
}

/** The state as an earlier version leaves it: no lasting copy of the mode, and no note of one. */
function lastingEarlier(): void
{
    DB::table('harness_session_state')->where('key', paySession()->key().':mode')->delete();
    $store = app(SessionStoreManager::class)->ephemeral();
    $state = $store->get(paySession()->key().':ephemeral') ?? [];
    unset($state['mode_kept']);
    $store->put(paySession()->key().':ephemeral', $state);
}

/** A store that fails, or drops what it is given, when a mode is written or forgotten. */
final class LastingStore implements SessionStore
{
    public function __construct(private SessionStore $inner, private string $with) {}

    public function get(string $key): ?array
    {
        return $this->inner->get($key);
    }

    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        if ($this->with === 'fails') {
            throw new RuntimeException('The store is away.');
        }
        if ($this->with !== 'drops the lasting copy' || ! str_ends_with($key, ':mode')) {
            $this->inner->put($key, $payload, $ttlSeconds);
        }
    }

    public function forget(string $key): void
    {
        if ($this->with === 'cannot forget') {
            throw new RuntimeException('The store is away.');
        }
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
}

/** The session of paySession() with stores of its own. */
function lastingSession(?SessionStore $ephemeral = null, ?SessionStore $durable = null): Session
{
    $stores = app(SessionStoreManager::class);

    return new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $ephemeral ?? $stores->ephemeral(), $durable ?? $stores->durable());
}

it('asks in its old mode when a new message comes after the state is lost', function (): void {
    paySession()->usingMode('strict');
    paySession()->send('hello');
    lastingLose();
    $this->names = ['ALICE'];

    expect(payAsk())->toHaveCount(1)
        ->and($this->paid)->toBe([]);
});

it('runs an approved call once in its old mode when the answer comes after the state is lost, and asks about the next', function (string $way): void {
    paySession()->usingMode('strict');
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    lastingLose();

    expect(payAnswer($way, [[$alice, true], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE', 'BOB']);

    lastingLose();
    $this->names = [5 => 'CAROL'];

    expect(payAsk())->toHaveCount(1)
        ->and($this->paid)->toBe(['ALICE', 'BOB']);
})->with(['decide()', 'streamDecision()']);

it('asks about a new call in the turn that goes on after the answer', function (): void {
    paySession()->usingMode('strict');
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    lastingLose();
    $this->names = [5 => 'CAROL'];

    expect(payAnswer('decide()', [[$alice, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and($this->requests)->toHaveCount(2)
        ->and($this->names)->toBe([]);
});

it('keeps the mode in the durable store, under the key of the session followed by :mode', function (): void {
    paySession()->usingMode('strict');

    expect(app(SessionStoreManager::class)->durable()->get(paySession()->key().':mode'))->toBe(['mode' => 'strict'])
        ->and(paySession()->forget()->mode())->toBeNull()
        ->and(app(SessionStoreManager::class)->durable()->get(paySession()->key().':mode'))->toBe(['mode' => null, 'forgotten' => true]);
});

it('goes back to the default mode when the application forgets the state', function (): void {
    paySession()->usingMode('strict');
    paySession()->send('hello');
    paySession()->forget();
    $this->names = ['ALICE'];

    expect(paySession()->mode())->toBeNull();

    paySession()->send('go');

    expect($this->paid)->toBe(['ALICE']);
});

it('uses the default mode in a session that was never switched', function (): void {
    paySession()->send('hello');
    lastingLose();
    $this->names = ['ALICE'];
    paySession()->send('go');

    expect(paySession()->mode())->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
});

it('keeps the mode of a session an earlier version switched, after its next turn', function (): void {
    paySession()->usingMode('strict');
    lastingEarlier();
    paySession()->send('hello');
    lastingLose();
    $this->names = ['ALICE'];

    expect(payAsk())->toHaveCount(1)
        ->and($this->paid)->toBe([]);
});

it('keeps a switch made while a run was going on', function (string $by): void {
    paySession()->usingMode('strict');
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    if ($by === 'before the update') {
        lastingEarlier();
    }
    $this->during = fn () => paySession()->usingMode('other');
    payAnswer('decide()', [[$alice, true]]);
    lastingLose();

    expect($this->paid)->toBe(['ALICE'])
        ->and(paySession()->mode())->toBe('other');
})->with(['by this version', 'before the update']);

it('gives the application an error when only one copy of the mode can be written', function (string $away, string $counts): void {
    $stores = app(SessionStoreManager::class);
    paySession()->usingMode('strict');
    $session = $away === 'lasting' ? lastingSession(durable: new LastingStore($stores->durable(), 'fails')) : lastingSession(ephemeral: new LastingStore($stores->ephemeral(), 'fails'));

    expect(fn () => $session->usingMode('other'))->toThrow(RuntimeException::class, 'The store is away.')
        // The lasting copy is written first, and counts from then on.
        ->and(paySession()->mode())->toBe($counts)
        ->and(paySession()->usingMode('other')->mode())->toBe('other')
        ->and(paySession()->mode())->toBe('other');
})->with(['lasting' => ['lasting', 'strict'], 'short-lived' => ['short-lived', 'other']]);

it('gives the application an error when forget() stops halfway, and calling it again works', function (string $fails, ?string $counts, int $asked): void {
    $stores = app(SessionStoreManager::class);
    paySession()->usingModel('gpt-4o-mini')->usingMode('strict');
    $session = $fails === 'the mark' ? lastingSession(durable: new LastingStore($stores->durable(), 'fails')) : lastingSession(ephemeral: new LastingStore($stores->ephemeral(), 'cannot forget'));
    $before = paySession()->state();

    expect(fn () => $session->forget())->toThrow(RuntimeException::class, 'The store is away.')
        ->and($session->mode())->toBe($counts)
        ->and(paySession()->mode())->toBe($counts)
        ->and(paySession()->state())->toBe($before);

    $this->names = ['ALICE'];

    expect(paySession()->send('go')->pendingApprovals())->toHaveCount($asked)
        ->and($this->paid)->toBe($asked === 1 ? [] : ['ALICE']);

    paySession()->forget();

    expect(paySession()->mode())->toBeNull()
        ->and(paySession()->state())->toBe([]);
})->with([
    'the mark is not written' => ['the mark', 'strict', 1],
    'the state is not dropped' => ['the state', null, 0],
]);

it('keeps working with a store that does not keep the lasting copy', function (): void {
    $session = lastingSession(durable: new LastingStore(app(SessionStoreManager::class)->durable(), 'drops the lasting copy'));
    $session->usingMode('strict');
    $session->beginRun('run_1', 'strict', 'openai', 'gpt-4o');

    expect($session->mode())->toBe('strict')
        ->and(paySession()->mode())->toBe('strict');
});

it('fails the turn before anything runs when the kept mode is no longer configured', function (): void {
    paySession()->usingMode('strict');
    paySession()->send('hello');
    lastingLose();
    config()->set('prism-harness.agent.modes', ['chat' => config('prism-harness.agent.modes.chat')]);
    app()->forgetInstance(ModeRegistry::class);
    app()->forgetInstance(AgentRuntime::class);
    $this->names = ['ALICE'];

    expect(fn () => paySession()->send('go'))->toThrow(InvalidArgumentException::class, 'strict')
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1);
});

it('fails the turn before anything runs when the kept mode cannot be read', function (string $payload): void {
    paySession()->usingMode('strict');
    paySession()->send('hello');
    lastingLose();
    DB::table('harness_session_state')->where('key', paySession()->key().':mode')->update(['payload' => $payload]);
    $this->names = ['ALICE'];

    expect(fn () => paySession()->send('go'))->toThrow(RuntimeException::class, 'The stored mode of the session cannot be read.')
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1);
})->with(['another type' => ['{"mode":7}'], 'no mode' => ['[]']]);

it('keeps the mode of a named agent', function (): void {
    config()->set('prism-harness.agents.support', ['owner' => 'support', 'modes' => config('prism-harness.agent.modes'), 'default' => 'chat']);
    $session = static fn (): Session => app(PrismHarness::class)->forAgent('support')->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $session()->usingMode('strict');
    app(SessionStoreManager::class)->ephemeral()->forget($session()->key().':ephemeral');

    expect($session()->mode())->toBe('strict')
        ->and($session()->forget()->mode())->toBeNull();
});

it('keeps the modes of two sessions apart when the name of one is the name of the other followed by :mode', function (): void {
    $other = static fn (): Session => app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat:mode');
    paySession()->usingMode('strict');

    expect($other()->mode())->toBeNull();

    $other()->usingMode('other');
    expect(paySession()->mode())->toBe('strict')
        ->and($other()->mode())->toBe('other');

    $other()->forget();
    lastingLose();
    expect(paySession()->mode())->toBe('strict')
        ->and($other()->mode())->toBeNull();
});
