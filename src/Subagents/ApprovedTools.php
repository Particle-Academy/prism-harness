<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Closure;
use Generator;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Exceptions\PolicyCheckFailed;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\ToolResultRuns;
use Prism\Harness\Tools\DelegatingTool;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\TelemetryOperation;
use Prism\Prism\Events\Telemetry\GenerationStarted;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ArtifactEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Telemetry\ContextStack;
use Prism\Prism\Telemetry\Telemetry;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;
use WeakMap;

/**
 * Core resolves approvals before HTTP, potentially expanding input after our
 * bound. Reuse its resolver before admission and persist the merge first.
 * This protected core seam is exercised on the minimum and current versions.
 *
 * RECORD, THEN ANNOUNCE. Core reports each call it runs with a ToolInvoked
 * telemetry event, synchronously, after the call ran and before anything is
 * recorded. A listener that ends the process there (a time limit, out of
 * memory, a killed worker) would lose the result of a call that already ran,
 * and the next resume would run it again. So the resolution runs with no
 * telemetry context visible to core, which then dispatches nothing; each
 * report core would have sent is collected here instead, and sent only once
 * the results are recorded.
 *
 * The reports go out under the telemetry context of the run's NEXT generation
 * (the one the results are sent in), so a tracer that builds tool spans only
 * inside an open generation keeps them. They are handed to that generation
 * only for the length of the run's own call ({@see self::arm()}), never while
 * the host has control, so no other generation (the host's own, another
 * session's) can take them. When no generation takes them, they go out under
 * a bare context of their own. Each is dispatched
 * on its own: a listener that throws is reported, never thrown, and costs no
 * other call its event.
 *
 * Call {@see self::arm()} immediately before the next generation call and
 * {@see self::announce()} right after it returns or fails, in a `finally`.
 */
final class ApprovedTools
{
    /** What a call reads that may not run: no started row could be written for it. */
    public const NOT_OPEN = 'Not run: this call is not the one that was approved, or it is no longer open.';

    use CallsTools {
        executeToolCall as private coreExecuteToolCall;
        failedToolExecution as private coreFailedToolExecution;
    }

    /**
     * Asked right before an approved call runs, while core's resolver
     * works. Static because core's executeToolCall() is.
     *
     * @var (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null
     */
    private static ?Closure $starter = null;

    /**
     * The approved call that runs next, and the run that stored its start.
     * The gate in front of its tool lets this call through, once
     * ({@see self::takePass()}).
     *
     * @var array{run: string, call: ToolCall}|null
     */
    private static ?array $pass = null;

    /** What ended a run before one of its approved calls started: that call still waits. */
    private static ?Throwable $stopped = null;

    /** @var list<ResolutionAnnouncement> resolutions in progress, innermost last */
    private static array $resolving = [];

    /**
     * Recorded resolutions whose run's own generation call is in progress,
     * innermost last, each with the telemetry stack depth it was armed at.
     *
     * @var list<array{ResolutionAnnouncement, int}>
     */
    private static array $armed = [];

    /** @var WeakMap<object, true>|null */
    private static ?WeakMap $listening = null;

    private ?ResolutionAnnouncement $announcement = null;

    /**
     * Resolve the approvals the request carries, record the result message
     * core appends, and return the resolution's events.
     *
     * @param  Closure(list<Message>):void  $record
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started  asked right before an approved call runs, with what tells whether the mode and the policies let it
     * @return list<StreamEvent>
     */
    public function resolve(TextPending|StructuredPending $generation, Closure $record, ?Closure $started = null): array
    {
        return iterator_to_array($this->resolution($generation, $record, $started, false), false);
    }

    /**
     * The same for a stream: what a call returned is stored and given out
     * before the next approved call starts, so a denial given then stops that
     * call, and one the stream is not read to does not start.
     *
     * @param  Closure(list<Message>, ?ToolResultMessage=):void  $record  with a result message: only that is stored, and the rest follows
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started  as for resolve()
     * @return Generator<int, StreamEvent>
     */
    public function resolveOneByOne(TextPending|StructuredPending $generation, Closure $record, ?Closure $started = null): Generator
    {
        yield from $this->resolution($generation, $record, $started, true);
    }

