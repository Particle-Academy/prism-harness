<?php

declare(strict_types=1);

namespace Prism\Harness\Fallback;

use Closure;
use Prism\Prism\ValueObjects\ProviderRateLimit;

/**
 * What this process has READ about each (account, provider)'s rate-limit
 * windows (G-391.6), fed from response headers and 429s.
 *
 * Any number of windows per key, each with its own name, limit and reset.
 * The binding's headroom is its TIGHTEST known window: one known window at
 * zero makes it exhausted until that window resets.
 *
 * A WINDOW NEVER READ IS UNKNOWN, NEVER FULL (Tynn #1070). Unknown is
 * eligible; only a window read as empty and not yet reset is exhausted. A
 * window whose reset has passed is forgotten, and reads unknown again.
 *
 * The clock is injected, so tests move it deterministically.
 */
final class LimitWindows
{
    public const UNKNOWN = 'unknown';

    public const AVAILABLE = 'available';

    public const EXHAUSTED = 'exhausted';

    /** The window a 429 with no readable windows records. */
    public const RETRY_AFTER = 'retry_after';

    /** How long a 429 that names no reset holds its window, in seconds. */
    public const DEFAULT_RETRY_SECONDS = 60;

    /** @var array<string, array<string, array{limit: ?int, remaining: ?int, resets_at: ?int}>> */
    private array $windows = [];

    /** @var Closure(): int */
    private Closure $clock;

    public function __construct(?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** @param (Closure(): int)|null $clock unix seconds; null restores the system clock */
    public function useClock(?Closure $clock): void
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /**
     * Record windows read from a provider response or a 429.
     *
     * @param  list<ProviderRateLimit>  $limits
     * @param  bool  $limited  the read was a 429: the binding is full now, whatever the windows say
     */
    public function observe(FallbackBinding $binding, array $limits, bool $limited = false, ?int $retryAfter = null): void
    {
        $key = self::keyOf($binding);
        $now = $this->now();
        $empty = false;
        foreach ($limits as $limit) {
            if ($limit->name === '') {
                continue;
            }
            $resets = $limit->resetsAt?->getTimestamp();
            // A window read EMPTY that never says when it resets holds for
            // the default retry time, then is read again: never forever.
            if ($resets === null && $limit->remaining !== null && $limit->remaining <= 0) {
                $resets = $now + self::DEFAULT_RETRY_SECONDS;
            }
            $this->windows[$key][$limit->name] = [
                'limit' => $limit->limit,
                'remaining' => $limit->remaining === null ? null : max(0, $limit->remaining),
                'resets_at' => $resets,
            ];
            $empty = $empty || ($limit->remaining !== null && $limit->remaining <= 0);
        }
        if ($limited && ! $empty) {
            $this->windows[$key][self::RETRY_AFTER] = [
                'limit' => null,
                'remaining' => 0,
                'resets_at' => $now + ($retryAfter !== null && $retryAfter > 0 ? $retryAfter : self::DEFAULT_RETRY_SECONDS),
            ];
        }
    }

    /** {@see self::UNKNOWN}, {@see self::AVAILABLE} or {@see self::EXHAUSTED}. */
    public function state(FallbackBinding $binding): string
    {
        $key = self::keyOf($binding);
        $now = $this->now();
        $known = false;
        foreach ($this->windows[$key] ?? [] as $name => $window) {
            // A window whose reset has passed (or that never said when it
            // resets and was read empty as a non-429) is read again from
            // scratch: forgotten, so unknown.
            if ($window['resets_at'] !== null && $window['resets_at'] <= $now) {
                unset($this->windows[$key][$name]);

                continue;
            }
            if ($window['remaining'] === null) {
                continue;
            }
            if ($window['remaining'] <= 0) {
                return self::EXHAUSTED;
            }
            $known = true;
        }

        return $known ? self::AVAILABLE : self::UNKNOWN;
    }

    /**
     * Whose windows these are: the binding's account label, its provider,
     * and the base URL that provider is configured with. Two tenants on one
     * provider name with different endpoints never share a window; two
     * tenants on one endpoint share one unless the host sets `account`.
     */
    private static function keyOf(FallbackBinding $binding): string
    {
        $providers = config('prism.providers');
        $url = is_array($providers) && is_array($providers[$binding->provider] ?? null) && is_string($providers[$binding->provider]['url'] ?? null)
            ? $providers[$binding->provider]['url'] : '';

        return $binding->windowKey()."\n".$url;
    }

    /** Forget everything read (tests). */
    public function flush(): void
    {
        $this->windows = [];
    }
}
