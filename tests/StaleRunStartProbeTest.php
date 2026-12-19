<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\DurableFence;
use Prism\Harness\Support\RunLeases;

require_once __DIR__.'/Support/PendingFixtures.php';

// A run that loses its session between taking its lease and writing its run
// state writes nothing: neither its run-tree membership nor the run slot,
// whether the lease lapsed or another worker took the session and began a
// run of its own.

final class StartLossFence extends DurableFence
{
    /** @var (Closure(array{key: string, token: string}): void)|null */
    public ?Closure $lose = null;

    public bool $checking = true;

    #[Override]
    public function write(?array $lease, string $storeKey, Closure $write): mixed
    {
        if ($lease !== null && $this->lose !== null && str_ends_with($storeKey, ':run-trees')) {
            $lose = $this->lose;
            $this->lose = null;
            $lose($lease);
        }

        return $this->checking ? parent::write($lease, $storeKey, $write) : $write();
    }
}

function startLoss(bool $checking = true): StartLossFence
{
    $fence = new StartLossFence;
    $fence->checking = $checking;
    app()->instance(DurableFence::class, $fence);

    return $fence;
}

/** The session's lease and its store lock both lapse, and no one takes them. */
function lapseSession(): Closure
{
    return static function (array $lease): void {
        DB::table('harness_run_leases')->update(['lease_until' => RunLeases::nowMs() - 1]);
        DB::table('harness_session_state')->where('key', 'lock:'.$lease['key'])->update(['expires_at' => '2000-01-01 00:00:00']);
    };
}

/** Another worker takes the session and begins run_b, as its own run would. */
function retakeWithRunB(): Closure
{
    return static function (array $lease): void {
        $key = $lease['key'];
        RunLeases::take($key, 'worker-b', RunLeases::nowMs() + 600_000);
        $lock = DB::table('harness_session_state')->where('key', 'lock:'.$key)->first();
        $payload = json_decode((string) $lock->payload, true);
        $payload['owner'] = 'worker-b';
        DB::table('harness_session_state')->where('key', 'lock:'.$key)
            ->update(['payload' => json_encode($payload), 'expires_at' => '2999-01-01 00:00:00']);
        $state = DB::table('harness_session_state')->where('key', $key.':ephemeral')->value('payload');
        $state = is_string($state) ? json_decode($state, true) : [];
        $state['run'] = ['id' => 'run_b', 'status' => 'running'];
        DB::table('harness_session_state')->updateOrInsert(['key' => $key.':ephemeral'], ['payload' => json_encode($state)]);
    };
}

/** @return array{run: mixed, trees: ?string, rows: int} */
function startSnapshot(Session $session): array
{
    $state = DB::table('harness_session_state')->where('key', $session->key().':ephemeral')->value('payload');

    return [
        'run' => is_string($state) ? (json_decode($state, true)['run'] ?? null) : null,
        'trees' => DB::table('harness_session_state')->where('key', $session->key().':run-trees')->value('payload'),
        'rows' => (int) DB::table('harness_thread_messages')->count(),
    ];
}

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

it('starts nothing for a run that lost its session before its run state was written', function (string $how, bool $checking): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'never asked'))->install();
    $session = fallbackSession('openai', 'gpt-a', [], ['tick'], 'stale-start');
    $fence = startLoss($checking);
    $after = null;
    $lose = $how === 'lapsed' ? lapseSession() : retakeWithRunB();
    $fence->lose = function (array $lease) use ($lose, $session, &$after): void {
        $lose($lease);
        $after = startSnapshot($session);
    };

    $thrown = null;
    try {
        $session->send('go');
    } catch (Throwable $failure) {
        $thrown = $failure;
    }

    $now = startSnapshot($session);
    if (! $checking) {
        // The membership write was let through on purpose: only the run slot,
        // fenced by the store lock alone, is under test.
        unset($now['trees'], $after['trees']);
    }
    expect($after)->not->toBeNull()
        ->and($thrown)->toBeInstanceOf(SessionLockLost::class)
        ->and($now)->toBe($after)
        ->and(pwire()->models())->toBe([]);
    if ($how === 'retaken') {
        expect(startSnapshot($session)['run'])->toBe(['id' => 'run_b', 'status' => 'running'])
            ->and(DB::table('harness_run_leases')->value('token'))->toBe('worker-b');
    }
})->with(['lapsed', 'retaken'])->with(['fenced' => true, 'run slot alone' => false]);

it('checks a child lease\'s own expiry again once its ancestors\' locks are held, in the write\'s transaction', function (): void {
    $parent = ['key' => 'session:parent', 'token' => 'p'];
    $child = ['key' => 'session:child', 'token' => 'c'];
    RunLeases::take($parent['key'], 'p', RunLeases::nowMs() + 600_000);
    RunLeases::take($child['key'], 'c', RunLeases::nowMs() + 60_000);
    RunLeases::nest($child, $parent);
    // The child's own row is checked first; while it waits on its parent's
    // lock, the clock passes the child's expiry.
    $waited = false;
    DB::listen(function ($query) use (&$waited): void {
        if (! $waited && str_contains($query->sql, 'harness_run_leases') && in_array(hash('sha256', 'session:child'), $query->bindings, true)) {
            $waited = true;
            Carbon::setTestNow(Carbon::now()->addSeconds(61));
        }
    });

    $thrown = null;
    try {
        app(DurableFence::class)->write($child, 'session:child:probe', static function (): void {
            DB::table('harness_session_state')->insert(['key' => 'session:child:probe', 'payload' => '{"written":true}']);
        });
    } catch (SessionLockLost $lost) {
        $thrown = $lost;
    }

    expect($waited)->toBeTrue()
        ->and($thrown)->toBeInstanceOf(SessionLockLost::class)
        ->and(DB::table('harness_session_state')->where('key', 'session:child:probe')->exists())->toBeFalse();
});

it('checks every nested lease\'s expiry only after it holds all their locks, its own included', function (): void {
    $parent = ['key' => 'session:parent', 'token' => 'p'];
    $child = ['key' => 'session:child', 'token' => 'c'];
    RunLeases::take($parent['key'], 'p', RunLeases::nowMs() + 600_000);
    RunLeases::take($child['key'], 'c', RunLeases::nowMs() + 60_000);
    RunLeases::nest($child, $parent);
    $waited = false;
    DB::listen(function ($query) use (&$waited): void {
        if (! $waited && str_contains($query->sql, 'harness_run_leases') && in_array(hash('sha256', 'session:child'), $query->bindings, true)) {
            $waited = true;
            Carbon::setTestNow(Carbon::now()->addSeconds(61));
        }
    });

    // One check, as a write's opening check: the child's lapse while it
    // waited on its parent's lock is seen, not missed until a later check.
    expect(fn () => DB::transaction(fn () => RunLeases::assertHeld($child)))->toThrow(SessionLockLost::class)
        ->and($waited)->toBeTrue();
});
