<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A stored row shaped as a recovery row that the harness did not honour: it
 * claims a step that nothing flags as unreplayable, a step another recovery
 * row already claimed, or no step at all. When it is the first to name an
 * earlier step as recovery's rows do, and that step has calls and can now be
 * replayed, the row is sent as the step's results. Any other such row is
 * never sent. A denial in it counts in every case. Dispatched each time
 * the conversation is read for a request. `position` is the row's own;
 * `claimed` is the step position it names, or null.
 */
final readonly class RecoveryRowIgnored
{
    public function __construct(
        public ?string $sessionKey,
        public int $position,
        public ?int $claimed,
    ) {}
}
