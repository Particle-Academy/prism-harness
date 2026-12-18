<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Enums\Durability;
use RuntimeException;

/**
 * A durable store whose worker "dies" the moment it would remove delivered
 * messages from the injection inbox (G-391.4): every write to a key ending
 * `:inject` throws while armed. What was recorded before it stays recorded.
 */
final class FailingInboxStore implements SessionStore
{
    public bool $armed = true;

    public function __construct(private readonly SessionStore $inner) {}

    #[\Override]
    public function get(string $key): ?array
    {
        return $this->inner->get($key);
    }

    #[\Override]
    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        $this->dies($key);
        $this->inner->put($key, $payload, $ttlSeconds);
    }

    #[\Override]
    public function forget(string $key): void
    {
        $this->dies($key);
        $this->inner->forget($key);
    }

    #[\Override]
    public function withLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        return $this->inner->withLock($key, $callback, $ttlSeconds, $waitSeconds);
    }

    #[\Override]
    public function durability(): Durability
    {
        return $this->inner->durability();
    }

    private function dies(string $key): void
    {
        if ($this->armed && str_ends_with($key, ':inject')) {
            throw new RuntimeException('worker died after recording, before the inbox write');
        }
    }
}
