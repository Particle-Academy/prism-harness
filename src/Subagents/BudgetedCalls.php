<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Closure;
use Generator;
use Illuminate\Support\Collection;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Fallback\FallbackPlan;
use Prism\Harness\Support\BlankTurns;
use Prism\Harness\Support\CallPairing;
use Prism\Harness\Support\PairingFormat;
use Prism\Harness\Support\RunHooks;
use Prism\Harness\Support\StepCallIds;
use Prism\Harness\Support\StepDeadline;
use Prism\Harness\Support\StepGate;
use Prism\Harness\Support\ToolCallArguments;
use Prism\Harness\Support\TurnCallIds;
use Prism\Harness\Tools\PendingTools;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\StreamCollector;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\ResponseBuilder as StructuredBuilder;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\ResponseBuilder as TextBuilder;
use Prism\Prism\Text\Step;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;
use Throwable;

/** Only capped runs take this path; core still assembles each call's messages. */
final readonly class BudgetedCalls
{
    /** @param ?float $stepDeadline the requested deadline of each model step (G-430), before the run's remaining time cuts it */
    public function __construct(private CallBudget $price, private ?float $stepDeadline = null) {}

    /** @param Closure(TextResponse):void $record
     * @param  Closure(list<Message>):void  $resolved
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started  asked right before an approved call runs: null runs it, a text refuses it
     */
    public function text(TextPending $generation, RunContext $run, Closure $record, Closure $resolved, ?Closure $started = null, ?FallbackPlan $fallback = null, ?BlankTurns $blank = null): TextResponse
    {
        $blank ??= BlankTurns::off();
        $continuation = null;
        $builder = new TextBuilder;
        $approved = new ApprovedTools;
        try {
            do {
                // Not the step limit: a run parked on its last step still carries out
                // the stored answers, and the check after them stops it.
                $run->ledger->assertResolutionAvailable($run->budget);
                $approved->resolve($generation, $resolved, $started);
                // No further model step once a newer step on the session waits on approval (round 16).
                // The binding the run is on, and the conversation as it may receive it (G-391.6).
                $fallback?->bind($generation);
                $attempted = [];
                $delivered = false;
                for (; ;) {
                    // Before EVERY attempt, each fallback included: no step once a
                    // newer one waits on approval, or once the run lost its lease.
                    RunHooks::beforeModelStep($run);
                    if (! $delivered) {
                        // A person's injected messages and a skill's activated tools (G-391.4), once per step.
                        RunHooks::beforeRequest($run, $generation);
                        $delivered = true;
                    }
                    $generation->withMaxSteps(1)->withMaxTokens($this->price->maxOutputTokens);
                    $deadline = StepDeadline::start($this->stepDeadline, $run, $generation);
                    $request = $generation->toRequest();
                    $binding = $fallback?->current();
                    if ($binding !== null) {
                        $attempted[] = $binding;
                    }
                    // Each binding is priced at its own rates, and every attempt is
                    // reserved and settled on the run's one ledger (G-391.6).
                    $price = $binding === null ? $this->price : ($fallback->priceFor($binding) ?? $this->price);
                    [$reservation, $call] = $this->reserve($run, $request, 'text', $generation->provider(), $price);
                    $usage = null;
                    $billing = [];
                    $outcome = 'failed';
                    $retry = false;
                    try {
                        $run->ledger->recordSteps(1);
                        // The resolution's reports go to THIS call's generation, and only it.
                        $approved->arm();
                        $before = RunHooks::callsStarted($run);
                        // Core runs the step's ungated calls inside it (their journal, round 16).
                        $generating = RunHooks::generating($run);
                        try {
                            try {
                                $response = $generation->asText();
                            } catch (Throwable $failure) {
                                throw $deadline->failure($failure, $run) ?? $failure;
                            } finally {
                                $generating();
                                $approved->announce();
                            }
                        } catch (Throwable $failure) {
                            if ($fallback === null || $fallback->next($failure, $generation, $attempted,
                                RunHooks::callsStarted($run) !== $before || FallbackPlan::uncountedDispatch($request->tools(), $failure) || $run->ledger->cancelRequested()) === null) {
                                throw $failure;
                            }
                            $retry = true;
                        }
                        if (! $retry) {
                            if ($fallback !== null) {
                                $response = $fallback->tagText($response, $binding);
                                $fallback->answered($binding, $response->meta->rateLimits);
                            }
                            $usage = $response->usage;
                            $billing = $response->additionalContent;
                            $outcome = 'completed';
                            // Prism::fake may omit steps. Real handlers supply one per call.
                            if ($response->steps->isEmpty()) {
                                $builder->addStep(new Step($response->text, $response->finishReason, $response->toolCalls,
                                    $response->toolResults, [], $response->usage, $response->meta, $request->messages(),
                                    $request->systemPrompts(), $response->additionalContent, $response->raw));
                            } else {
                                foreach ($response->steps as $step) {
                                    $builder->addStep($step);
                                }
                            }
                            $combined = $builder->toResponse();
                            // A blank end_turn (G-391.3): the blank turn is kept, flagged,
                            // and the run asks again only within its bounds.
                            $continuation = $blank->after(BlankTurns::isBlank($response->finishReason, $response->text, $response->toolCalls,
                                $response->additionalContent), BlankTurns::lastAssistant($combined->messages), $run);
                            $generation->withMessages($continuation === null ? $combined->messages->all()
                                : $blank->continueWith($combined->messages->all(), $continuation));
                        }
                    } finally {
                        $this->settle($run, $reservation, $call, $usage, $outcome, additionalContent: $billing, price: $price);
                    }
                    if (! $retry) {
                        break;
                    }
                }
            } while ($continuation !== null || (($this->continues($response->finishReason, $response->toolCalls, $response->toolResults, CallPairing::endsWithCalls($response))
                || ($response->finishReason === FinishReason::Stop && $response->toolCalls === [] && RunHooks::moreInput($run)))
                && $run->ledger->steps() < $run->budget->maxSteps));

            return $combined;
        } finally {
            // The resolution's reports, if its generation never took them.
            $approved->announce();
            // Includes completed calls when admission refuses the NEXT call.
            if ($builder->steps->isNotEmpty()) {
                $final = $builder->toResponse();
                // The run's last turn, rebuilt here: flagged when it ended blank.
                $blank->flagFinal($final->messages);
                $record($final);
            }
        }
    }

    /** @param Closure(StructuredResponse):void $record
     * @param  Closure(list<Message>):void  $resolved
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started  asked right before an approved call runs: null runs it, a text refuses it
     */
    public function structured(StructuredPending $generation, RunContext $run, Closure $record, Closure $resolved, ?Closure $started = null, ?FallbackPlan $fallback = null, ?BlankTurns $blank = null): StructuredResponse
    {
        $blank ??= BlankTurns::off();
        $continuation = null;
        $builder = new StructuredBuilder;
        $approved = new ApprovedTools;
        try {
            do {
                // Not the step limit: a run parked on its last step still carries out
                // the stored answers, and the check after them stops it.
                $run->ledger->assertResolutionAvailable($run->budget);
                $approved->resolve($generation, $resolved, $started);
                // No further model step once a newer step on the session waits on approval (round 16).
                // The binding the run is on, and the conversation as it may receive it (G-391.6).
                $fallback?->bind($generation);
                $attempted = [];
                $delivered = false;
                for (; ;) {
                    // Before EVERY attempt, each fallback included: no step once a
                    // newer one waits on approval, or once the run lost its lease.
                    RunHooks::beforeModelStep($run);
                    if (! $delivered) {
                        // A person's injected messages and a skill's activated tools (G-391.4), once per step.
                        RunHooks::beforeRequest($run, $generation);
                        $delivered = true;
                    }
                    $generation->withMaxSteps(1)->withMaxTokens($this->price->maxOutputTokens);
                    $deadline = StepDeadline::start($this->stepDeadline, $run, $generation);
                    $request = $generation->toRequest();
                    $binding = $fallback?->current();
                    if ($binding !== null) {
                        $attempted[] = $binding;
                    }
                    // Each binding is priced at its own rates, and every attempt is
                    // reserved and settled on the run's one ledger (G-391.6).
                    $price = $binding === null ? $this->price : ($fallback->priceFor($binding) ?? $this->price);
                    [$reservation, $call] = $this->reserve($run, $request, 'structured', $generation->provider(), $price);
                    $usage = null;
                    $billing = [];
                    $outcome = 'failed';
                    $retry = false;
                    try {
                        $run->ledger->recordSteps(1);
                        // The resolution's reports go to THIS call's generation, and only it.
                        $approved->arm();
                        $before = RunHooks::callsStarted($run);
                        // Core runs the step's ungated calls inside it (their journal, round 16).
                        $generating = RunHooks::generating($run);
                        try {
                            try {
                                $response = $generation->asStructured();
                            } catch (Throwable $failure) {
                                throw $deadline->failure($failure, $run) ?? $failure;
                            } finally {
                                $generating();
                                $approved->announce();
                            }
                        } catch (Throwable $failure) {
                            if ($fallback === null || $fallback->next($failure, $generation, $attempted,
                                RunHooks::callsStarted($run) !== $before || FallbackPlan::uncountedDispatch($request->tools(), $failure) || $run->ledger->cancelRequested()) === null) {
                                throw $failure;
                            }
                            $retry = true;
                        }
                        if (! $retry) {
                            if ($fallback !== null) {
                                $response = $fallback->tagStructured($response, $binding);
                                $fallback->answered($binding, $response->meta->rateLimits);
                            }
                            $usage = $response->usage;
                            $billing = $response->additionalContent;
                            $outcome = 'completed';
                            if ($response->steps->isEmpty()) {
                                $messages = [...$request->messages(), new AssistantMessage($response->text, $response->toolCalls, $response->additionalContent)];
                                if ($response->toolResults !== []) {
                                    $messages[] = new ToolResultMessage($response->toolResults);
                                }
                                $builder->addStep(new StructuredStep(text: $response->text, finishReason: $response->finishReason,
                                    usage: $response->usage, meta: $response->meta, messages: $messages, systemPrompts: $request->systemPrompts(),
                                    structured: $response->structured ?? [], toolCalls: $response->toolCalls, toolResults: $response->toolResults,
                                    additionalContent: $response->additionalContent, raw: $response->raw));
                            } else {
                                foreach ($response->steps as $step) {
                                    $builder->addStep($step);
                                }
                            }
                            // Continuation uses core's step messages and its actual tool
                            // results, not a fresh user prompt or another tool execution.
                            $last = $builder->steps->last();
                            if ($last !== null) {
                                $messages = $last->messages;
                                // Providers differ on whether the last step includes its
                                // assistant/results. Append only the missing objects.
                                $tail = end($messages);
                                if (! $tail instanceof ToolResultMessage && $response->toolResults !== []) {
                                    if (! $tail instanceof AssistantMessage) {
                                        $messages[] = new AssistantMessage($last->text, $last->toolCalls, $last->additionalContent,
                                            $last->toolApprovalRequests);
                                    }
                                    $messages[] = new ToolResultMessage($last->toolResults);
                                }
                                // A blank end_turn (G-391.3): the blank turn is kept (its own
                                // assistant message, added when the step did not carry one),
                                // flagged, and the run asks again only within its bounds.
                                $continuation = null;
                                if (BlankTurns::isBlank($response->finishReason, $response->text, $response->toolCalls, $response->additionalContent,
                                    $response->structured ?? [])) {
                                    if (! end($messages) instanceof AssistantMessage) {
                                        $messages[] = new AssistantMessage($last->text, [], $last->additionalContent);
                                    }
                                    $continuation = $blank->after(true, BlankTurns::lastAssistant($messages), $run);
                                    if ($continuation !== null) {
                                        $messages = $blank->continueWith(array_values($messages), $continuation);
                                    }
                                } else {
                                    $blank->after(false, null, $run);
                                }
                                $generation->withMessages(array_values($messages));
                            }
                        }
                    } finally {
                        $this->settle($run, $reservation, $call, $usage, $outcome, additionalContent: $billing, price: $price);
                    }
                    if (! $retry) {
                        break;
                    }
                }
            } while ($continuation !== null || ($this->continues($response->finishReason, $response->toolCalls, $response->toolResults, CallPairing::endsWithCalls($response))
                && $run->ledger->steps() < $run->budget->maxSteps));

            return $builder->steps->isEmpty() ? $response : $builder->toResponse();
        } finally {
            // The resolution's reports, if its generation never took them.
            $approved->announce();
            if ($builder->steps->isNotEmpty()) {
                $record($builder->toResponse());
            } elseif (isset($response)) {
                $record($response);
            }
        }
    }

    /**
     * @param  Closure(list<Message>, TextResponse):void  $record  Each completed call's core-built messages.
     * @param  Closure(list<Message>):void  $resolved
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started  asked right before an approved call runs: null runs it, a text refuses it
     * @return Generator<StreamEvent>
     */
    public function stream(TextPending $generation, RunContext $run, Closure $record, Closure $resolved, ?Closure $started = null, ?StepGate $gate = null, ?TurnCallIds $turnIds = null, ?FallbackPlan $fallback = null, ?BlankTurns $blank = null): Generator
    {
        $blank ??= BlankTurns::off();
        $continuation = null;
        $approved = new ApprovedTools;
        try {
            do {
                // Not the step limit: a run parked on its last step still carries out
                // the stored answers, and the check after them stops it.
                $run->ledger->assertResolutionAvailable($run->budget);
                foreach ($approved->resolveOneByOne($generation, $resolved, $started) as $event) {
                    yield $event;
                }
                $fallback?->bind($generation);
                $attempted = [];
                $delivered = false;
                for (; ;) {
                    // Before EVERY attempt, each fallback included: no step once a
                    // newer one waits on approval, or once the run lost its lease.
                    RunHooks::beforeModelStep($run);
                    if (! $delivered) {
                        // A person's injected messages and a skill's activated tools (G-391.4), once per step.
                        RunHooks::beforeRequest($run, $generation);
                        $delivered = true;
                    }
                    $generation->withMaxSteps(1)->withMaxTokens($this->price->maxOutputTokens);
                    $deadline = StepDeadline::start($this->stepDeadline, $run, $generation);
                    $request = $generation->toRequest();
                    $binding = $fallback?->current();
                    if ($binding !== null) {
                        $attempted[] = $binding;
                    }
                    $price = $binding === null ? $this->price : ($fallback->priceFor($binding) ?? $this->price);
                    [$reservation, $call] = $this->reserve($run, $request, 'stream', $generation->provider(), $price);
                    $retry = false;
                    // Only an attempt that gave the host NOTHING may be tried again
                    // on another binding (G-391.6).
                    $yielded = false;
                    $before = RunHooks::callsStarted($run);
                    $usage = null;
                    $billing = [];
                    $billingSteps = 0;
                    $billingEnds = 0;
                    $outcome = 'abandoned';
                    $collected = null;
                    $approvals = [];
                    // Reported usage is only final once the stream has ENDED normally
                    // with no error along the way. Decided in `finally`, so a consumer
                    // that stops reading early, or an exception, cannot skip it.
                    $final = false;
                    $failed = false;
                    $counted = true;
                    $failureFinish = null;
                    try {
                        $run->ledger->recordSteps(1);
                        $collector = new StreamCollector($generation->asStream(), null,
                            function (mixed $pending, Collection $messages, TextResponse $response) use (&$collected): void {
                                $collected = ['messages' => $messages->all(), 'response' => $response];
                            });
                        // The resolution's reports go to THIS stream's generation, which starts on
                        // the first advance; they are sent before any event reaches the host.
                        $approved->arm();
                        $generating = RunHooks::generating($run);
                        // What this step has delivered so far, for a refusal mid-stream (G-430).
                        $partial = '';
                        $polled = -INF;
                        $stoppable = true;
                        $stepIds = [];
                        $offered = StepCallIds::offeredBy($generation);
                        $byName = PairingFormat::byName($generation->providerKey());
                        try {
                            foreach ($collector->collect() as $event) {
                                $approved->announce();
                                // An event kept back counts as given to the host: the
                                // step has begun, and is not asked again elsewhere.
                                $yielded = true;
                                StepCallIds::observe($event, $stepIds, $offered, $gate, $byName);
                                if ($turnIds?->observe($event, $byName, $gate) === true) {
                                    continue;
                                }
                                if ($event instanceof TextDeltaEvent) {
                                    $partial .= $event->delta;
                                }
                                if ($event instanceof StepFinishEvent) {
                                    $billingSteps++;
                                    $billing = $event->additionalContent;
                                }
                                if ($event instanceof StreamEndEvent) {
                                    $billingEnds++;
                                }
                                if (($event instanceof StreamEndEvent || ($event instanceof StepFinishEvent && ! $price->requiresCompleteBilling)) && $event->usage !== null) {
                                    $usage = $event->usage;
                                }
                                // Older cores mark a provider error recoverable and still end
                                // with Stop, so the error event itself is the evidence.
                                // StepFinishEvent has no finish reason before core 0.132, so
                                // the stream's end carries the verdict on every core.
                                if ($event instanceof ErrorEvent || ($event instanceof StreamEndEvent
                                    && in_array($event->finishReason, [FinishReason::Error, FinishReason::Unknown], true))) {
                                    $failed = true;
                                    if ($event instanceof ErrorEvent) {
                                        $failureFinish = FinishReason::Error;
                                    } elseif ($failureFinish !== FinishReason::Error) {
                                        $failureFinish = $event->finishReason;
                                    }
                                }
                                // A stream end without usage is core saying the call's total is
                                // unknown (no final usage arrived). An earlier step's partial
                                // usage is evidence, not the cost: never price it.
                                // When the step ends on tool calls the reply is whole all the
                                // same: its calls and questions stand, the reserved maximum
                                // is charged.
                                if ($event instanceof StreamEndEvent && $event->usage === null) {
                                    $counted = false;
                                    if ($event->finishReason !== FinishReason::ToolCalls) {
                                        $failed = true;
                                        $failureFinish ??= FinishReason::Unknown;
                                    }
                                }
                                if ($event instanceof StreamEndEvent) {
                                    $final = ! $failed;
                                }
                                if ($event instanceof ToolApprovalRequestEvent) {
                                    $approvals[] = $event->approvalRequest();
                                }
                                yield PendingTools::shown($event);
                                // A Stop lands within a chunk, not at the step's end (G-430 / G-285).
                                $stoppable = $stoppable && StepDeadline::stoppable($event);
                                if ($stoppable && StepDeadline::cancelledMidStream($run, $polled)) {
                                    throw RunNotPermitted::cancelled()->withPartialText($partial);
                                }
                            }
                            $turnIds?->finish();
                        } catch (Throwable $failure) {
                            // Built in THIS frame, the text set after: never an argument in the trace.
                            throw $deadline->failure($failure, $run, streamed: true)?->withPartialText($partial) ?? $failure;
                        } finally {
                            $generating();
                        }
                        // Read to the end, but not ended normally: a provider error, a
                        // truncated stream, an Error/Unknown finish. Hosts label these.
                        $outcome = $final && ! $failed ? 'completed' : 'failed';
                        if ($collected === null) {
                            return;
                        }
                        $messages = $collected['messages'];
                        $response = $collected['response'];
                        if ($fallback !== null) {
                            $messages = $fallback->tagMessages(array_values($messages), $binding);
                            $fallback->answered($binding, $response->meta->rateLimits);
                        }
                        if ($failed || ! $final) {
                            $approvals = [];
                            [$messages, $response] = $this->refuseFailedStream($messages, $response, $failureFinish ?? FinishReason::Unknown);
                        }
                        // Core's collector does not retain approval events on messages.
                        // Preserve those IDs without rebuilding its text/tool transcript.
                        if ($approvals !== []) {
                            foreach ($messages as $index => $message) {
                                if ($message instanceof AssistantMessage) {
                                    $ids = array_map(fn ($call): string => $call->id, $message->toolCalls);
                                    $pending = array_values(array_filter($approvals, fn ($approval): bool => in_array($approval->toolCallId, $ids, true)));
                                    $messages[$index] = new AssistantMessage($message->content, $message->toolCalls, $message->additionalContent, $pending);
                                }
                            }
                        }
                        // A blank end_turn (G-391.3): the blank turn is recorded, flagged,
                        // with the continuation after it in the same write; the run asks
                        // again only within its bounds.
                        $isBlank = $final && ! $failed && $approvals === []
                            && BlankTurns::isBlank($response->finishReason, $response->text, $response->toolCalls, $response->additionalContent);
                        if ($isBlank && ! end($messages) instanceof AssistantMessage) {
                            // Core's collector keeps no message for a step with nothing
                            // in it: the blank turn is kept, so it is added here.
                            $messages[] = new AssistantMessage($response->text, [], $response->additionalContent);
                        }
                        $continuation = $blank->after($isBlank, $isBlank ? BlankTurns::lastAssistant($messages) : null, $run);
                        $sent = $continuation === null ? [...$request->messages(), ...$messages]
                            : $blank->continueWith([...$request->messages(), ...$messages], $continuation);
                        $record($continuation === null ? $messages : [...$messages, $continuation], $response);
                        $generation->withMessages($sent);
                    } catch (Throwable $failure) {
                        $outcome = 'failed';
                        if ($fallback === null || $fallback->next($failure, $generation, $attempted,
                            $yielded || RunHooks::callsStarted($run) !== $before || FallbackPlan::uncountedDispatch($request->tools(), $failure) || $run->ledger->cancelRequested()) === null) {
                            throw $failure;
                        }
                        $retry = true;
                    } finally {
                        // Anything short of a normal end may have generated output its
                        // reported usage does not cover: charge the reserved maximum.
                        // Every capped request uses maxSteps(1). One StepFinish owns
                        // the provenance; only StreamEnd supplies the final total.
                        $billingComplete = ! $price->requiresCompleteBilling || ($billingSteps === 1 && $billingEnds === 1);
                        $this->settle($run, $reservation, $call, $usage, $outcome, trusted: $final && ! $failed && $counted && $billingComplete,
                            additionalContent: $billing, price: $price);
                    }
                    if (! $retry) {
                        break;
                    }
                }
            } while ($continuation !== null || $final && ! $failed && $approvals === [] && ($this->continues($response->finishReason, $response->toolCalls, $response->toolResults)
                    || ($response->finishReason === FinishReason::Stop && $response->toolCalls === [] && RunHooks::moreInput($run)))
                && $run->ledger->steps() < $run->budget->maxSteps);
        } finally {
            // The resolution's reports, if its generation never took them
            // (a refused admission, a stream dropped before it started).
            $approved->announce();
        }
    }

    /**
     * @param  list<Message>  $messages
     * @return array{list<Message>, TextResponse}
     */
    private function refuseFailedStream(array $messages, TextResponse $response, FinishReason $finish): array
    {
        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage && $message->toolApprovalRequests !== []) {
                $clean = new AssistantMessage($message->content, $message->toolCalls, $message->additionalContent);
                /** @var array<string, mixed> $options */
                $options = $message->providerOptions();
                $clean->withProviderOptions($options);
                if (($stability = $message->cacheStability()) !== null) {
                    $clean->withCacheHint($stability, $message->cacheTtl());
                }
                $messages[$index] = $clean;
            }
        }
        // A call is answered only by a result of its own.
        $answered = CallPairing::answered(CallPairing::ofCalls($response->toolCalls), [CallPairing::ofResults($response->toolResults)]);
        $refused = [];
        foreach (array_values($response->toolCalls) as $at => $call) {
            if (! $answered[$at]) {
                $refused[] = new ToolResult($call->id, $call->name, ToolCallArguments::recordable($call)->arguments(),
                    'Not run: model step failed ('.$finish->value.').', $call->resultId);
            }
        }
        if ($refused !== []) {
            $messages[] = new ToolResultMessage($refused);
        }

        return [$messages, new TextResponse($response->steps, $response->text, $finish,
            $response->toolCalls, [...$response->toolResults, ...$refused], $response->usage,
            $response->meta, collect($messages), $response->additionalContent, $response->raw)];
    }

    /**
     * Price, admit and reserve one call before its request. Shared with the
     * workflow client so the two paths cannot drift (G-348).
     *
     * @internal
     *
     * @param  'text'|'structured'|'stream'  $kind
     * @return array{int, CallReservation}
     */
    public function reserve(RunContext $run, TextRequest|StructuredRequest $request, string $kind, Provider $provider, ?CallBudget $price = null): array
    {
        $callId = bin2hex(random_bytes(16));
        $providerKey = $request->provider() ?? throw new \LogicException('A capped call needs a provider.');
        $model = $request->model();
        $estimate = ($price ?? $this->price)->estimate($request, $provider, $kind);
        $call = new CallReservation($callId, $providerKey, $model, $estimate->worstCaseUsd, $kind, $estimate->diagnostics,
            $estimate->inputTokenBound, $estimate->media, $estimate->mediaUsd);
        $reservation = $run->ledger->reserveCost($run->budget, $call->worstCaseUsd, $run->agent, $run->agentCeilingUsd);
        try {
            $run->observer?->reserving($call, $run);
        } catch (Throwable $failure) {
            $run->ledger->releaseCost($reservation);
            throw RunNotPermitted::refusedByHost($failure);
        }

        return [$reservation, $call];
    }

    /**
     * An untrusted usage is still reported to the observer, but never priced.
     *
     * @internal Shared with the workflow client (G-348).
     *
     * @param  'completed'|'failed'|'abandoned'  $outcome
     * @param  array<string, mixed>  $additionalContent
     */
    public function settle(RunContext $run, int $reservation, CallReservation $call, ?Usage $usage, string $outcome, bool $trusted = true, array $additionalContent = [], ?CallBudget $price = null): void
    {
        $cost = $trusted ? ($price ?? $this->price)->costOf($usage, $additionalContent) : null;
        // Unit-billed media (per page, per minute) is not in token usage. It
        // is charged at what was reserved, since its actual units are unknown.
        if ($cost !== null) {
            $cost += $call->mediaUsd;
        }
        // Actual spend above the reservation means a host inspector lied or a
        // configured rate is wrong (G-391.1). Charge it in full, say so, and
        // refuse the run's further calls rather than reserving low again.
        $overrun = $cost !== null && ($cost > $call->worstCaseUsd * (1 + 1e-9) + 1e-12
            || ($usage !== null && $call->inputTokenBound !== null
                && $usage->promptTokens + ($usage->cacheWriteInputTokens ?? 0) + ($usage->cacheReadInputTokens ?? 0) > $call->inputTokenBound));
        $charged = $run->ledger->chargeReservation($reservation, $cost);
        if ($overrun) {
            $run->ledger->recordOverrun();
        }
        $run->observer?->settled(new CallSettlement($call->callId, $charged, $cost !== null, $usage, $outcome,
            $overrun ? [CallBudgetDiagnostic::BudgetOverrun] : []), $run);
    }

    /**
     * @param  array<ToolCall>  $calls
     * @param  array<ToolResult>  $results
     */
    private function continues(FinishReason $finish, array $calls, array $results, bool $endsWithCalls = true): bool
    {
        // Core 0.123.0's Anthropic stream reports Stop even when maxSteps(1)
        // ends on executed tools; later core reports ToolCalls. Both are allowed
        // by our dependency floor. The pin test checks this real handler seam;
        // complete tool/result pairs, not that finish literal, drive its loop.
        // Ollama reports Stop for a step with tool calls, streamed or not.
        if ((! in_array($finish, $endsWithCalls ? [FinishReason::ToolCalls, FinishReason::Stop] : [FinishReason::ToolCalls], true)) || $calls === []) {
            return false;
        }
        // Every call needs a result of its OWN, matched by position, never
        // by id: a same-id sibling that ran does not answer
        // an approval-required or client-executed call, which waits for its owner.
        if (! CallPairing::allAnswered($calls, $results)) {
            return false;
        }
        // A call that went pending (G-391.6 A) holds the step: the loop takes
        // no further model step until it completes.
        if (PendingTools::anyMarked($results)) {
            return false;
        }

        return true;
    }
}
