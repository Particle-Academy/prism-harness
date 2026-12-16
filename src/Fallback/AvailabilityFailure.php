<?php

declare(strict_types=1);

namespace Prism\Harness\Fallback;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismRefusalException;
use Throwable;

/**
 * Whether a failed provider call is an AVAILABILITY failure, the only kind a
 * run may fall back on (G-391.6).
 *
 * Failover happens on: a 429 or an overload (529), any 5xx, a connection
 * failure, or `stalled` (G-391.5). NEVER on a refusal, a 4xx content or
 * validation error, a budget refusal, a lock loss or a cancel: failing over
 * on a refusal would make fallback a way around a provider's safety
 * decision, and failing over on a budget refusal would make it a way around
 * the budget.
 */
final class AvailabilityFailure
{
    public const RATE_LIMITED = 'rate_limited';

    public const OVERLOADED = 'overloaded';

    public const SERVER_ERROR = 'server_error';

    public const CONNECTION = 'connection';

    /** G-391.5's liveness verdict. Nothing in this package produces it yet. */
    public const STALLED = 'stalled';

    /** How far down a `previous` chain the classifier reads. */
    private const DEPTH = 8;

    /** The reason to fall back on, or null when the failure is not one. */
    public static function classify(Throwable $failure): ?string
    {
        $reason = null;
        $at = $failure;
        for ($depth = 0; $at !== null && $depth < self::DEPTH; $depth++) {
            // A refusal, a budget or cancel refusal, or a lost lock anywhere in
            // the chain: never an availability failure, whatever wraps it.
            if ($at instanceof PrismRefusalException || $at instanceof RunNotPermitted || $at instanceof SessionLockLost) {
                return null;
            }
            $reason ??= self::own($at);
            $at = $at->getPrevious();
        }

        return $reason;
    }

    /** The retry-after a failure carries, in seconds, when it has one. */
    public static function retryAfter(Throwable $failure): ?int
    {
        $at = $failure;
        for ($depth = 0; $at !== null && $depth < self::DEPTH; $depth++) {
            if ($at instanceof PrismRateLimitedException && $at->retryAfter !== null && $at->retryAfter > 0) {
                return $at->retryAfter;
            }
            $at = $at->getPrevious();
        }

        return null;
    }

    private static function own(Throwable $failure): ?string
    {
        if ($failure instanceof PrismRateLimitedException) {
            return self::RATE_LIMITED;
        }
        if ($failure instanceof PrismProviderOverloadedException) {
            return self::OVERLOADED;
        }
        if ($failure instanceof ConnectionException) {
            return self::CONNECTION;
        }
        if ($failure instanceof RequestException) {
            return self::status($failure->response->status());
        }
        if ($failure instanceof PrismException && $failure->httpStatus !== null) {
            return self::status($failure->httpStatus);
        }

        return null;
    }

    /** The one status rule, the same in every language. */
    public static function status(int $status): ?string
    {
        return match (true) {
            $status === 429 => self::RATE_LIMITED,
            $status === 529 => self::OVERLOADED,
            $status >= 500 && $status <= 599 => self::SERVER_ERROR,
            default => null,
        };
    }
}
