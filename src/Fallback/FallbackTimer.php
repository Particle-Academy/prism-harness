<?php

declare(strict_types=1);

namespace Prism\Harness\Fallback;

/**
 * Waits between one failed attempt of a step and the next (G-391.6).
 *
 * Bound in the container so tests replace it and fire it deterministically;
 * nothing in the run loop sleeps except through here.
 */
interface FallbackTimer
{
    public function wait(int $milliseconds): void;
}
