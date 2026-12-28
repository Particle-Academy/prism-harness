<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Contracts\HeldSessionLocks;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Enums\Durability;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Stores\DatabaseSessionStore;

/**
 * An application's own store that has one lock for all its keys, which its
 * holder cannot take twice. Such a store waits for itself until the time to
 * wait is over; this one says so at once. `$separate` gives each key a lock of
 * its own and changes nothing else.
 */
final class OneLockStore implements HeldSessionLocks
{
    /** @var list<string> the keys whose lock was refused, in order */
    public array $refused = [];

    /** @var array<string, true> */
    private array $held = [];

    private function __construct(private readonly HeldSessionLocks $inner, private readonly bool $separate) {}

    /** One such store for both halves of the state, used by the whole application. */
    public static function forTheApplication(bool $separate = false): self
    {
        $store = new self(new DatabaseSessionStore(DB::connection()), $separate);
        app()->instance(SessionStoreManager::class, new class(app(), $store) extends SessionStoreManager
        {
            public function __construct(Container $container, private readonly SessionStore $store)
            {
                parent::__construct($container, []);
            }

            #[\Override]
            public function slot(string $slot): SessionStore
            {
                return $this->store;
            }
        });

        return $store;
    }

    #[\Override]
    public function get(string $key): ?array
    {
        return $this->inner->get($key);
    }

    #[\Override]
    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        $this->inner->put($key, $payload, $ttlSeconds);
    }

    #[\Override]
    public function putIfOwned(string $sessionKey, string $token, array $payload, ?int $ttlSeconds = null): bool
    {
        return $this->inner->putIfOwned($sessionKey, $token, $payload, $ttlSeconds);
    }

    #[\Override]
    public function forget(string $key): void
    {
        $this->inner->forget($key);
    }

    #[\Override]
    public function withLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        $lock = $this->take($key, $waitSeconds);
        try {
            return $this->inner->withLock($key, $callback, $ttlSeconds, $waitSeconds);
        } finally {
            unset($this->held[$lock]);
        }
    }

    #[\Override]
    public function withFencedLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        $lock = $this->take($key, $waitSeconds);
        try {
            return $this->inner->withFencedLock($key, $callback, $ttlSeconds, $waitSeconds);
        } finally {
            unset($this->held[$lock]);
        }
    }

    #[\Override]
    public function acquireFencedLock(string $key, int $ttlSeconds, int $waitSeconds): string
    {
        $lock = $this->take($key, $waitSeconds);
        try {
            return $this->inner->acquireFencedLock($key, $ttlSeconds, $waitSeconds);
        } catch (\Throwable $e) {
            unset($this->held[$lock]);

            throw $e;
        }
    }

    #[\Override]
    public function releaseFencedLock(string $key, string $token): void
    {
        $this->inner->releaseFencedLock($key, $token);
        unset($this->held[$this->lockOf($key)]);
    }

    #[\Override]
    public function durability(): Durability
    {
        return $this->inner->durability();
    }

    private function take(string $key, int $waitSeconds): string
    {
        $lock = $this->lockOf($key);
        if (isset($this->held[$lock])) {
            $this->refused[] = $key;

            throw SessionLocked::forKey($key, $waitSeconds);
        }
        $this->held[$lock] = true;

        return $lock;
    }

    private function lockOf(string $key): string
    {
        return $this->separate ? 'lock of '.$key : 'the one lock';
    }
}
