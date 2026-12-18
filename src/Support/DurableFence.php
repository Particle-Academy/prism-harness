<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;

/**
 * Where a run's durable writes are fenced by its session lease.
 *
 * A write made on a run's behalf (its held tools, its run tree, its child
 * binding, its tasks, a refund to a shared budget) is made only while the run
 * still holds its session lease, checked as the thread rows are
 * ({@see RunLeases}). A write with no lease is the host's own, and is not
 * fenced.
 *
 * The lease is checked inside a transaction on the thread tables'
 * connection, before and after `$write`, with the lease row locked until it
 * commits. A store writing on that connection is inside the transaction, so
 * a refused write leaves nothing behind. A store on any other backend (Redis,
 * or a database on another connection) is not: when the lease expires by
 * time while `$write` runs, the write can land and the run still gets
 * SessionLockLost. A takeover is ordered after the write either way, as
 * taking the session blocks on the locked lease row. A fenced write never
 * extends the lease.
 *
 * @internal Resolved from the container at every fenced write. Replacing this
 * binding removes stale-run protection.
 */
class DurableFence
{
    /**
     * Run `$write` for the run holding `$lease`; with no lease, unfenced.
     *
     * @template T
     *
     * @param  array{key: string, token: string}|null  $lease  the run lease of the session writing
     * @param  string  $storeKey  the stored key `$write` changes
     * @param  Closure(): T  $write
     * @return T
     */
    public function write(?array $lease, string $storeKey, Closure $write): mixed
    {
        if ($lease === null) {
            return $write();
        }
        $this->beforeTransaction($lease, $storeKey);

        // As the thread rows are: checked inside the write's own transaction
        // on the lease's database, at its start and again just before it
        // commits. The check holds the lease row until the commit, so a worker
        // taking the session waits for the write rather than landing inside
        // it; a lapsed or taken lease refuses it, and nothing is written.
        return DB::connection((new Thread)->getConnectionName())->transaction(static function () use ($lease, $write): mixed {
            RunLeases::assertHeld($lease);
            $result = $write();
            RunLeases::assertHeld($lease);

            return $result;
        });
    }

    /**
     * After the caller decided to write, before the write's transaction opens.
     *
     * @param  array{key: string, token: string}  $lease
     */
    protected function beforeTransaction(array $lease, string $storeKey): void {}
}
