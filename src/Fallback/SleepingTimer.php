<?php

declare(strict_types=1);

namespace Prism\Harness\Fallback;

/** The default {@see FallbackTimer}: the process sleeps. */
final class SleepingTimer implements FallbackTimer
{
    #[\Override]
    public function wait(int $milliseconds): void
    {
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }
}
