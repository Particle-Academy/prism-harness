<?php

declare(strict_types=1);

namespace Prism\Harness\Fallback;

use InvalidArgumentException;

/**
 * A mode's declared fallback list, and a run's narrowing of it (G-391.6).
 *
 * EXPLICIT ONLY. The default is the empty list, so no run falls back unless
 * its host wrote the bindings down. A run may narrow its mode's list; it can
 * never add to it: a binding the run names that the mode does not is dropped,
 * never called. Data-residency and terms constraints are encoded by omission.
 */
final class FallbackChain
{
    /** The most bindings one mode may list. */
    public const MAX_BINDINGS = 8;

    /**
     * A mode's `fallback` declaration, read strictly. Refused, never ignored,
     * when malformed: a list that quietly read as empty would leave a mode
     * its author believes is protected with no fallback at all.
     *
     * @return list<FallbackBinding>
     */
    public static function parse(mixed $declared, string $label): array
    {
        $declared ??= [];
        $message = sprintf('%s declares a malformed fallback list: expected a list of up to %d {provider, model, account?} entries, no duplicates.', $label, self::MAX_BINDINGS);
        if (! is_array($declared) || ! array_is_list($declared) || count($declared) > self::MAX_BINDINGS) {
            throw new InvalidArgumentException($message);
        }
        $bindings = [];
        foreach ($declared as $entry) {
            $binding = FallbackBinding::fromArray($entry);
            if ($binding === null) {
                throw new InvalidArgumentException($message);
            }
            foreach ($bindings as $seen) {
                if ($seen->equals($binding)) {
                    throw new InvalidArgumentException($message);
                }
            }
            $bindings[] = $binding;
        }

        return $bindings;
    }

    /**
     * The run's chain: the mode's bindings, in the MODE's order, that the
     * run's list also names. Null keeps the mode's list; an empty list turns
     * fallback off for the run. The primary binding is never in the chain.
     *
     * @param  list<FallbackBinding>  $mode
     * @param  list<FallbackBinding>|null  $run
     * @return list<FallbackBinding>
     */
    public static function narrowed(array $mode, ?array $run, FallbackBinding $primary): array
    {
        $chain = [];
        foreach ($mode as $binding) {
            if ($binding->equals($primary)) {
                continue;
            }
            if ($run !== null) {
                $listed = false;
                foreach ($run as $allowed) {
                    $listed = $listed || $allowed->equals($binding);
                }
                if (! $listed) {
                    continue;
                }
            }
            $chain[] = $binding;
        }

        return $chain;
    }
}
