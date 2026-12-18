<?php

declare(strict_types=1);

namespace Prism\Harness\Contracts;

use Closure;

/**
 * A fenced store that can apply a change to the ephemeral state AS STORED
 * at the write, in the same step as the write (G-472, W2a): a key another
 * worker wrote after the run last read the state is merged, never
 * overwritten by a stale copy. Both bundled stores implement it; a store
 * without it is written by a fresh read followed by `putIfOwned()`.
 *
 * @internal
 */
interface MergesOwnedState extends FencedSessionStore
{
    /**
     * While `$token` owns `$sessionKey`'s fenced lock, write
     * `$change(the stored ephemeral state, or null)` and return it; null,
     * writing nothing, when it does not. `$change` may be called more than
     * once (a store that retries a write the state changed under), and must
     * have no effect but its result.
     *
     * @param  Closure(array<string, mixed>|null): array<string, mixed>  $change
     * @return array<string, mixed>|null
     */
    public function mergeIfOwned(string $sessionKey, string $token, Closure $change, ?int $ttlSeconds = null): ?array;
}
