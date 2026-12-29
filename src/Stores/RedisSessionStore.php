<?php

declare(strict_types=1);

namespace Prism\Harness\Stores;

use Closure;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Str;
use Prism\Harness\Contracts\HeldSessionLocks;
use Prism\Harness\Contracts\MergesOwnedState;
use Prism\Harness\Contracts\RenewsFencedLock;
use Prism\Harness\Enums\Durability;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;

/**
 * Session state in Redis.
 *
 * Reports itself Volatile unless the application asserts otherwise. Redis can
 * absolutely be durable — with AOF or RDB it is — but the `redis` connection in
 * a typical Laravel app is a cache that something is entitled to flush. The
 * package cannot tell the two apart from inside, and the cost of assuming wrong
 * is a dropped tool approval, so the safe answer is the default and the
 * operator opts out of it.
 */
class RedisSessionStore implements HeldSessionLocks, MergesOwnedState, RenewsFencedLock
{
    public function __construct(
        protected readonly RedisFactory $redis,
        protected readonly string $connection = 'default',
        protected readonly string $prefix = 'harness:',
        protected readonly bool $durable = false,
    ) {}

    #[\Override]
    public function get(string $key): ?array
    {
        $raw = $this->connection()->get($this->prefix.$key);

        if (! is_string($raw)) {
            return null;
        }

        $decoded = json_decode($raw, true);

        // The lasting copy of a mode that is there and cannot be read is never
        // taken for none: the session would go back to its default mode.
        return is_array($decoded) ? $decoded : (str_ends_with($key, ':mode') ? [] : null);
    }

    #[\Override]
    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        $encoded = json_encode($payload);

        if ($ttlSeconds === null) {
            $this->connection()->set($this->prefix.$key, $encoded);

            return;
        }

