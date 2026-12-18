<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;

require_once __DIR__.'/Support/PendingFixtures.php';

// The ephemeral state a run writes as it ends is built from the state AS
// STORED at the write, never from a copy read before it: a run slot that was
// dropped meanwhile stays dropped. And forget() takes the session lock, so it
// never lands between a run's own writes.

final class DropBeforeRunEnds
{
    public bool $armed = false;

    public bool $fired = false;

    public string $ephemeralKey = '';

    public static bool $listening = false;
}

beforeEach(function (): void {
    app()->instance(FallbackWire::class, new FallbackWire);
    app()->instance(FallbackTimer::class, new FakeTimer);
    app()->instance(PendingProbe::class, new PendingProbe);
    app()->instance(DropBeforeRunEnds::class, new DropBeforeRunEnds);
    app(LimitWindows::class)->flush();
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
    if (! DropBeforeRunEnds::$listening) {
        DropBeforeRunEnds::$listening = true;
        // As the run takes its cancel lock to end: after it read its run,
        // before it writes the end. The stored state is dropped there.
        DB::connection()->beforeExecuting(static function (string $query, array $bindings): void {
            $drop = app(DropBeforeRunEnds::class);
            if (! $drop->armed || ! preg_match('/^\s*insert\b/i', $query)) {
                return;
            }
            foreach ($bindings as $binding) {
                if (is_string($binding) && str_starts_with($binding, 'lock:') && str_ends_with($binding, ':cancel-lock')) {
                    $drop->armed = false;
                    $drop->fired = true;
                    DB::table('harness_session_state')->where('key', $drop->ephemeralKey)->delete();

                    return;
                }
            }
        });
    }
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('never brings back a run slot dropped while the run was ending', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'hello'))->install();
    $session = pendingSession();
    $drop = app(DropBeforeRunEnds::class);
    $drop->ephemeralKey = $session->key().':ephemeral';
    $drop->armed = true;

    $session->send('hi');

    $stored = json_decode((string) DB::table('harness_session_state')->where('key', $drop->ephemeralKey)->value('payload'), true);
    expect($drop->fired)->toBeTrue()
        ->and(is_array($stored) ? ($stored['run'] ?? null) : null)->toBeNull();
});

it('refuses forget() while a run holds the session, dropping nothing', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'hello'))->install();
    $session = pendingSession();
    $session->send('hi');
    $key = $session->key().':ephemeral';
    $before = DB::table('harness_session_state')->where('key', $key)->value('payload');

    $refused = pendingSession()->fencedLock(function (): ?string {
        try {
            pendingSession()->forget(waitSeconds: 0);

            return null;
        } catch (SessionLocked) {
            return 'session_locked';
        }
    });

    expect($refused)->toBe('session_locked')
        ->and(DB::table('harness_session_state')->where('key', $key)->value('payload'))->toBe($before);
});

it('drops the ephemeral half when no run holds the session', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'hello'))->install();
    $session = pendingSession();
    $session->send('hi');

    $session->forget();

    expect($session->run())->toBeNull()
        ->and(DB::table('harness_session_state')->where('key', $session->key().':ephemeral')->exists())->toBeFalse();
});
