<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;

/**
 * Where a run's durable writes are fenced by its session lease.
 *
 * A write made on a run's behalf (its held tools, its run tree, its child
 * binding, its tasks, a refund to a shared budget) is made only while the run
 * still holds its session lease, checked as the thread rows are
 * ({@see RunLeases}). A write with no lease is the host's own, and is not
 * fenced.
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

        return $write();
    }

    /**
     * After the caller decided to write, before the write's transaction opens.
     *
     * @param  array{key: string, token: string}  $lease
     */
    protected function beforeTransaction(array $lease, string $storeKey): void {}
}
