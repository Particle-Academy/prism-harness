<?php

declare(strict_types=1);

namespace Prism\Harness\Contracts;

/**
 * A store whose fenced lock its holder can extend while it still holds it.
 *
 * A run renews its session lease at each model step and tool call, and the
 * store's lock with it, so a turn of many short steps outlasts one lock TTL
 * while a single stalled call still loses the session. A store without this
 * keeps its lock for the TTL it was taken with, and the run's lease is then
 * not renewed either.
 */
interface RenewsFencedLock
{
    /**
     * Extend the lock on `$key` to `$ttlSeconds` from now, only while `$token`
     * holds it and it has not expired. False, and nothing changed, otherwise:
     * a lapsed or retaken lock is never brought back.
     */
    public function renewFencedLock(string $key, string $token, int $ttlSeconds): bool;
}
