<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

use Prism\Harness\Contracts\SessionStore;

/**
 * The default {@see WorkerRegistry}, in the durable store.
 *
 * Each beat writes two records per {installation, host}: a LIVE record with
 * the heartbeat TTL, which the store expires by its OWN clock (so neither the
 * beating host's clock nor the reaper's decides it), and a SEEN record with
 * no TTL. A live record means live; a seen record with no live one means the
 * heartbeat lapsed (`expired`); neither means the host never beat (`unknown`).
 *
 * The record keys carry a SHA-256 of the installation and host, never the raw
 * strings, so a host name cannot shape another key.
 */
final class StoreWorkerRegistry implements WorkerRegistry
{
    public function __construct(
        private readonly SessionStore $store,
        private readonly int $ttlSeconds,
    ) {}

    public function beat(string $installationId, string $host): void
    {
        $key = self::key($installationId, $host);
        $this->store->put($key.':live', ['beat' => true], max(1, $this->ttlSeconds));
        if ($this->store->get($key.':seen') === null) {
            $this->store->put($key.':seen', ['seen' => true]);
        }
    }

    public function verdict(RunOwner $owner): string
    {
        if ($owner->installationId === null) {
            return 'unknown';
        }
        $key = self::key($owner->installationId, $owner->host);
        if ($this->store->get($key.':live') !== null) {
            return 'live';
        }

        return $this->store->get($key.':seen') !== null ? 'expired' : 'unknown';
    }

    public static function key(string $installationId, string $host): string
    {
        return 'prism-harness:hosts:'.hash('sha256', $installationId."\0".$host);
    }
}
