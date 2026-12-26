<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;
use LogicException;
use Prism\Harness\Contracts\HeldSessionLocks;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Enums\Durability;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Stores\RedisSessionStore;

/**
 * A store beside which a second worker acts at one moment: after a change has
 * been read and right before it is stored. While the lock of the session's
 * changes is held, that worker waits, and acts as soon as it is free.
 */
final class SwitchingStore implements HeldSessionLocks
{
    /** How often the other worker acted. */
    public int $acted = 0;

    /** How often a lock was asked for that is held already. */
    public int $askedTwice = 0;

    /** Whether the lock of the session's changes cannot be had. */
    public bool $refuses = false;

    /** How often it was refused. */
    public int $refused = 0;

    /** What the other worker does right before the lock of the session's changes is taken next. */
    private ?Closure $before = null;

    /** @var (Closure(array<string, mixed>): bool)|null */
    private ?Closure $at = null;

    private ?Closure $act = null;

    private bool $due = false;

    /** @var array<string, true> */
    private array $held = [];

    /** @var Closure(string, string): bool */
    private Closure $overwrite;

    private function __construct(private readonly HeldSessionLocks $inner) {}

    /** One such store for both halves of the state, used by the whole application. */
    public static function forTheApplication(string $driver): self
    {
        $redis = self::redis();
        $store = new self($driver === 'redis'
            ? new RedisSessionStore($redis, durable: true)
            : new DatabaseSessionStore(DB::connection()));
        $store->overwrite = $driver === 'redis'
            ? static fn (string $key, string $text): bool => $redis->connection()->set('harness:'.$key, $text)
            : static fn (string $key, string $text): bool => DB::table('harness_session_state')->where('key', $key)->update(['payload' => $text]) === 1;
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

    /** Puts this text in the place of a stored entry, past the store. */
    public function damage(string $key, string $text): void
    {
        if ($this->inner->get($key) === null || ! ($this->overwrite)($key, $text)) {
            throw new LogicException('There is no entry to damage.');
        }
    }

    /** Another worker acts right before the lock of the session's changes is taken next. */
    public function beforeTheLock(Closure $act): void
    {
        $this->before = $act;
    }

    /** @param Closure(array<string, mixed>): bool $at whether this is the change to act beside */
    public function beside(Closure $at, Closure $act): void
    {
        [$this->at, $this->act] = [$at, $act];
    }

    #[\Override]
    public function get(string $key): ?array
    {
        return $this->inner->get($key);
    }

    #[\Override]
    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        $this->aboutToStore($payload);
        $this->inner->put($key, $payload, $ttlSeconds);
    }

    #[\Override]
    public function putIfOwned(string $sessionKey, string $token, array $payload, ?int $ttlSeconds = null): bool
    {
        $this->aboutToStore($payload);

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
        if (! in_array(strrchr($key, ':'), [':mode', ':durable'], true)) {
            return $this->inner->withLock($key, $callback, $ttlSeconds, $waitSeconds);
        }
        if ($this->before !== null && $this->held === []) {
            [$act, $this->before] = [$this->before, null];
            $this->acted++;
            $act();
        }
        if ($this->refuses) {
            $this->refused++;

            throw SessionLocked::forKey($key, $waitSeconds);
        }
        if (isset($this->held[$key])) {
            $this->askedTwice++;

            throw SessionLocked::forKey($key, $waitSeconds);
        }
        $this->held[$key] = true;
        try {
            return $this->inner->withLock($key, $callback, $ttlSeconds, $waitSeconds);
        } finally {
            unset($this->held[$key]);
            $this->actIfDue();
        }
    }

    #[\Override]
    public function withFencedLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        return $this->inner->withFencedLock($key, $callback, $ttlSeconds, $waitSeconds);
    }

    #[\Override]
    public function acquireFencedLock(string $key, int $ttlSeconds, int $waitSeconds): string
    {
        return $this->inner->acquireFencedLock($key, $ttlSeconds, $waitSeconds);
    }

    #[\Override]
    public function releaseFencedLock(string $key, string $token): void
    {
        $this->inner->releaseFencedLock($key, $token);
    }

    #[\Override]
    public function durability(): Durability
    {
        return $this->inner->durability();
    }

    /** @param array<string, mixed> $payload */
    private function aboutToStore(array $payload): void
    {
        if ($this->at !== null && ($this->at)($payload)) {
            $this->at = null;
            $this->due = true;
            $this->actIfDue();
        }
    }

    private function actIfDue(): void
    {
        if (! $this->due || $this->held !== [] || $this->act === null) {
            return;
        }
        $this->due = false;
        $this->acted++;
        ($this->act)();
    }

    /** The commands the Redis store uses, kept in memory. */
    private static function redis(): RedisFactory
    {
        $commands = new class
        {
            /** @var array<string, string> */
            private array $values = [];

            public function get(string $key): ?string
            {
                return $this->values[$key] ?? null;
            }

            public function set(string $key, string $value, mixed ...$options): bool
            {
                if ($options !== [] && isset($this->values[$key])) {
                    return false;
                }
                $this->values[$key] = $value;

                return true;
            }

            public function setex(string $key, int $seconds, string $value): bool
            {
                return $this->set($key, $value);
            }

            public function del(string $key): int
            {
                $there = isset($this->values[$key]) ? 1 : 0;
                unset($this->values[$key]);

                return $there;
            }

            /** With one key the release of a lock, with two a write by its holder. */
            public function eval(string $script, int $keys, string ...$arguments): int
            {
                if (($this->values[$arguments[0]] ?? null) !== $arguments[$keys]) {
                    return 0;
                }
                if ($keys === 1) {
                    return $this->del($arguments[0]);
                }
                $this->values[$arguments[1]] = $arguments[3];

                return 1;
            }
        };

        return new class($commands) implements RedisFactory
        {
            public function __construct(private readonly object $commands) {}

            public function connection($name = null)
            {
                return $this->commands;
            }
        };
    }
}
