<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

/**
 * The reaper's clock (G-391.5), in whole Unix seconds. Injected so a test
 * moves time without sleeping, and so the reaper never assumes its host's
 * clock agrees with the worker's: every comparison against a worker's lease
 * allows the configured skew margin, and the store's own clock (the session
 * lock's expiry) decides whether a lease is still held.
 */
interface Clock
{
    public function now(): int;
}
