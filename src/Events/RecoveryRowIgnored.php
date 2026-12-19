<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A stored row shaped as a recovery row that the harness did not honour: it
 * claims a step that nothing flags as unreplayable, a step another recovery
 * row already claimed, or no step at all. The row is never replayed and
 * nothing in it is read as a result or a decision; the step it claims is
 * replayed and resolved as if the row were not there. Dispatched each time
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
