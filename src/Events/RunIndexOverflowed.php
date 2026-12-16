<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * The run reaper's index was full (G-391.5): `dropped` running runs were
 * pushed out of it since the last sweep that said so, and the reaper will
 * never look at them. Fired once per sweep that finds any, with the count,
 * so the cap is never silent. `max` is the index's cap (5000).
 *
 * Not a run's event, so it carries no run lineage. `sessionKey` is the
 * index's own record key (`prism-harness:runs:running`), the same field the
 * ports carry so every event in their streams has one.
 */
final readonly class RunIndexOverflowed
{
    public function __construct(
        public string $sessionKey,
        public int $dropped,
        public int $max,
    ) {}

    /** @return array{session_key: string, dropped: int, max: int} */
    public function toArray(): array
    {
        return ['session_key' => $this->sessionKey, 'dropped' => $this->dropped, 'max' => $this->max];
    }
}
