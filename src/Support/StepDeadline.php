<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\StepDeadlineExceeded;
use Prism\Harness\Flow\PrismLlmClient;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\BudgetedCalls;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunLedger;
use Prism\Harness\Subagents\StepCalls;
use Prism\Harness\Tools\DelegatingTool;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Text\PendingRequest as TextPending;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Throwable;
use WeakMap;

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
     *
     * The run's remaining time alone only ever LOWERS the operator's bounds
     * (PRISM_STREAM_DEADLINE, PRISM_REQUEST_TIMEOUT): a run with ten minutes
     * left still stops a silent request at the operator's thirty seconds.
     * Only a deadline the caller asked for replaces them.
     */
    public static function start(?float $requested, RunContext $run, TextPending|StructuredPending|null $generation = null): self
    {
        $remaining = null;
        if ($run->budget->maxSeconds !== null) {
            $remaining = max(self::MINIMUM_SECONDS, (float) $run->budget->maxSeconds - $run->ledger->elapsedSeconds());
        }
        // Every source is validated before a run starts; checked again here so a
        // directly built AgentMode can never hand core a 0 that turns its
        // deadline and the transport timeout off.
        $requested = $requested === null ? null : self::seconds($requested, 'step deadline');
        $seconds = $requested === null ? $remaining : ($remaining === null ? $requested : min($requested, $remaining));
        $bound = null;
        if ($seconds !== null) {
            // Decided after the one-day cap: a step the cap bound is the step's own limit, not the run's.
            $capped = min($seconds, (float) self::MAXIMUM_SECONDS);
            $bound = $remaining !== null && $capped === $remaining ? self::BOUND_RUN : self::BOUND_STEP;
            $seconds = $capped;
            // The harness sets no other client option, so this replaces nothing a caller chose.
            $generation?->withClientOptions($requested === null
                ? self::lowered($seconds)
                : [StreamDeadline::OPTION => $seconds, 'timeout' => $seconds]);
        }

        return new self($seconds, $bound, StreamDeadline::now());
    }

    /**
     * The client options for a step bounded only by the run's remaining time:
     * each of the operator's bounds, lowered to it and never raised. A
     * stream deadline the operator turned off is the remaining time; one that
     * core refuses as invalid is left to core, which refuses the request.
     *
     * @return array<string, float>
     */
    private static function lowered(float $remaining): array
    {
        $options = [];
        try {
            $stream = StreamDeadline::secondsFrom([]);
            $options[StreamDeadline::OPTION] = $stream === null ? $remaining : min($remaining, $stream);
        } catch (Throwable) {
            // An invalid PRISM_STREAM_DEADLINE: core refuses the streamed request itself.
        }
        $timeout = config('prism.request_timeout');
        $timeout = is_numeric($timeout) ? (float) (int) $timeout : 0.0;
        // Zero is Guzzle's "no timeout", which the remaining time lowers.
        $options['timeout'] = $timeout > 0 ? min($remaining, $timeout) : $remaining;

        return $options;
    }

    /**
     * What a step failure becomes when the step's deadline caused it: core's
     * passed stream deadline, or a connection failure at or after the
     * deadline. A deadline that was the run's remaining time ends the run
     * exactly as an exhausted time budget does between steps; the step's own
     * deadline ends it with {@see StepDeadlineExceeded}. Null for any other
     * failure, which is the transport's own and is rethrown as it was.
     */
    public function failure(Throwable $failure, RunContext $run, bool $streamed = false): RunNotPermitted|StepDeadlineExceeded|null
    {
        if ($this->seconds === null || $failure instanceof StepDeadlineExceeded || $failure instanceof RunNotPermitted) {
            return null;
        }
        // Measured at catch time. Accepted residual (registered): a streamed
        // step whose generator yields and is resumed by the host before the
        // failure is caught can be read at exactly elapsed == D.
        $now = StreamDeadline::now();
        $elapsed = max(0.0, $now - $this->startedAt);
        // Whether the deadline has passed is decided against its instant
        // (start plus D), never by subtraction: a transport stops at that
        // instant, and (start + D) - start can come out below D for a D binary
        // cannot represent. $elapsed is only reported.
        $passed = $now >= $this->startedAt + $this->seconds;
        // The step catching this failure, as its stack stands NOW: a streamed
        // step's generator, or a Fiber, may be resumed from a different stack
        // than the one it started on.
        $here = self::stepStack(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
        if ($here === null) {
            return null;
        }
        $depth = 0;
        for ($cause = $failure; $cause instanceof Throwable && $depth < self::CAUSE_DEPTH; $cause = $cause->getPrevious(), $depth++) {
            // Only the transport's own chain is read: a tool's exception (core
            // runs ungated tools inside the step, and one may rethrow) is never
            // examined, so a deadline from the tool's own calls is not this step's.
            if (! self::transport($cause) || ! self::thrownUnder($cause, $here)) {
                return null;
            }
            // Only a failure that SAYS it was THIS step's deadline, once it has
            // passed: core's stream deadline for this step's D, or a transport
            // TIMEOUT. A refused connection or a 401 that happened to arrive
            // late is the transport's own failure, and fails the run as it
            // always did.
            // Core's own deadline is judged by the time core measured when it
            // built it, never by when the host let the step catch it, and only
            // once this step's own clock agrees it has passed: a self-reported
            // elapsed that contradicts the harness clock is not believed. On a
            // streamed step core is the authority: it reports a transport
            // failure after its deadline as its own deadline, so a raw timeout
            // there is one core judged to have come before it.
            if (($cause instanceof PrismStreamDeadlineExceededException
                    && abs($cause->deadlineSeconds - $this->seconds) < 0.000001
                    && $cause->elapsedSeconds >= $this->seconds
                    && $passed)
                || (! $streamed && $passed && $cause instanceof ConnectionException && self::timedOut($cause))) {
                // A transport failure further along the chain must be this
                // step's too: core reports a nested step's failure, thrown into
                // this step's transport, as this step's deadline.
                if (! self::chainUnder($cause->getPrevious(), self::CAUSE_DEPTH - $depth - 1, $here)) {
                    return null;
                }
                $label = ClassLabel::of($failure);
                Log::warning(sprintf('A model step was stopped by its %s deadline (%s).', $this->bound, $label));

                return self::stamp($this->bound === self::BOUND_RUN
                    ? self::timeExhausted($run)->withDeadlineFailure($label)
                    : (new StepDeadlineExceeded($this->seconds, $elapsed, $failure))->withDeadlineFailure($label), $run);
            }
        }

        return null;
    }

    /**
     * Core's frames that run a tool inside a step (its CallsTools trait); a
     * frame counts only when the method it names is the trait's own. With the
     * harness's own tool guard, these are the frames between a step and a
     * tool it runs: a tool built withoutErrorHandling() that makes its own
     * HTTP or Prism call throws exactly the classes the model request does,
     * and a subagent's step runs inside its parent's tool.
     */
    private const TOOL_FRAMES = [
        'invokeToolCall', 'executeToolCall', 'executeConcurrentToolCall', 'executeToolsWithConcurrency',
        'callTools', 'callToolsWithPending', 'callToolsAndYieldEvents', 'callToolsAndYieldEventsWithPending',
    ];

    /** The harness classes that send a model step's request. */
    private const STEP_FRAMES = [StepCalls::class, BudgetedCalls::class, PrismLlmClient::class];

    private static ?string $callsToolsFile = null;

    /**
     * Whether an exception was built under the step catching it: decided by
     * where it was built (its trace), never by its class. Read from the
     * inside out, its first step frame must come before any tool frame (else
     * a tool built it), and from that frame outward its stack must be the
     * catching step's own, frame for frame (else another step built it: a
     * subagent's, run inside a tool; a sibling's, run inside this step's own
     * transport or a Fiber resumed there; or a parent's). A trace that
     * reaches no step frame at all is no step's.
     *
     * @param  list<list<mixed>>  $here
     */
    private static function thrownUnder(Throwable $cause, array $here): bool
    {
        $trace = $cause->getTrace();
        foreach ($trace as $index => $frame) {
            if (self::toolFrame($frame)) {
                return false;
            }
            if (in_array($frame['class'] ?? null, self::STEP_FRAMES, true)) {
                return self::signature(array_slice($trace, $index)) === $here;
            }
        }

        return false;
    }

    /**
     * The catching step's stack, from its innermost step frame outward, in
     * the form {@see signature()} gives; null when no step is on it.
     *
     * @param  array<int, array<string, mixed>>  $stack
     * @return list<list<mixed>>|null
     */
    private static function stepStack(array $stack): ?array
    {
        foreach ($stack as $index => $frame) {
            if (in_array($frame['class'] ?? null, self::STEP_FRAMES, true)) {
                return self::signature(array_slice($stack, $index));
            }
        }

        return null;
    }

    /**
     * What identifies each frame of a stack: its class, function, call type,
     * file and line, without arguments or objects.
     *
     * @param  array<int, array<string, mixed>>  $frames
     * @return list<list<mixed>>
     */
    private static function signature(array $frames): array
    {
        return array_values(array_map(static fn (array $frame): array => [
            $frame['class'] ?? null, $frame['function'] ?? null, $frame['type'] ?? null, $frame['file'] ?? null, $frame['line'] ?? null,
        ], $frames));
    }

    /** @var WeakMap<Throwable, RunContext>|null */
    private static ?WeakMap $owners = null;

    /**
     * Mark a refusal this class built with the run it was built for: only
     * that run's own close reads its label, so a nested step's refusal that
     * escapes into another run is recorded there as a plain failure.
     */
    private static function stamp(RunNotPermitted|StepDeadlineExceeded $refusal, RunContext $run): RunNotPermitted|StepDeadlineExceeded
    {
        self::$owners ??= new WeakMap;
        self::$owners[$refusal] = $run;

        return $refusal;
    }

    /**
     * Whether a failure is a step deadline refusal built for $run: null when
     * no step deadline built it, true or false when one did.
     */
    public static function builtFor(Throwable $failure, ?RunContext $run): ?bool
    {
        $owner = self::$owners[$failure] ?? null;

        return $owner === null ? null : $owner === $run;
    }

    /**
     * Whether every transport failure along a chain was built by this step.
     * A chain longer than the bound is not read to its end, so it fails
     * closed: not this step's deadline.
     *
     * @param  list<list<mixed>>  $here
     */
    private static function chainUnder(?Throwable $cause, int $depth, array $here): bool
    {
        for (; $cause instanceof Throwable && $depth > 0; $cause = $cause->getPrevious(), $depth--) {
            if (self::transport($cause) && ! self::thrownUnder($cause, $here)) {
                return false;
            }
        }

        return ! $cause instanceof Throwable;
    }

    /**
     * Whether a frame runs a tool: the harness's tool guard, or a method of
     * core's CallsTools trait, wherever core is installed.
     *
     * @param  array<string, mixed>  $frame
     */
    private static function toolFrame(array $frame): bool
    {
        $class = $frame['class'] ?? null;
        $function = $frame['function'] ?? null;
        if (is_string($class) && is_a($class, DelegatingTool::class, true)) {
            return true;
        }
        if (! is_string($class) || ! is_string($function) || ! in_array($function, self::TOOL_FRAMES, true) || ! method_exists($class, $function)) {
            return false;
        }
        try {
            self::$callsToolsFile ??= (string) (new ReflectionClass(CallsTools::class))->getFileName();

            return (new ReflectionMethod($class, $function))->getFileName() === self::$callsToolsFile;
        } catch (ReflectionException) {
            return false;
        }
    }

    /** Whether an exception is core's or the HTTP client's own: the only chain the deadline is read from. */
    private static function transport(Throwable $cause): bool
    {
        foreach (['Prism\\Prism\\', 'Illuminate\\Http\\Client\\', 'GuzzleHttp\\'] as $namespace) {
            if (str_starts_with($cause::class, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /** How far along getPrevious() a deadline failure is looked for (the ports' CAUSE_DEPTH). */
    private const CAUSE_DEPTH = 8;

    /** Guzzle's own timeout exceptions (Guzzle 8); a name absent from the installed Guzzle matches nothing. */
    private const GUZZLE_TIMEOUTS = [
        'GuzzleHttp\\Exception\\ConnectTimeoutException',
        'GuzzleHttp\\Exception\\NetworkTimeoutException',
        'GuzzleHttp\\Exception\\ResponseTimeoutException',
        'GuzzleHttp\\Psr7\\Exception\\TimeoutException',
    ];

    /**
     * Whether a transport failure is a timeout: one of Guzzle's timeout
     * exceptions in its chain, cURL's CURLE_OPERATION_TIMEDOUT (28) from the
     * handler context of a Guzzle that carries one, or the message Laravel's
     * client passes on from Guzzle ("cURL error 28: ..."), or the one core puts
     * in its place, which keeps cURL's number and no previous error ("The
     * connection to OpenAI failed (cURL error 28)."). Only the transport chain
     * is read: a cause from anywhere else ends the walk.
     */
    private static function timedOut(ConnectionException $failure): bool
    {
        for ($cause = $failure, $depth = 0; $cause instanceof Throwable && $depth < self::CAUSE_DEPTH; $cause = $cause->getPrevious(), $depth++) {
            if (! self::transport($cause)) {
                return false;
            }
            foreach (self::GUZZLE_TIMEOUTS as $timeout) {
                if (is_a($cause, $timeout)) {
                    return true;
                }
            }
            if (method_exists($cause, 'getHandlerContext')) {
                $context = $cause->getHandlerContext();
                if (is_array($context) && ($context['errno'] ?? null) === 28) {
                    return true;
                }
            }
            if (str_starts_with($cause->getMessage(), 'cURL error 28:') || str_ends_with($cause->getMessage(), ' failed (cURL error 28).')) {
                return true;
            }
        }

        return false;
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

    /**
     * A streamed step's cancel check between chunks (G-285's flag, read
     * through the ledger), at most once per CANCEL_POLL_SECONDS so a fast
     * stream does not read the durable store on every chunk.
     */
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
