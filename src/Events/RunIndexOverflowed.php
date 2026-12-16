<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * The run reaper's index was full (G-391.5): `dropped` running runs were
 * pushed out of it since the last sweep that said so, and the reaper will
 * never look at them. Fired once per sweep that finds any, with the count,
 * so the cap is never silent. `max` is the index's cap (5000).
 *
 * Not a run's event, so it carries no run lineage.
 */
final readonly class RunIndexOverflowed
{
    public function __construct(
        public int $dropped,
        public int $max,
    ) {}

    /** @return array{dropped: int, max: int} */
    public function toArray(): array
    {
        return ['dropped' => $this->dropped, 'max' => $this->max];
    }
}
