<?php

declare(strict_types=1);

namespace Prism\Harness\Sessions;

use Closure;
use Prism\Harness\Contracts\FencedSessionStore;
use Prism\Harness\Contracts\HeldSessionLocks;
use Prism\Harness\Contracts\MergesOwnedState;
use Prism\Harness\Contracts\ReadsCurrentState;
use Prism\Harness\Contracts\RenewsFencedLock;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Enums\Durability;

/** Records logical resources before their first write; reads never allocate an index entry. */
final readonly class IndexedSessionStore implements HeldSessionLocks, MergesOwnedState, ReadsCurrentState, RenewsFencedLock
{
    public function __construct(
        private SessionStore $inner,
        private DatabaseAddressIndex $index,
        private SessionAddress $address,
        private string $slot,
        private string $kind = 'state',
    ) {}

    /**
     * The store this one wraps. For records that belong to no address, such
     * as the run reaper's index (G-391.5): written through the wrapper, they
     * would be counted as this address's resources.
     */
    public function inner(): SessionStore
    {
        return $this->inner;
    }

    public function forTasks(): self
    {
        return new self($this->inner, $this->index, $this->address, $this->slot, 'tasks');
    }

    public function get(string $key): ?array
    {
        return $this->inner->get($key);
    }

    /** As the wrapped store reads it, with `get()` where that one has no such read. */
    public function current(string $key): ?array
    {
        return $this->inner instanceof ReadsCurrentState ? $this->inner->current($key) : $this->inner->get($key);
    }

    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        $this->index->resource($this->address, $this->slot, $this->kind, $key);
        $this->inner->put($key, $payload, $ttlSeconds);
    }

    public function forget(string $key): void
    {
        $this->inner->forget($key);
    }

    public function withLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        $this->index->resource($this->address, $this->slot, 'lock', $key);

        return $this->inner->withLock($key, $callback, $ttlSeconds, $waitSeconds);
    }

    public function durability(): Durability
    {
        return $this->inner->durability();
    }

    public function withFencedLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        if (! $this->inner instanceof FencedSessionStore) {
            throw new \LogicException('Agent runs require the ephemeral store to implement FencedSessionStore.');
        }

        return $this->inner->withFencedLock($key, function (Closure $owned, string $token) use ($key, $callback): mixed {
            $this->index->resource($this->address, $this->slot, 'lock', $key);

            return $callback($owned, $token);
        }, $ttlSeconds, $waitSeconds);
    }

    public function acquireFencedLock(string $key, int $ttlSeconds, int $waitSeconds): string
    {
        $token = $this->heldLocks()->acquireFencedLock($key, $ttlSeconds, $waitSeconds);
        try {
            $this->index->resource($this->address, $this->slot, 'lock', $key);
        } catch (\Throwable $failure) {
            $this->heldLocks()->releaseFencedLock($key, $token);

            throw $failure;
        }

        return $token;
    }

    public function releaseFencedLock(string $key, string $token): void
    {
        $this->heldLocks()->releaseFencedLock($key, $token);
    }

    /** False when the wrapped store cannot renew: its lock keeps the TTL it was taken with. */
    public function renewFencedLock(string $key, string $token, int $ttlSeconds): bool
    {
        return $this->inner instanceof RenewsFencedLock && $this->inner->renewFencedLock($key, $token, $ttlSeconds);
    }

    /** Whether the wrapped store can extend a lock its holder still holds. */
    public function supportsLockRenewal(): bool
    {
        return $this->inner instanceof RenewsFencedLock;
    }

    /** Whether the wrapped store can hold a lock outside a callback. */
    public function supportsHeldLocks(): bool
    {
        return $this->inner instanceof HeldSessionLocks;
    }

    private function heldLocks(): HeldSessionLocks
    {
        if (! $this->inner instanceof HeldSessionLocks) {
            throw new \LogicException('Streaming agent runs require the ephemeral store to implement HeldSessionLocks.');
        }

        return $this->inner;
    }

    public function putIfOwned(string $sessionKey, string $token, array $payload, ?int $ttlSeconds = null): bool
    {
        if (! $this->inner instanceof FencedSessionStore) {
            throw new \LogicException('Agent runs require the ephemeral store to implement FencedSessionStore.');
        }
        if (! $this->inner->putIfOwned($sessionKey, $token, $payload, $ttlSeconds)) {
            return false;
        }
        // A rejected fence must not mutate even the resource index.
        $this->index->resource($this->address, $this->slot, $this->kind, $sessionKey.':ephemeral');

        return true;
    }

    /**
     * The inner store's merge (G-472, W2a); an inner store without one is
     * written by a fresh read and `putIfOwned()`.
     */
    public function mergeIfOwned(string $sessionKey, string $token, Closure $change, ?int $ttlSeconds = null): ?array
    {
        if ($this->inner instanceof MergesOwnedState) {
            $state = $this->inner->mergeIfOwned($sessionKey, $token, $change, $ttlSeconds);
            if ($state !== null) {
                $this->index->resource($this->address, $this->slot, $this->kind, $sessionKey.':ephemeral');
            }

            return $state;
        }
        $state = $change($this->inner->get($sessionKey.':ephemeral'));

        return $this->putIfOwned($sessionKey, $token, $state, $ttlSeconds) ? $state : null;
    }
}