    /**
     * @param  Closure(list<Message>, ?ToolResultMessage=):void  $record
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started
     * @return Generator<int, StreamEvent>
     */
    private function resolution(TextPending|StructuredPending $generation, Closure $record, ?Closure $started, bool $oneByOne): Generator
    {
        $this->announce();
        $request = $generation->toRequest();
        $before = $request->messages();
        if ($request->messages() !== $before) {
            // An earlier step of this run holds a call core sends without its
            // unreadable arguments: core copies that message on every read
            // (see SentHistory). The copy is handed over in its place, so
            // that only a resolution changes the messages below.
            $generation->withMessages($before);
            $request = $generation->toRequest();
        }
        // Consume ONLY the resolution events. Core merges after yielding its
        // results, and a consumer can abandon the generator at any yield: a
        // result is stored before it is given out, with core's merge or, when
        // another call can still start, on its own.
        $events = [];
        $resolved = [];
        $given = [];
        $announcement = new ResolutionAnnouncement(
            $request,
            $generation instanceof StructuredPending ? [TelemetryOperation::Structured] : [TelemetryOperation::Text, TelemetryOperation::Stream],
            $generation->providerKey(),
            $request->model(),
        );
        $this->announcement = $announcement;
        try {
            $gave = false;
            foreach ($this->resolving($request, $announcement, $started) as $event) {
                $events[] = $event;
                if ($event instanceof ToolResultEvent) {
                    $resolved[] = $event->toolResult;
                    $new = $oneByOne && ResolvedApprovals::anotherCanStart($before, $resolved)
                        ? ResolvedApprovals::merged($before, array_slice($resolved, count($given)))
                        : null;
                    $gave = $new !== null;
                    if ($new !== null) {
                        $result = $new[count($new) - 1];
                        assert($result instanceof ToolResultMessage);
                        try {
                            $record([], $result);
                        } catch (RunNotPermitted $parked) {
                            // Stored, and the run ends there.
                            $given = $resolved;

                            throw self::$stopped = $parked;
                        }
                        $given = $resolved;
                    }
                }
                if ($gave) {
                    [$out, $events] = [$events, []];
                    foreach ($out as $ready) {
                        yield $ready;
                    }
                }
            }
        } catch (Throwable $failure) {
            // A tool that throws its own exception (one built
            // withoutErrorHandling()) stops the resolution before core merges
            // anything. The calls resolved before it have run, so their
            // results are recorded first, as one tool result row with only
            // what is new; otherwise the next resume would run them again.
            $partial = ResolvedApprovals::merged($request->messages(), array_slice($resolved, count($given))) ?? ($given === [] ? null : $request->messages());
            if ($partial !== null) {
                try {
                    // A call still waits then, and a new message stored behind
                    // it would end it: that message is not recorded.
                    $record($failure !== self::$stopped && ! $failure instanceof PolicyCheckFailed ? $partial
                        : array_values(array_filter($partial, static fn (Message $message): bool => ! $message instanceof UserMessage)));
                    $generation->withMessages($partial);
                } catch (Throwable $unrecorded) {
                    report($unrecorded);
                }
            }

            // No generation follows a resolution that threw.
            $this->announce();

            throw $failure;
        } finally {
            self::$stopped = null;
        }
        if ($request->messages() !== $before) {
            // Core appends the merged results at the end of the request: each
            // step's results go directly after the step.
            $merged = ToolResultRuns::resultsAfterTheirStep($request->messages());
            $record($merged);
            $generation->withMessages($merged);
        }
        foreach ($events as $event) {
            yield $event;
        }
    }

    /**
     * Hand the last resolution's reports to the generation the run's next
     * call starts. Call it immediately before that call, with nothing between
     * that could return control to the host, and {@see self::announce()}
     * right after the call returns or throws (on a stream, at its first
     * event). Only a generation pushed directly on the telemetry stack as it
     * is now takes them: one something else starts while that generation
     * starts (a listener, say) sits above it and is passed over.
     */
    public function arm(): void
    {
        $announcement = $this->announcement;
        if ($announcement === null || ! $announcement->pending() || ! Telemetry::enabled()) {
            return;
        }
        foreach (self::$armed as [$armed]) {
            if ($armed === $announcement) {
                return;
            }
        }
        self::listen();
        self::$armed[] = [$announcement, ContextDepth::of(Telemetry::stack())];
    }

    /**
     * Send what the last resolution has not sent yet, under a bare context.
     * A no-op once its generation has taken the reports.
     */
    public function announce(): void
    {
        $announcement = $this->announcement;
        if ($announcement === null) {
            return;
        }
        $this->announcement = null;
        self::disarm($announcement);
        $announcement->send();
    }

