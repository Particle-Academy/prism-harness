<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Closure;
use Generator;
use Prism\Harness\Exceptions\PolicyCheckFailed;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\ToolResultRuns;
use Prism\Harness\Tools\DelegatingTool;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

/**
 * Core resolves approvals before HTTP, potentially expanding input after our
 * bound. Reuse its resolver before admission and persist the merge first.
 * This protected core seam is exercised on the minimum and current versions.
 */
final class ApprovedTools
{
    /** What a call reads that may not run: no started row could be written for it. */
    public const NOT_OPEN = 'Not run: this call is not the one that was approved, or it is no longer open.';

    use CallsTools {
        executeToolCall as private coreExecuteToolCall;
    }

    /**
     * Asked right before an approved call runs, while resolve() drains the
     * resolver. Static because core's executeToolCall() is.
     *
     * @var (Closure(ToolCall, Closure(): bool): ?string)|null
     */
    private static ?Closure $starter = null;

    /** The refusal of a run that stopped before one of its approved calls started. */
    private static ?RunNotPermitted $stopped = null;

    /**
     * @param  Closure(list<Message>):void  $record
     * @param  (Closure(ToolCall, Closure(): bool): ?string)|null  $started  asked right before an approved call runs, with what tells whether the mode and the policies let it
     * @return list<StreamEvent>
     */
    public function resolve(TextPending|StructuredPending $generation, Closure $record, ?Closure $started = null): array
    {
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
        // results; exposing them before that merge/writeback could replay a
        // side effect if the consumer abandons the generator at that yield.
        $events = [];
        $outer = self::$starter;
        self::$starter = $started;
        try {
            self::drain($this->resolveToolApprovalsAndYieldEvents($request, EventID::generate()), $events);
        } catch (Throwable $failure) {
            // A tool that throws its own exception (one built
            // withoutErrorHandling()) stops the resolution before core merges
            // anything. The calls resolved before it have run, so their
            // results are recorded first, as one tool result row with only
            // what is new; otherwise the next resume would run them again.
            $resolved = [];
            foreach ($events as $event) {
                if ($event instanceof ToolResultEvent) {
                    $resolved[] = $event->toolResult;
                }
            }
            $partial = ResolvedApprovals::merged($request->messages(), $resolved);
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

            throw $failure;
        } finally {
            self::$starter = $outer;
            self::$stopped = null;
        }
        if ($request->messages() !== $before) {
            // Core appends the merged results at the end of the request: each
            // step's results go directly after the step.
            $merged = ToolResultRuns::resultsAfterTheirStep($request->messages());
            $record($merged);
            $generation->withMessages($merged);
        }

        return $events;
    }

    /**
     * Core's call of one approved tool, after its write-ahead started row.
     *A call no started row could be written for does not run: it
     * reads the outcome the starter gives it instead.
     *
     * @param  array<int, Tool>  $tools
     * @return array{toolResult: ToolResult, events: array<int, mixed>, durationMs: float, failed: bool, failure: ?string}
     */
    protected static function executeToolCall(array $tools, ToolCall $toolCall, string $messageId, bool $deferClassification = false): array
    {
        return Session::whileRunning(static fn (): array => self::startedToolCall($tools, $toolCall, $messageId, $deferClassification));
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
        } catch (RunNotPermitted $stopped) {
            $tool?->dropsCall();

            throw self::$stopped = $stopped;
        }
        if ($outcome !== null) {
            $tool?->dropsCall();
            $refused = new ToolResult($toolCall->id, $toolCall->name, $toolCall->argumentsForResult(), $outcome, $toolCall->resultId);

            return ['toolResult' => $refused, 'events' => [new ToolResultEvent(id: EventID::generate(), timestamp: time(),
                toolResult: $refused, messageId: $messageId, success: false, error: $outcome)],
                'durationMs' => 0.0, 'failed' => true, 'failure' => 'tool_error'];
        }

        return self::coreExecuteToolCall($tools, $toolCall, $messageId, $deferClassification);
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

    /**
     * Collect the resolver's events into $events as they come, so that what
     * was resolved before a failure is still there when the resolver throws.
     *
     * @param  Generator<StreamEvent>  $resolver
     * @param  list<StreamEvent>  $events
     *
     * @param-out list<StreamEvent> $events
     */
    private static function drain(Generator $resolver, array &$events): void
    {
        foreach ($resolver as $event) {
            $events[] = $event;
        }
    }
}
