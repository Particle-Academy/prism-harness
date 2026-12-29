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
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\StreamCollector;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\ResponseBuilder as StructuredBuilder;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\ResponseBuilder as TextBuilder;
use Prism\Prism\Text\Step;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

/** One-call step admission for explicit/shared trees; pricing stays in BudgetedCalls. */
final readonly class StepCalls
{
    /** @param ?float $stepDeadline the requested deadline of each model step (G-430), before the run's remaining time cuts it */
    public function __construct(private ?float $stepDeadline = null) {}

    /** @param Closure(TextResponse):void $record
     * @param  Closure(list<Message>):void  $resolved
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started  asked right before an approved call runs: null runs it, a text refuses it
     */
    public function text(TextPending $generation, RunContext $run, Closure $record, Closure $resolved, ?Closure $started = null, ?StepSpend $spend = null, ?FallbackPlan $fallback = null, ?BlankTurns $blank = null): TextResponse
    {
        $blank ??= BlankTurns::off();
        $continuation = null;
        $this->assertUncapped($run);
        $spend ??= new StepSpend($run->ledger);
        $builder = new TextBuilder;
        $approved = new ApprovedTools;
        try {
            do {
                // Not the step limit: a run parked on its last step still carries out
                // the stored answers, and the check after them stops it.
                $run->ledger->assertResolutionAvailable($run->budget);
                $approved->resolve($generation, $resolved, $started);
                // The binding the run is on, and the conversation as it may receive it (G-391.6).
                $fallback?->bind($generation);
                $attempted = [];
                $delivered = false;
                for (; ;) {
                    // No further model step once a newer step on the session waits on approval (round 16),
                    // nor once the run lost its lease: before EVERY attempt, each fallback included.
                    RunHooks::beforeModelStep($run);
                    // A resolved approval may itself delegate and consume the remainder.
                    // Every attempt is admitted and counted: a fallback never resets a budget (G-391.6).
                    $run->ledger->assertCallAvailable($run->budget);
                    if (! $delivered) {
                        // A person's injected messages and a skill's activated tools (G-391.4), once per step.
                        RunHooks::beforeRequest($run, $generation);
                        $delivered = true;
                    }
                    $generation->withMaxSteps(1);
                    $deadline = StepDeadline::start($this->stepDeadline, $run, $generation);
                    $request = $generation->toRequest();
                    $run->ledger->recordSteps(1);
                    $spend->asked();
                    // The resolution's reports go to THIS call's generation, and only it.
                    $approved->arm();
                    $binding = $fallback?->current();
                    if ($binding !== null) {
                        $attempted[] = $binding;
                    }
                    $before = RunHooks::callsStarted($run);
                    // Core runs the step's ungated calls inside it (their journal, round 16).
                    $generating = RunHooks::generating($run);
                    try {
                        try {
                            $response = $generation->asText();
                        } catch (Throwable $failure) {
                            $spend->failed($failure);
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

                        continue;
                    }

                    break;
                }
                $spend->answered($response->usage->cost, $response->steps);
                if ($fallback !== null) {
                    $response = $fallback->tagText($response, $binding);
                    $fallback->answered($binding, $response->meta->rateLimits);
                }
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
            } while ($continuation !== null || (($this->continues($response->finishReason, $response->toolCalls, $response->toolResults, CallPairing::endsWithCalls($response))
                || ($response->finishReason === FinishReason::Stop && $response->toolCalls === [] && RunHooks::moreInput($run)))
                && $run->ledger->steps() < $run->budget->maxSteps));

            return $combined;
        } catch (Throwable $failure) {
            $spend->failed($failure);

            throw $failure;
        } finally {
            $spend->record();
            // The resolution's reports, if its generation never took them.
            $approved->announce();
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
     * @param  bool  $carriesOut  whether this turn runs the approved calls of the conversation
     */
    public function structured(StructuredPending $generation, RunContext $run, Closure $record, Closure $resolved, ?Closure $started = null, ?StepSpend $spend = null, ?FallbackPlan $fallback = null, ?BlankTurns $blank = null, bool $carriesOut = true): StructuredResponse
    {
        $blank ??= BlankTurns::off();
        $continuation = null;
        $this->assertUncapped($run);
        $spend ??= new StepSpend($run->ledger);
        $builder = new StructuredBuilder;
        // A response that came back with no steps of its own is kept as it
        // came, when it is the only one: rebuilding it would re-decode a text
        // the provider already declined to read as a document.
        $single = null;
        $approved = new ApprovedTools;
        try {
            do {
                // Not the step limit: a run parked on its last step still carries out
                // the stored answers, and the check after them stops it.
                $run->ledger->assertResolutionAvailable($run->budget);
                if ($carriesOut) {
                    $approved->resolve($generation, $resolved, $started);
                }
                $fallback?->bind($generation);
                $attempted = [];
                $delivered = false;
                for (; ;) {
                    // No further model step once a newer step on the session waits on approval (round 16),
                    // nor once the run lost its lease: before EVERY attempt, each fallback included.
                    RunHooks::beforeModelStep($run);
                    // A resolved approval may itself delegate and consume the remainder.
                    // Every attempt is admitted and counted: a fallback never resets a budget (G-391.6).
                    $run->ledger->assertCallAvailable($run->budget);
                    if (! $delivered) {
                        // A person's injected messages and a skill's activated tools (G-391.4), once per step.
                        RunHooks::beforeRequest($run, $generation);
                        $delivered = true;
                    }
                    $generation->withMaxSteps(1);
                    $deadline = StepDeadline::start($this->stepDeadline, $run, $generation);
                    $request = $generation->toRequest();
                    $run->ledger->recordSteps(1);
                    $spend->asked();
                    // The resolution's reports go to THIS call's generation, and only it.
                    $approved->arm();
                    $binding = $fallback?->current();
                    if ($binding !== null) {
                        $attempted[] = $binding;
                    }
                    $before = RunHooks::callsStarted($run);
                    // Core runs the step's ungated calls inside it (their journal, round 16).
                    $generating = RunHooks::generating($run);
                    try {
                        try {
                            $response = $generation->asStructured();
                        } catch (Throwable $failure) {
                            $spend->failed($failure);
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

                        continue;
                    }

                    break;
                }
                $spend->answered($response->usage->cost, $response->steps);
                if ($fallback !== null) {
                    $response = $fallback->tagStructured($response, $binding);
                    $fallback->answered($binding, $response->meta->rateLimits);
                }
                $single = $builder->steps->isEmpty() && $response->steps->isEmpty() ? $response : null;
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
                $last = $builder->steps->last();
                if ($last !== null) {
                    $messages = $last->messages;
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
            } while ($continuation !== null || ($this->continues($response->finishReason, $response->toolCalls, $response->toolResults, CallPairing::endsWithCalls($response))
                && $run->ledger->steps() < $run->budget->maxSteps));

            return $builder->steps->isEmpty() ? $response : ($single !== null && $builder->steps->count() === 1 ? $single : $builder->toResponse());
        } catch (Throwable $failure) {
            $spend->failed($failure);

            throw $failure;
        } finally {
            $spend->record();
            // The resolution's reports, if its generation never took them.
            $approved->announce();
            if ($single !== null && $builder->steps->count() === 1) {
                $record($single);
            } elseif ($builder->steps->isNotEmpty()) {
                $record($builder->toResponse());
            } elseif (isset($response)) {
                $record($response);
            }
        }
    }

    /**
     * @param  Closure(list<Message>, TextResponse):void  $record
     * @param  Closure(list<Message>):void  $resolved
     * @param  (Closure(ToolCall, Closure(): bool): (ApprovalNotCarriedOut|string|null))|null  $started  asked right before an approved call runs: null runs it, a text refuses it
     * @return Generator<StreamEvent>
     */
    public function stream(TextPending $generation, RunContext $run, Closure $record, Closure $resolved, ?Closure $started = null, ?StepGate $gate = null, ?TurnCallIds $turnIds = null, ?FallbackPlan $fallback = null, ?BlankTurns $blank = null): Generator
    {
        $blank ??= BlankTurns::off();
        $continuation = null;
        $this->assertUncapped($run);
        $spend = new StepSpend($run->ledger);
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
                    RunHooks::beforeModelStep($run);
                    $run->ledger->assertCallAvailable($run->budget);
                    if (! $delivered) {
                        // A person's injected messages and a skill's activated tools (G-391.4), once per step.
                        RunHooks::beforeRequest($run, $generation);
                        $delivered = true;
                    }
                    $generation->withMaxSteps(1);
                    $deadline = StepDeadline::start($this->stepDeadline, $run, $generation);
                    $request = $generation->toRequest();
                    $collected = null;
                    $approvals = [];
                    $final = false;
                    $failed = false;
                    $failureFinish = null;
                    $run->ledger->recordSteps(1);
                    $spend->asked();
                    $binding = $fallback?->current();
                    if ($binding !== null) {
                        $attempted[] = $binding;
                    }
                    $before = RunHooks::callsStarted($run);
                    // Only an attempt that gave the host NOTHING may be tried
                    // again on another binding (G-391.6).
                    $yielded = false;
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
                        try {
                            foreach ($collector->collect() as $event) {
                                $approved->announce();
                                $spend->replied();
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
                                if ($event instanceof ErrorEvent) {
                                    $failed = true;
                                    $failureFinish = FinishReason::Error;
                                } elseif ($event instanceof StreamEndEvent) {
                                    if (in_array($event->finishReason, [FinishReason::Error, FinishReason::Unknown], true)
                                        || ($event->usage === null && $event->finishReason !== FinishReason::ToolCalls)) {
                                        $failed = true;
                                        $failureFinish ??= $event->finishReason === FinishReason::Error
                                            ? FinishReason::Error : FinishReason::Unknown;
                                    }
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
                            $spend->failed($failure);
                            // Built in THIS frame, the text set after: never an argument in the trace.
                            throw $deadline->failure($failure, $run, streamed: true)?->withPartialText($partial) ?? $failure;
                        } finally {
                            $generating();
                        }
                    } catch (Throwable $failure) {
                        if ($fallback === null || $fallback->next($failure, $generation, $attempted,
                            $yielded || RunHooks::callsStarted($run) !== $before || FallbackPlan::uncountedDispatch($request->tools(), $failure) || $run->ledger->cancelRequested()) === null) {
                            throw $failure;
                        }

                        continue;
                    }

                    break;
                }
                if ($collected === null) {
                    return;
                }
                $messages = $collected['messages'];
                $response = $collected['response'];
                if ($fallback !== null) {
                    $messages = $fallback->tagMessages(array_values($messages), $binding);
                    $fallback->answered($binding, $response->meta->rateLimits);
                }
                if ($final) {
                    $spend->answered($response->usage->cost, $response->steps);
                }
                if ($failed || ! $final) {
                    $approvals = [];
                    [$messages, $response] = $this->refuseFailedStream($messages, $response, $failureFinish ?? FinishReason::Unknown);
                }
                if ($approvals !== []) {
                    foreach ($messages as $index => $message) {
                        if ($message instanceof AssistantMessage) {
                            $ids = array_map(fn (ToolCall $call): string => $call->id, $message->toolCalls);
                            $pending = array_values(array_filter($approvals, fn (ToolApprovalRequest $approval): bool => in_array($approval->toolCallId, $ids, true)));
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
            } while ($continuation !== null || $final && ! $failed && $approvals === []
                && ($this->continues($response->finishReason, $response->toolCalls, $response->toolResults)
                    || ($response->finishReason === FinishReason::Stop && $response->toolCalls === [] && RunHooks::moreInput($run)))
                && $run->ledger->steps() < $run->budget->maxSteps);
        } catch (Throwable $failure) {
            $spend->failed($failure);

            throw $failure;
        } finally {
            $spend->record();
            // The resolution's reports, if its generation never took them
            // (a refused admission, a stream dropped before it started).
            $approved->announce();
        }
    }

    /** @param list<Message> $messages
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

    private function assertUncapped(RunContext $run): void
    {
        if ($run->capped() || $run->observer !== null
            || $run->ledger->inheritCostObserver(null) !== null) {
            throw RunNotPermitted::callBudget('step_only_requires_uncapped_tree');
        }
    }

    /** @param list<ToolCall> $calls
     * @param  list<ToolResult>  $results
     */
    private function continues(FinishReason $finish, array $calls, array $results, bool $endsWithCalls = true): bool
    {
        // Core continues an Anthropic server-tool pause without a local tool call.
        if ($finish === FinishReason::Pause && $calls === []) {
            return true;
        }
        // Ollama reports Stop for a step with tool calls, so a step that ends
        // with its calls goes on whichever of the two it reports.
        if (! in_array($finish, $endsWithCalls ? [FinishReason::ToolCalls, FinishReason::Stop] : [FinishReason::ToolCalls], true)
            || $calls === []) {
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
