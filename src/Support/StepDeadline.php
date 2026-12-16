<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Illuminate\Http\Client\ConnectionException;
use InvalidArgumentException;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\StepDeadlineExceeded;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunLedger;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Text\PendingRequest as TextPending;
use Throwable;

/**
 * The deadline of one model step (G-430): how long one provider request may
 * take, from sending it to the last byte of its body.
 *
 * Requested by the caller ({@see Session::withStepDeadline()}),
 * else the mode's `step_deadline`, else the agent's or the app's; and never
 * longer than the time the run tree has left under its `max_seconds`. With
 * neither, nothing is set and core's own PRISM_STREAM_DEADLINE and
 * PRISM_REQUEST_TIMEOUT apply as they always did.
 *
 * It reaches the transport as the `stream_deadline` client option (the total
 * of a streamed step, which core enforces) and `timeout` (the total of a
 * non-streamed one). The bounds are core's own, so a value accepted here is
 * one core accepts; zero is refused, since a step cannot turn the deadline off.
 */
final class StepDeadline
{
    public const MINIMUM_SECONDS = 0.001;

    public const MAXIMUM_SECONDS = 86400;

    /** The one spelling of a number of seconds accepted from config or the environment. */
    private const NUMERIC = '/\A[0-9]{1,5}(\.[0-9]{1,3})?\z/';

    /**
     * A configured value: null (or an empty string, an unset env) is unset;
     * a number, or a plain ASCII decimal string, from 0.001 to 86400 is
     * itself; anything else is refused, naming $source.
     */
    public static function parse(mixed $value, string $source): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && preg_match(self::NUMERIC, $value) === 1) {
            $value = (float) $value;
        }
        if (! is_int($value) && ! is_float($value)) {
            throw self::invalid($source);
        }

        return self::seconds((float) $value, $source);
    }

    /** A caller's value: a number from 0.001 to 86400, or null to clear it. */
    public static function requested(int|float|null $value): ?float
    {
        return $value === null ? null : self::seconds((float) $value, 'withStepDeadline()');
    }

    /** Which limit set the step's deadline: the step's own, or the run's remaining time. */
    public const BOUND_STEP = 'step';

    public const BOUND_RUN = 'run';

    /** How often a streamed step reads the run's durable cancel flag between chunks, at most, in seconds (G-285 section 6: one read is ~3 store reads per watched run). */
    public const CANCEL_POLL_SECONDS = 0.25;

    private function __construct(
        public readonly ?float $seconds,
        public readonly ?string $bound,
        public readonly float $startedAt,
    ) {}

    /**
     * Start the deadline of the run's next step, and put it on the step's
     * request: the requested deadline held to the time the run tree has left,
     * the time left alone when none was asked for, nothing when there is
     * neither. Held to core's one-day maximum, so a huge `max_seconds` is
     * never handed to core as a value it refuses.
     */
    public static function start(?float $requested, RunContext $run, TextPending|StructuredPending|null $generation = null): self
    {
        $remaining = null;
        if ($run->budget->maxSeconds !== null) {
            $remaining = max(self::MINIMUM_SECONDS, (float) $run->budget->maxSeconds - $run->ledger->elapsedSeconds());
        }
        $seconds = $requested === null ? $remaining : ($remaining === null ? $requested : min($requested, $remaining));
        $bound = null;
        if ($seconds !== null) {
            // Decided after the one-day cap: a step the cap bound is the step's own limit, not the run's.
            $capped = min($seconds, (float) self::MAXIMUM_SECONDS);
            $bound = $remaining !== null && $capped === $remaining ? self::BOUND_RUN : self::BOUND_STEP;
            $seconds = $capped;
            // The harness sets no other client option, so this replaces nothing a caller chose.
            $generation?->withClientOptions([StreamDeadline::OPTION => $seconds, 'timeout' => $seconds]);
        }

        return new self($seconds, $bound, StreamDeadline::now());
    }

    /**
     * What a step failure becomes when the step's deadline caused it: core's
     * passed stream deadline, or a connection failure at or after the
     * deadline. A deadline that was the run's remaining time ends the run
     * exactly as an exhausted time budget does between steps; the step's own
     * deadline ends it with {@see StepDeadlineExceeded}. Null for any other
     * failure, which is the transport's own and is rethrown as it was.
     */
    public function failure(Throwable $failure, RunContext $run): RunNotPermitted|StepDeadlineExceeded|null
    {
        if ($this->seconds === null || $failure instanceof StepDeadlineExceeded || $failure instanceof RunNotPermitted) {
            return null;
        }
        $elapsed = max(0.0, StreamDeadline::now() - $this->startedAt);
        for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof PrismStreamDeadlineExceededException
                || ($cause instanceof ConnectionException && $elapsed >= $this->seconds)) {
                return $this->bound === self::BOUND_RUN
                    ? self::timeExhausted($run)
                    : new StepDeadlineExceeded($this->seconds, $elapsed, $failure);
            }
        }

        return null;
    }

    /**
     * The refusal the between-steps check makes for a spent `max_seconds`
     * ({@see RunLedger::exhaustion()}), word for word.
     */
    private static function timeExhausted(RunContext $run): RunNotPermitted
    {
        return RunNotPermitted::exhausted(sprintf('time budget exhausted (%ds of %ds used)',
            (int) $run->ledger->elapsedSeconds(), (int) $run->budget->maxSeconds));
    }

    /**
     * A streamed step's cancel check between chunks (G-285's flag, read
     * through the ledger), at most once per CANCEL_POLL_SECONDS so a fast
     * stream does not read the durable store on every chunk.
     */
    /**
     * Rethrow a mid-stream failure: as the deadline refusal it maps to, with
     * the text the step had delivered set AFTER construction, so it is never
     * an argument in the exception's trace (and so never in a logged trace).
     */
    public function rethrow(Throwable $failure, RunContext $run, string $partialText): never
    {
        $mapped = $this->failure($failure, $run);

        throw $mapped === null ? $failure : $mapped->withPartialText($partialText);
    }

    /**
     * Whether a streamed step may still be stopped by a cancel: only while it
     * has yielded no tool call, tool result or step end. Past that point core
     * may have run a tool, and a step that ran a tool always finishes and is
     * recorded (G-285); CancelGuardedTool and the next step check stop the run.
     */
    public static function stoppable(object $event): bool
    {
        return ! ($event instanceof ToolCallEvent || $event instanceof ToolResultEvent
            || $event instanceof ToolApprovalRequestEvent || $event instanceof StepFinishEvent
            || $event instanceof StreamEndEvent);
    }

    public static function cancelledMidStream(RunContext $run, float &$lastPoll): bool
    {
        $now = StreamDeadline::now();
        if ($now - $lastPoll < self::CANCEL_POLL_SECONDS) {
            return false;
        }
        $lastPoll = $now;

        return $run->ledger->cancelRequested();
    }

    private static function seconds(float $value, string $source): float
    {
        if (! is_finite($value) || $value < self::MINIMUM_SECONDS || $value > self::MAXIMUM_SECONDS) {
            throw self::invalid($source);
        }

        return $value;
    }

    private static function invalid(string $source): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            'A step_deadline (%s) must be a number of seconds from 0.001 to 86400; zero, negative, non-finite and other values are refused.',
            $source,
        ));
    }
}
