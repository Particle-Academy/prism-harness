<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;

require_once __DIR__.'/Support/PendingFixtures.php';

// The ephemeral state a run writes as it ends is built from the state AS
// STORED at the write, never from a copy read before it: a run slot that was
// dropped meanwhile stays dropped, and only the end of the run is recorded.
// forget() works at once, also while a run holds the session.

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

it('records its end, and brings back nothing else, when the state was dropped while the run was ending', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'hello'))->install();
    $session = pendingSession();
    $drop = app(DropBeforeRunEnds::class);
    $drop->ephemeralKey = $session->key().':ephemeral';
    $drop->armed = true;

    $session->send('hi');

    $stored = json_decode((string) DB::table('harness_session_state')->where('key', $drop->ephemeralKey)->value('payload'), true);
    expect($drop->fired)->toBeTrue()
        ->and($stored['run']['status'] ?? null)->toBe('completed')
        ->and(pendingSession()->provider())->toBeNull()
        ->and(pendingSession()->model())->toBeNull()
        ->and(pendingSession()->maxSteps())->toBeNull();
});

it('forgets at once while a run holds the session', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'hello'))->install();
    $session = pendingSession();
    $session->usingModel('gpt-a');
    $session->send('hi');
    $key = $session->key().':ephemeral';
    expect(DB::table('harness_session_state')->where('key', $key)->exists())->toBeTrue();

    pendingSession()->fencedLock(function (): void {
        pendingSession()->forget();
    });

    expect(DB::table('harness_session_state')->where('key', $key)->exists())->toBeFalse()
        ->and(pendingSession()->model())->toBeNull()
        ->and(pendingSession()->run())->toBeNull();
});

it('drops the ephemeral half when no run holds the session', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'hello'))->install();
    $session = pendingSession();
    $session->send('hi');

    $session->forget();

    expect($session->run())->toBeNull()
        ->and(DB::table('harness_session_state')->where('key', $session->key().':ephemeral')->exists())->toBeFalse();
});
