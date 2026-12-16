<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;
use Throwable;

/**
 * One model step did not finish within its step deadline (G-430). The
 * transport's own failure is kept as the previous exception. Nothing the
 * step read is recorded in the thread, and the run ends failed.
 *
 * Only the step's OWN deadline ends a step this way. When the step was cut
 * to the run's remaining `max_seconds` and that ran out, the run ends exactly
 * as an exhausted time budget does between steps: RunNotPermitted, reason
 * "time budget exhausted".
 */
final class StepDeadlineExceeded extends RuntimeException implements HasErrorCode
{
    public function __construct(
        public readonly float $seconds,
        public readonly float $elapsed,
        ?Throwable $previous = null,
        /** What a streamed step had delivered before its deadline; never recorded in the thread. */
        public readonly ?string $partialText = null,
    ) {
        parent::__construct(sprintf('A model step did not finish within its %s-second step deadline.', rtrim(rtrim(number_format($seconds, 3, '.', ''), '0'), '.')), 0, $previous);
    }

    public function code(): string
    {
        return 'step_deadline_exceeded';
    }
}