    /**
     * Core's call of one approved tool, after its write-ahead started row.
     * A call no started row could be written for does not run: it
     * reads the outcome the starter gives it instead, and is reported as
     * failed, unless the application was told with ApprovalNotCarriedOut.
     *
     * @param  array<int, Tool>  $tools
     * @return array{toolResult: ToolResult, events: array<int, mixed>, durationMs: float, failed: bool, failure: ?string}
     */
    protected static function executeToolCall(array $tools, ToolCall $toolCall, string $messageId, bool $deferClassification = false): array
    {
        [$outer, self::$pass] = [self::$pass, null];
        try {
            return Session::whileRunning(static fn (): array => self::startedToolCall($tools, $toolCall, $messageId, $deferClassification));
        } finally {
            // A pass no gate took ends with its call.
            self::$pass = $outer;
        }
    }

    /**
     * The run stored the start of this approved call, which runs next.
     *
     * @internal
     */
    public static function givePass(string $runId, ToolCall $call): void
    {
        self::$pass = ['run' => $runId, 'call' => $call];
    }

    /**
     * The approved call of this tool the run has just started. A second
     * question for it, or one asked for any other call, gets null.
     *
     * @internal
     */
    public static function takePass(string $runId, string $tool): ?ToolCall
    {
        if (self::$pass === null || self::$pass['run'] !== $runId || self::$pass['call']->name !== $tool) {
            return null;
        }
        [$call, self::$pass] = [self::$pass['call'], null];

        return $call;
    }

    /**
     * @param  array<int, Tool>  $tools
     * @return array{toolResult: ToolResult, events: array<int, mixed>, durationMs: float, failed: bool, failure: ?string}
     */
    private static function startedToolCall(array $tools, ToolCall $toolCall, string $messageId, bool $deferClassification): array
    {
        // Before its start is stored: a policy's error leaves the approval open.
        $tool = self::$starter === null ? null : self::toolOf($tools, $toolCall);
        $admitted = $tool?->admitsCall($toolCall->arguments()) ?? true;
        try {
            $outcome = self::$starter === null ? null : (self::$starter)($toolCall, static fn (): bool => $admitted && ($tool?->stillAdmitsCall() ?? true));
        } catch (Throwable $stopped) {
            // The run was stopped, or its start could not be stored: a lock
            // the database did not give, say.
            $tool?->dropsCall();

            throw self::$stopped = $stopped;
        }
        $announcement = self::$resolving[array_key_last(self::$resolving) ?? -1] ?? null;
        if ($outcome !== null) {
            $tool?->dropsCall();
            $text = $outcome instanceof ApprovalNotCarriedOut ? $outcome->result : $outcome;
            $refused = new ToolResult($toolCall->id, $toolCall->name, $toolCall->argumentsForResult(), $text, $toolCall->resultId);
            if ($announcement !== null && is_string($outcome)) {
                $announcement->invocations[] = ['call' => $toolCall, 'result' => $refused, 'durationMs' => 0.0, 'failed' => true, 'failure' => 'tool_error'];
            }

            return ['toolResult' => $refused, 'events' => [new ToolResultEvent(id: EventID::generate(), timestamp: time(),
                toolResult: $refused, messageId: $messageId, success: false, error: $text)],
                'durationMs' => 0.0, 'failed' => true, 'failure' => 'tool_error'];
        }

        if ($announcement === null) {
            return self::coreExecuteToolCall($tools, $toolCall, $messageId, $deferClassification);
        }
        $announcement->executing++;
        $startedAt = microtime(true);
        try {
            $result = self::coreExecuteToolCall($tools, $toolCall, $messageId, $deferClassification);
        } catch (Throwable $failure) {
            $announcement->invocations[] = ['call' => $toolCall, 'result' => null,
                'durationMs' => (microtime(true) - $startedAt) * 1000, 'failed' => true, 'failure' => self::toolExceptionKind($failure)];

            throw $failure;
        } finally {
            $announcement->executing--;
        }
        $announcement->invocations[] = ['call' => $toolCall, 'result' => $result['toolResult'],
            'durationMs' => $result['durationMs'], 'failed' => $result['failed'], 'failure' => $result['failure']];

        return $result;
    }

    /**
     * Core's refusal of an approved call whose stored arguments cannot be run.
     * Core reports it without its arguments, with the refusal's kind when it
     * has one; collected the same way. A failure inside a running tool is
     * that tool's own, and {@see self::executeToolCall()} collects it.
     *
     * @return array{toolResult: ToolResult, events: array<int, ToolResultEvent|ArtifactEvent>, durationMs: float, failed: bool, failure: ?string}
     */
    protected static function failedToolExecution(ToolCall $toolCall, PrismException $failure, string $messageId, float $startedAt): array
    {
        $result = self::coreFailedToolExecution($toolCall, $failure, $messageId, $startedAt);
        $announcement = self::$resolving[array_key_last(self::$resolving) ?? -1] ?? null;
        if ($announcement !== null && $announcement->executing === 0) {
            $announcement->invocations[] = ['call' => $toolCall, 'result' => $result['toolResult'],
                'durationMs' => $result['durationMs'], 'failed' => true,
                'failure' => self::refusalKind($announcement->request, $toolCall) ?? $result['failure']];
        }

        return $result;
    }

