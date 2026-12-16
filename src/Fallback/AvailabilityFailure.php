<?php

declare(strict_types=1);

namespace Prism\Harness\Fallback;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismRefusalException;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Throwable;

/**
 * Whether a failed provider call is an AVAILABILITY failure, the only kind a
 * run may fall back on (G-391.6).
 *
 * Failover happens on: a 429 or an overload (529), any 5xx, a connection
 * failure, or `stalled` (G-391.5). NEVER on a refusal, a 4xx content or
 * validation error, a budget refusal, a lock loss, a cancel or a deadline: failing over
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
            if ($at instanceof PrismRefusalException || $at instanceof RunNotPermitted || $at instanceof SessionLockLost
                || self::deadline($at)) {
                return null;
            }
            $reason ??= self::own($at);
            $at = $at->getPrevious();
        }

        return $reason;
    }

    /**
     * Whether the failure came from core mapping a PROVIDER response (a
     * rate limit, an overload, a status it read): never from a tool, which
     * throws the raw transport exception of its own request.
     */
    public static function providerMapped(Throwable $failure): bool
    {
        $at = $failure;
        for ($depth = 0; $at !== null && $depth < self::DEPTH; $depth++) {
            if ($at instanceof PrismRateLimitedException || $at instanceof PrismProviderOverloadedException
                || ($at instanceof PrismException && $at->httpStatus !== null)) {
                return true;
            }
            $at = $at->getPrevious();
        }

        return false;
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

    /**
     * A deadline that ran out (core's stream deadline, G-430's step deadline,
     * or a transport timeout) is never an availability failure: the call may
     * have reached the provider and may still bill, and asking another model
     * the same step would run it twice. Liveness is G-391.5's `stalled`.
     */
    private static function deadline(Throwable $failure): bool
    {
        if ($failure instanceof PrismStreamDeadlineExceededException) {
            return true;
        }
        if ($failure instanceof HasErrorCode && in_array($failure->code(), ['step_deadline_exceeded', 'stream_deadline_exceeded'], true)) {
            return true;
        }

        // cURL's own code for "operation timed out", as Laravel words it.
        return $failure instanceof ConnectionException && preg_match('/\bcURL error 28\b|timed out/i', $failure->getMessage()) === 1;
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
