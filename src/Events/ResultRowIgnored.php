<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A stored tool result row that answers no call of any step that is sent
 * was left out of a request. The stored row is unchanged.
 */
final readonly class ResultRowIgnored
{
    public function __construct(
        public ?string $sessionKey,
        public int $position,
    ) {}
}
