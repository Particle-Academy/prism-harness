<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Models\Thread;

/**
 * The run lease of a fenced session lock, on the thread tables' database
 * (G-472, W2b). Taking the lock records its token; every row the runtime
 * writes is checked against it INSIDE the write's own transaction, by a
 * conditional update of the lease row:
 *
 *  - the update matches only while this token holds the lease and its
 *    deadline has not passed, so a lapsed or taken lease refuses the write
 *    and the transaction rolls back, writing nothing;
 *  - the update locks the lease row until the write commits, so a worker
 *    taking the session (which rewrites that row) waits for the write to
 *    finish, and never lands between the check and the write.
 *
 * The write checks at its start and again just before it commits.
 *
 * @internal
 */
final class RunLeases
{
    /** @var array<string, true> connections known to have the table (cached positively only) */
    private static array $present = [];

    /**
     * Record `$token` as the lease of `$sessionKey` until `$untilMs`
     * (epoch milliseconds), replacing any earlier holder's.
     */
    public static function take(string $sessionKey, string $token, int $untilMs): void
    {
        $connection = self::connection();
        $connection->transaction(function () use ($connection, $sessionKey, $token, $untilMs): void {
            $updated = $connection->table('harness_run_leases')->where('session_hash', self::hash($sessionKey))
                ->update(['token' => $token, 'lease_until' => $untilMs, 'checks' => 0]);
            if ($updated === 0 && ! $connection->table('harness_run_leases')->where('session_hash', self::hash($sessionKey))->exists()) {
                $connection->table('harness_run_leases')->insert(['session_hash' => self::hash($sessionKey), 'token' => $token, 'lease_until' => $untilMs, 'checks' => 0]);
            }
        });
    }

    /** The token holding `$sessionKey`'s lease row now, expired or not; null when there is none. */
    public static function current(string $sessionKey): ?string
    {
        $token = self::connection()->table('harness_run_leases')->where('session_hash', self::hash($sessionKey))->value('token');

        return is_string($token) ? $token : null;
    }

    /**
     * Record `$token` as the lease of `$sessionKey` until `$untilMs`, only
     * while the lease row is still the one read earlier (`$expected`, or no
     * row at all when null): a writer that stalled after reading it never
     * replaces a lease another holder took since. False: nothing written.
     */
    public static function takeFrom(string $sessionKey, ?string $expected, string $token, int $untilMs): bool
    {
        $leases = self::connection()->table('harness_run_leases');
        if ($expected === null) {
            return $leases->insertOrIgnore(['session_hash' => self::hash($sessionKey), 'token' => $token, 'lease_until' => $untilMs, 'checks' => 0]) === 1;
        }

        return $leases->where('session_hash', self::hash($sessionKey))->where('token', $expected)
            ->update(['token' => $token, 'lease_until' => $untilMs, 'checks' => 0]) === 1;
    }

    /**
     * Whether `$lease` still holds its session's lease, unexpired: the check
     * before a run's next provider request, which writes nothing.
     *
     * @param  array{key: string, token: string}  $lease
     */
    public static function held(array $lease): bool
    {
        return self::connection()->table('harness_run_leases')
            ->where('session_hash', self::hash($lease['key']))
            ->where('token', $lease['token'])
            ->where('lease_until', '>', self::nowMs())
            ->exists();
    }

    /** Release `$sessionKey`'s lease, only while `$token` still holds it. */
    public static function release(string $sessionKey, string $token): void
    {
        self::connection()->table('harness_run_leases')->where('session_hash', self::hash($sessionKey))->where('token', $token)->delete();
    }

    /**
     * Inside a write's transaction: refuse it unless `$lease` still holds
     * its session's lease. Locks the lease row until the transaction ends.
     *
     * @param  array{key: string, token: string}  $lease
     *
     * @throws SessionLockLost
     */
    public static function assertHeld(array $lease): void
    {
        $held = self::connection()->table('harness_run_leases')
            ->where('session_hash', self::hash($lease['key']))
            ->where('token', $lease['token'])
            ->where('lease_until', '>', self::nowMs())
            ->increment('checks');
        if ($held !== 1) {
            throw SessionLockLost::afterRejectedWrite($lease['key']);
        }
    }

    /** The lease row's key: sha256 of the session key, hex (fixed width, byte-exact). */
    private static function hash(string $sessionKey): string
    {
        return hash('sha256', $sessionKey);
    }

    /** Milliseconds since the epoch, on this process's clock. */
    public static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * The thread tables' connection, refused when the lease table is missing
     * (RunNotPermitted, code `schema_not_migrated`): a fenced run without it
     * could not fence its writes.
     */
    private static function connection(): ConnectionInterface
    {
        $name = (new Thread)->getConnectionName();
        $connection = DB::connection($name);
        $key = $connection->getName() ?? '';
        if (! isset(self::$present[$key])) {
            if (! $connection->getSchemaBuilder()->hasTable('harness_run_leases')) {
                throw RunNotPermitted::leasesNotMigrated();
            }
            self::$present[$key] = true;
        }

        return $connection;
    }

    /** @internal For tests that drop and recreate the schema. */
    public static function forgetSchema(): void
    {
        self::$present = [];
    }
}
