<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

use Prism\Harness\PrismHarness;

/**
 * A stored step a host's recovery marked unreplayable
 * ({@see PrismHarness::recoverRepeatedIdSteps()}): it, and the
 * rows answering its calls, are left out of every later request, and none of
 * its calls runs. `position` is the step's assistant row; `callIds` are its
 * calls' provider call ids, in order. `sessionKey` is null for a thread no
 * session owns.
 */
final readonly class StepMarkedUnreplayable
{
    /** @param list<string> $callIds */
    public function __construct(
        public ?string $sessionKey,
        public int $position,
        public array $callIds,
    ) {}
}