        $this->connection()->setex($this->prefix.$key, $ttlSeconds, $encoded);
    }

    #[\Override]
    public function forget(string $key): void
    {
        $this->connection()->del($this->prefix.$key);
    }

    #[\Override]
    public function withLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        $lockKey = $this->prefix.'lock:'.$key;

        // A random owner token, checked on release: without it a slow worker
        // whose lock had already expired would delete the lock a *different*
        // worker now holds.
        $token = (string) Str::uuid();

        $deadline = microtime(true) + $waitSeconds;

        while (! $this->acquire($lockKey, $token, $ttlSeconds)) {
            if (microtime(true) >= $deadline) {
                throw SessionLocked::forKey($key, $waitSeconds);
            }

            usleep(100_000);
        }

        try {
            return $callback();
        } finally {
            $this->release($lockKey, $token);
        }
    }

    #[\Override]
    public function withFencedLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        $token = $this->acquireFencedLock($key, $ttlSeconds, $waitSeconds);
        $owned = fn () => $this->assertOwned($key, $token);
        try {
            return $callback($owned, $token);
        } finally {
            $this->releaseFencedLock($key, $token);
        }
    }

    #[\Override]
    public function acquireFencedLock(string $key, int $ttlSeconds, int $waitSeconds): string
    {
        $this->assertPositiveLease($ttlSeconds);
        $lockKey = $this->prefix.'lock:'.$key;
        $token = (string) Str::uuid();
        $deadline = microtime(true) + $waitSeconds;
        while (! $this->acquire($lockKey, $token, $ttlSeconds)) {
            if (microtime(true) >= $deadline) {
                throw SessionLocked::forKey($key, $waitSeconds);
            }
            usleep(100_000);
        }
        try {
            $this->assertOwned($key, $token);
        } catch (\Throwable $lost) {
            $this->releaseFencedLock($key, $token);

            throw $lost;
        }

        return $token;
    }

    #[\Override]
    public function releaseFencedLock(string $key, string $token): void
    {
        $this->release($this->prefix.'lock:'.$key, $token);
    }

    #[\Override]
    public function renewFencedLock(string $key, string $token, int $ttlSeconds): bool
    {
        $this->assertPositiveLease($ttlSeconds);

        // Compare-and-expire in one script, under Redis's own clock: an
        // expired key is already gone, so a lapsed lock is never brought back.
        return (int) $this->connection()->eval(
            'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("expire", KEYS[1], ARGV[2]) else return 0 end',
            1,
            $this->prefix.'lock:'.$key,
            $token,
            (string) $ttlSeconds,
        ) === 1;
    }

    private function assertOwned(string $key, string $token): void
    {
        // GET uses Redis's own expiration clock, as does the write script.
        if ($this->connection()->get($this->prefix.'lock:'.$key) !== $token) {
            throw SessionLockLost::forKey($key);
        }
    }

    #[\Override]
    public function putIfOwned(string $sessionKey, string $token, array $payload, ?int $ttlSeconds = null): bool
    {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

        // Expired Redis keys disappear on GET under Redis's own clock. Neither
        // checking the owner nor setting state is a separate client operation.
        return (int) $this->connection()->eval(
            'if redis.call("get", KEYS[1]) ~= ARGV[1] then return 0 end '
            .'if ARGV[3] == "" then redis.call("set", KEYS[2], ARGV[2]) '
            .'else redis.call("setex", KEYS[2], ARGV[3], ARGV[2]) end return 1',
            2,
            $this->prefix.'lock:'.$sessionKey,
            $this->prefix.$sessionKey.':ephemeral',
            $token,
            $encoded,
            $ttlSeconds === null ? '' : (string) $ttlSeconds,
        ) === 1;
    }

    /** The compare-and-set {@see self::mergeIfOwned()} runs: owner, then the state as read, then the write. */
    private const MERGE_SCRIPT = 'if redis.call("get", KEYS[1]) ~= ARGV[1] then return 0 end '
        .'local current = redis.call("get", KEYS[2]) '
        .'if ARGV[2] == "1" then if current ~= ARGV[3] then return -1 end elseif current then return -1 end '
        .'if ARGV[5] == "" then redis.call("set", KEYS[2], ARGV[4]) '
        .'else redis.call("setex", KEYS[2], ARGV[5], ARGV[4]) end return 1';

    /** Compare-and-set attempts before a write that keeps losing is given up. */
    private const MERGE_ATTEMPTS = 16;

    /**
     * The change applied to the state as stored (G-472, W2a), by one script
     * that checks the owner and that the state is still the one read, and
     * writes only then; a state another worker changed in between is read
     * again and the change applied to it. Redis's own clock decides expiry.
     */
    #[\Override]
    public function mergeIfOwned(string $sessionKey, string $token, Closure $change, ?int $ttlSeconds = null): ?array
    {
        $stateKey = $this->prefix.$sessionKey.':ephemeral';
        for ($attempt = 0; $attempt < self::MERGE_ATTEMPTS; $attempt++) {
            $raw = $this->connection()->get($stateKey);
            $current = is_string($raw) ? json_decode($raw, true) : null;
            $state = $change(is_array($current) ? $current : null);
            $result = (int) $this->connection()->eval(
                self::MERGE_SCRIPT,
                2,
                $this->prefix.'lock:'.$sessionKey,
                $stateKey,
                $token,
                is_string($raw) ? '1' : '0',
                is_string($raw) ? $raw : '',
                json_encode($state, JSON_THROW_ON_ERROR),
                $ttlSeconds === null ? '' : (string) $ttlSeconds,
            );
            if ($result === 1) {
                return $state;
            }
            if ($result === 0) {
                return null;
            }
        }

        throw new \RuntimeException('The session state kept changing under a fenced write; it was not written.');
    }

    private function assertPositiveLease(int $ttlSeconds): void
    {
        if ($ttlSeconds <= 0) {
            throw new \InvalidArgumentException('A fenced lease must have a positive duration.');
        }
    }

    #[\Override]
    public function durability(): Durability
    {
        return $this->durable ? Durability::Durable : Durability::Volatile;
    }

    protected function acquire(string $lockKey, string $token, int $ttlSeconds): bool
    {
        // SET NX EX is atomic; a separate exists-then-set would race.
        return (bool) $this->connection()->set($lockKey, $token, 'EX', $ttlSeconds, 'NX');
    }

    protected function release(string $lockKey, string $token): void
    {
        // Compare-and-delete in one script, so the check and the delete cannot
        // be interleaved by another worker acquiring between them.
        $this->connection()->eval(
            'if redis.call("get", KEYS[1]) == ARGV[1] then return redis.call("del", KEYS[1]) else return 0 end',
            1,
            $lockKey,
            $token,
        );
    }

    protected function connection(): mixed
    {
        return $this->redis->connection($this->connection);
    }
}
