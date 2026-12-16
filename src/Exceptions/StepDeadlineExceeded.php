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
    ) {
        parent::__construct(sprintf('A model step did not finish within its %s-second step deadline.', rtrim(rtrim(number_format($seconds, 3, '.', ''), '0'), '.')), 0, $previous);
    }

    /** What a streamed step had delivered before its deadline; never recorded in the thread. Model output: untrusted. */
    private ?string $partialText = null;

    public function partialText(): ?string
    {
        return $this->partialText;
    }

    /** The class label of the transport failure a step deadline replaced (G-430), never its message. */
    private ?string $deadlineFailure = null;

    public function deadlineFailure(): ?string
    {
        return $this->deadlineFailure;
    }

    /** @internal Set by StepDeadline::failure(). */
    public function withDeadlineFailure(?string $label): self
    {
        $this->deadlineFailure = $label;

        return $this;
    }

    /** @internal Set by the step loop after the exception is built. */
    public function withPartialText(?string $text): self
    {
        $this->partialText = $text === '' ? null : $text;

        return $this;
    }

    public function code(): string
    {
        return 'step_deadline_exceeded';
    }
}
