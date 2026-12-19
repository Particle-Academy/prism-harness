<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

final class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}
