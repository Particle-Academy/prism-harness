<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;

/**
 * Which record call is the session's OWN recording of a person's decisions,
 * right now: the only way a decision row is stored as the harness's.
 *
 * There is no public way to set it. The session enters the window through
 * {@see self::during()}, which is private and reached by binding into this
 * class. The token is for exactly ONE record call on the thread it names,
 * claimed on entry: a host record() made while that write is in progress
 * finds it already taken and is outside.
 *
 * A decision stored any other way (Thread::record() with approval responses,
 * by a host or an import) is kept as history and authorizes nothing, on
 * every step, including one an earlier build stored.
 *
 * @internal
 */
final class DecisionRecording
{
    /** @var array<string, true> by thread key: an unclaimed token */
    private static array $armed = [];

    /**
     * Claim the token for `$threadKey`: true for the ONE record call that is
     * the session's own recording of decisions, false for every other.
     */
    public static function claim(string $threadKey): bool
    {
        if (! isset(self::$armed[$threadKey])) {
            return false;
        }
        unset(self::$armed[$threadKey]);

        return true;
    }

    private static function during(string $threadKey, Closure $record): mixed // @phpstan-ignore method.unused
    {
        $previous = self::$armed[$threadKey] ?? null;
        self::$armed[$threadKey] = true;
        try {
            return $record();
        } finally {
            unset(self::$armed[$threadKey]);
            if ($previous !== null) {
                self::$armed[$threadKey] = $previous;
            }
        }
    }
}