    /**
     * The tool core gives the call to. Null when core refuses the call before
     * it reaches a tool: its arguments cannot be read, or no tool has its name.
     *
     * @param  array<int, Tool>  $tools
     */
    private static function toolOf(array $tools, ToolCall $toolCall): ?DelegatingTool
    {
        if ($toolCall->hasMalformedArguments()) {
            return null;
        }
        $named = array_values(array_filter($tools, static fn (Tool $tool): bool => $tool->name() === $toolCall->name));

        return count($named) === 1 && $named[0] instanceof DelegatingTool ? $named[0] : null;
    }

    /** The kind core gives the refusal of this stored call, when it gives one. */
    private static function refusalKind(TextRequest|StructuredRequest $request, ToolCall $refused): ?string
    {
        $messages = $request->messages();
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $message = $messages[$i];
            if (! $message instanceof AssistantMessage || $message->toolCalls === []) {
                continue;
            }
            foreach ($message->toolCalls as $call) {
                if ($call->id !== $refused->id) {
                    continue;
                }
                $approval = null;
                foreach ($message->toolApprovalRequests as $candidate) {
                    if ($candidate->toolCallId === $call->id) {
                        $approval = $candidate;
                    }
                }
                foreach ($request->tools() as $tool) {
                    if ($tool->name() === $call->name) {
                        return self::storedArgumentsRefusal($tool, $call, $approval)['kind'] ?? null;
                    }
                }
            }

            return null;
        }

        return null;
    }

    private static function disarm(ResolutionAnnouncement $announcement): void
    {
        self::$armed = array_values(array_filter(self::$armed,
            static fn (array $armed): bool => $armed[0] !== $announcement));
    }

    /** Listen, once per dispatcher, for the generation an armed resolution's results are sent in. */
    private static function listen(): void
    {
        $events = app('events');
        self::$listening ??= new WeakMap;
        if (isset(self::$listening[$events])) {
            return;
        }
        self::$listening[$events] = true;
        $events->listen(GenerationStarted::class, static function (GenerationStarted $event): void {
            $stack = Telemetry::stack();
            if ($stack->current() !== $event->context) {
                return;
            }
            $depth = ContextDepth::of($stack);
            for ($i = count(self::$armed) - 1; $i >= 0; $i--) {
                [$announcement, $armedAt] = self::$armed[$i];
                if ($depth === $armedAt + 1 && $announcement->belongsTo($event->context)) {
                    self::disarm($announcement);
                    $announcement->send($event->context);

                    return;
                }
            }
        });
    }

    /**
     * Core's resolver, one event at a time. What it needs around it is there
     * only while it works, never while its reader has an event.
     *
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started
     * @return Generator<int, StreamEvent>
     */
    private function resolving(TextRequest|StructuredRequest $request, ResolutionAnnouncement $announcement, ?Closure $started): Generator
    {
        $resolver = $this->resolveToolApprovalsAndYieldEvents($request, EventID::generate());
        self::advance($resolver->rewind(...), $announcement, $started);
        while ($resolver->valid()) {
            yield $resolver->current();
            self::advance($resolver->next(...), $announcement, $started);
        }
    }

    /**
     * Take core's resolver to its next event with no telemetry context visible
     * to it; the reports it would have dispatched are collected by
     * {@see self::executeToolCall()} and {@see self::failedToolExecution()}.
     *
     * @param  Closure(): void  $advance
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started
     */
    private static function advance(Closure $advance, ResolutionAnnouncement $announcement, ?Closure $started): void
    {
        $outer = self::$starter;
        self::$starter = $started;
        $previous = Telemetry::enabled() ? app(ContextStack::class) : null;
        if ($previous !== null) {
            app()->instance(ContextStack::class, new ContextStack);
        }
        self::$resolving[] = $announcement;
        try {
            $advance();
        } finally {
            self::$starter = $outer;
            self::$resolving = array_values(array_filter(self::$resolving,
                static fn (ResolutionAnnouncement $resolving): bool => $resolving !== $announcement));
            if ($previous !== null) {
                app()->instance(ContextStack::class, $previous);
            }
        }
    }
}
