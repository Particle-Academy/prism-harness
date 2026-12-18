<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Support\RunLeases;

// G-472 W2b, across two real connections: two workers on ONE database (a
// named shared in-memory SQLite database, two PDO connections). A worker's
// lease check is a write inside its own transaction, so a second worker that
// takes the session cannot change the lease while that write is open: it
// waits (SQLite refuses at once: "table is locked"; MySQL and PostgreSQL
// block), and the first worker's rows land before anything the second one
// writes. Once it has taken the lease, the first worker's next write is
// refused.

beforeEach(function (): void {
    $database = 'file:g472lease'.bin2hex(random_bytes(4)).'?mode=memory&cache=shared';
    foreach (['worker_a', 'worker_b'] as $name) {
        config()->set("database.connections.{$name}", ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true]);
    }
    // Held open for the whole test: the shared database lives while one
    // connection to it does.
    DB::connection('worker_a')->getPdo();
    DB::connection('worker_b')->getPdo();
    Artisan::call('migrate', ['--database' => 'worker_a', '--path' => dirname(__DIR__).'/database/migrations', '--realpath' => true]);
    $this->defaultConnection = config('database.default');
    RunLeases::forgetSchema();
});

afterEach(function (): void {
    config()->set('database.default', $this->defaultConnection);
    RunLeases::forgetSchema();
    DB::purge('worker_a');
    DB::purge('worker_b');
});

/** Run `$work` as the worker on `$connection` (the thread tables' connection is the default one). */
function asWorker(string $connection, Closure $work): mixed
{
    $previous = config('database.default');
    config()->set('database.default', $connection);
    try {
        return $work();
    } finally {
        config()->set('database.default', $previous);
    }
}

it('makes a worker taking the session wait for an open fenced write, then refuses the first worker\'s next write', function (): void {
    $key = 'session:two-workers';
    $until = RunLeases::nowMs() + 60_000;
    asWorker('worker_a', fn () => RunLeases::take($key, 'token-a', $until));

    $a = DB::connection('worker_a');
    $a->beginTransaction();
    // Worker A's write: its lease check, then its row.
    asWorker('worker_a', fn () => RunLeases::assertHeld(['key' => $key, 'token' => 'token-a']));
    $a->table('harness_threads')->insert(['scope' => 'a-row', 'created_at' => now(), 'updated_at' => now()]);

    // Worker B takes the session while A's write is open: it cannot.
    $taken = null;
    try {
        asWorker('worker_b', fn () => RunLeases::take($key, 'token-b', $until));
        $taken = 'taken';
    } catch (QueryException $waiting) {
        $taken = str_contains($waiting->getMessage(), 'locked') ? 'waits' : $waiting->getMessage();
    }
    expect($taken)->toBe('waits');
    $a->commit();

    // After A's write committed, B takes the session and writes after it.
    asWorker('worker_b', fn () => RunLeases::take($key, 'token-b', $until));
    DB::connection('worker_b')->table('harness_threads')->insert(['scope' => 'b-row', 'created_at' => now(), 'updated_at' => now()]);
    expect(DB::connection('worker_b')->table('harness_threads')->orderBy('id')->pluck('scope')->all())->toBe(['a-row', 'b-row']);

    // A's next write is refused, and rolls back with its row.
    $refused = null;
    $a->beginTransaction();
    try {
        $a->table('harness_threads')->insert(['scope' => 'a-late', 'created_at' => now(), 'updated_at' => now()]);
        asWorker('worker_a', fn () => RunLeases::assertHeld(['key' => $key, 'token' => 'token-a']));
        $a->commit();
    } catch (SessionLockLost) {
        $a->rollBack();
        $refused = 'lock_lost';
    }
    expect($refused)->toBe('lock_lost')
        ->and(DB::connection('worker_b')->table('harness_threads')->orderBy('id')->pluck('scope')->all())->toBe(['a-row', 'b-row']);
});

it('refuses a write once the lease deadline passed, with no other worker involved', function (): void {
    $key = 'session:lapsed';
    asWorker('worker_a', fn () => RunLeases::take($key, 'token-a', RunLeases::nowMs() - 1));
    $refused = null;
    try {
        asWorker('worker_a', fn () => RunLeases::assertHeld(['key' => $key, 'token' => 'token-a']));
    } catch (SessionLockLost) {
        $refused = 'lock_lost';
    }
    expect($refused)->toBe('lock_lost');
});
