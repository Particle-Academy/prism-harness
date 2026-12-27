<?php

declare(strict_types=1);

namespace Prism\Harness;

use Closure;
use Generator;
use Illuminate\Support\Collection;
use Prism\Harness\Context\MemoryHooks;
use Prism\Harness\Context\SummarisingCompaction;
use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Events\FlowToolRefused;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\RunResumed;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Events\RunStepped;
use Prism\Harness\Events\StepMarkedUnreplayable;
use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Exceptions\InvalidToolCallId;
use Prism\Harness\Exceptions\PolicyCheckFailed;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Exceptions\ToolNotAvailable;
use Prism\Harness\Exceptions\UnavailableToolCall;
use Prism\Harness\Exceptions\UnreplayableStoredContent;
use Prism\Harness\Flow\FlowToolset;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\AgentMode;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionAddress;
use Prism\Harness\Skills\SkillRegistry;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Steps\RunStepTagger;
use Prism\Harness\Structured\SchemaCheck;
use Prism\Harness\Structured\StructuredTranscript;
use Prism\Harness\Subagents\ApprovedTools;
use Prism\Harness\Subagents\BudgetedCalls;
use Prism\Harness\Subagents\CallBudget;
use Prism\Harness\Subagents\ResolutionRecorder;
use Prism\Harness\Subagents\ResolvedApprovals;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\StepCalls;
use Prism\Harness\Subagents\StepSpend;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Support\FallbackCalls;
use Prism\Harness\Support\GatedStepTool;
use Prism\Harness\Support\LeftOutContent;
use Prism\Harness\Support\PairingFormat;
use Prism\Harness\Support\RunningStep;
use Prism\Harness\Support\SentHistory;
use Prism\Harness\Support\StepCallIds;
use Prism\Harness\Support\StepGate;
use Prism\Harness\Support\ToolResultRuns;
use Prism\Harness\Support\TurnAttachments;
use Prism\Harness\Support\TurnCallIds;
use Prism\Harness\Tools\CurrentModeTool;
use Prism\Harness\Tools\DelegatingTool;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRefusals;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Anthropic\Handlers\StructuredStrategies\ToolStructuredStrategy;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\StreamStartEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Streaming\StreamCollector;
use Prism\Prism\Structured\PendingRequest as StructuredPendingRequest;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\PendingRequest as TextPendingRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\StepContext;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

final readonly class AgentRuntime
{
    /** The run id on decisions made for a workflow node, which has no harness run. */
    private const FLOW_RUN = 'flow';

    /** @param array<string, mixed> $config */
    public function __construct(
        private ModeRegistry $modes,
        private ToolRegistry $tools,
        private ToolAuthorizer $authorizer,
        private SkillRegistry $skills,
        private array $config,
        /**
         * Resolves the subagent runner, lazily.
         *
         * A Closure rather than the object because the dependency is circular:
         * the runner needs PrismHarness to resolve a child session, and
         * PrismHarness needs this runtime. Deferring to call time breaks the
         * cycle without either side holding a half-built collaborator.
         *
         * @var (Closure(): SubagentRunner)|null
         */
        private ?Closure $subagentRunner = null,
        /** @var array<string, mixed> */
        private array $pricing = [],
        /** @var (Closure(): ?CallCostObserver)|null */
        private ?Closure $costObserver = null,
        /** @var array<string, mixed> */
        private array $agents = [],
    ) {
        foreach ($agents as $agent => $options) {
            SessionAddress::validateAgent($agent);
            if (! is_array($options)) {
                throw new \InvalidArgumentException('Agent settings must be a map.');
            }
            foreach (['provider', 'model'] as $key) {
                if (array_key_exists($key, $options) && $options[$key] !== null && (! is_string($options[$key]) || $options[$key] === '')) {
                    throw new \InvalidArgumentException('Agent provider/model defaults must be nonempty strings or null.');
                }
            }
            foreach (['max_steps_ceiling', 'max_output_tokens_per_call'] as $key) {
                if (array_key_exists($key, $options) && $options[$key] !== null && (! is_int($options[$key]) || $options[$key] < 1)) {
                    throw new \InvalidArgumentException('Agent step/output ceilings must be positive integers or null.');
                }
            }
            foreach (['lock_ttl' => 1, 'lock_wait' => 0] as $key => $minimum) {
                if (array_key_exists($key, $options) && (! is_int($options[$key]) || $options[$key] < $minimum)) {
                    throw new \InvalidArgumentException('Agent lock settings must be whole seconds with positive TTL and nonnegative wait.');
                }
            }
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $additionalContent  media sent with the prompt; see TurnAttachments for what is refused
     */
    public function send(Session $session, string $prompt, ?array $toolNames = null, ?RunContext $context = null, array $additionalContent = []): AgentResponse
    {
        // Refused BEFORE the lock and before a run exists: a bad attachment is a
        // mistake in the call, and it should not cost a run row, events or budget.
        $attachments = TurnAttachments::admit($prompt, $additionalContent);
        $context = $this->executionContext($context);
        $runId = null;

        try {
            return $this->sendLocked($session, $prompt, $toolNames, $context, $attachments, $runId);
        } catch (Throwable $failure) {
            StartedToolCalls::note($failure, $runId === null ? null : RunningStep::startedCalls($runId));

            throw $failure;
        } finally {
            if ($runId !== null) {
                ToolRefusals::forget($runId);
                RunningStep::forget($runId);
            }
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     */
    private function sendLocked(Session $session, string $prompt, ?array $toolNames, ?RunContext $context, array $attachments, ?string &$runId): AgentResponse
    {
        return $session->fencedLock(function (Session $session) use ($prompt, $toolNames, $context, $attachments, &$runId): AgentResponse {
            // The id comes FIRST, before anything that can throw.
            //
            // Mode resolution and provider config used to run ahead of it, so a
            // misconfigured mode threw before there was a run to fail: no
            // `failRun`, no RunFailed event, and an application watching the
            // stream saw a run it had started simply never end. A configuration
            // error is the most likely failure here and was the one least
            // visible.
            $runId = 'run_'.bin2hex(random_bytes(12));

            try {
                $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());
                $provider = $session->provider() ?? $this->stringConfig('provider', $session);
                $model = $session->model() ?? $this->stringConfig('model', $session);
                // A root run opens the tree's account; a child inherits it. Either
                // way there is exactly one ledger per tree from here down.
                $run = $context ?? RunContext::root($runId, new RunBudget(
                    maxSteps: $this->ceilingFor($session, $mode),
                    maxCostUsd: $this->floatConfig('max_cost_usd'),
                    maxSeconds: $this->nullableIntConfig('max_seconds'),
                    maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
                ));
                $run = $this->boundedAgentRun($session, $run);
            } catch (Throwable $failure) {
                // NO `failRun` HERE. `beginRun` has not run yet, and finishing a
                // run the session never started trips its own state guard —
                // which then throws OVER the configuration error that actually
                // caused this, replacing a message naming the broken mode with
                // "run state changed while the run was active". The event is
                // the whole point of this block; there is no run state to
                // transition, because there is no run.
                event(new RunFailed(
                    sessionKey: $session->key(),
                    runId: $runId,
                    exception: $failure::class,
                    parentRunId: $context?->parentRunId,
                    rootRunId: $context?->rootRunId(),
                ));

                throw self::surfaced($failure);
            }

            $session->beginRun($runId, $mode->name, $provider, $model);

            $this->continuePausedSteps($session, $prompt, $context, $run);
            $budget = $run->budget;

            event(new RunStarted(
                sessionKey: $session->key(),
                runId: $runId,
                mode: $mode->name,
                provider: $provider,
                model: $model,
                parentRunId: $run->parentRunId,
                rootRunId: $run->rootRunId(),
            ));

            // The tree's allowance, not this node's wish. A child was already
            // handed a budget narrowed against what the tree had left when it
            // was spawned; this re-checks at the moment of spending, because a
            // sibling may have consumed the remainder in between.
            $stop = $run->ledger->exhaustion($budget);
            if ($budget->maxCostUsd === null && $stop !== null) {
                $this->endSettledCalls($session, $runId);
                $this->markFailed($session, $runId, 'budget');

                throw RunNotPermitted::exhausted($stop);
            }

            try {
                $run = $this->observedRun($run);
                $this->assertMeteredCompaction($budget);
                $this->endRepeatedIdStep($session, $runId);
                $tools = $this->settled($session, $this->authorizedTools($mode, $session, $toolNames, $run, $runId), $mode, $runId, run: $run);
                // The history is read HERE, once, and handed to Prism as
                // messages rather than as a Thread. See newMessages() for why
                // this run has to know exactly which message objects it sent.
                $history = SentHistory::of($session->thread()->historyToSend());

                $generation = Prism::text()
                    ->using($provider, $model)
                    ->withMessages($prompt === '' ? $history : [...$history, new UserMessage($prompt, $attachments)])
                    ->withTelemetryMetadata(sessionId: $session->key());

                if ($mode->providerOptions !== []) {
                    $generation->withProviderOptions($mode->providerOptions);
                }

                $systemPrompt = app(MemoryHooks::class)->systemPrompt($this->skills->augmentPrompt($mode->systemPrompt, $mode->skills), $session, $prompt);
                if ($systemPrompt !== '') {
                    $generation->withSystemPrompt($systemPrompt);
                }

                // Time is asked before each model call, so a run with a time
                // limit makes one core call per step, as a run tree does.
                $stepOnly = $context !== null || $mode->subagents !== [] || $budget->maxSeconds !== null;
                $spend = new StepSpend($run->ledger);
                $recorder = $budget->maxCostUsd === null && ! $stepOnly ? ResolutionRecorder::for($history) : null;
                // Core would put the resolution after a later row: it is
                // resolved here first, its results after their step.
                $trailing = $budget->maxCostUsd === null && ! $stepOnly && $session->thread()->resolutionWouldTrail($prompt !== '');
                $watched = $trailing ? null : $recorder?->watch($tools);
                if ($tools !== []) {
                    $generation->withTools($watched ?? $tools)->withMaxSteps($budget->maxCostUsd === null ? $this->requestSteps($session, $run) : 1);
                }
                if ($budget->maxOutputTokensPerCall !== null) {
                    $generation->withMaxTokens($budget->maxOutputTokensPerCall);
                }
                RunningStep::follow($runId, $prompt === '' ? null : new UserMessage($prompt, $attachments), $run);
                $this->rememberingRunningCalls($generation, $session, $spend, $run, $runId);
                $response = $budget->maxCostUsd === null
                    ? ($stepOnly ? (new StepCalls)->text($generation, $run,
                        function (TextResponse $response) use ($session, &$history, $runId, $tools): void {
                            $this->recordTurn($session, $this->newMessages($response, $history), $runId, $tools);
                        }, function (array $messages) use ($session, &$history, $runId, $tools): void {
                            $this->recordTurn($session, $this->newMessageObjects($messages, $history), $runId, $tools);
                            $history = $messages;
                        }, $this->starter($session, $runId, $run), $spend) : $this->recordingResolution($recorder, $watched !== null, $generation, function (array $messages) use ($session, &$history, $runId, $tools): void {
                            $this->recordTurn($session, $this->newMessageObjects($messages, $history), $runId, $tools);
                            $history = $messages;
                        }, $session, $history, $runId, $tools, fn (): TextResponse => $generation->asText(), $this->starter($session, $runId, $run), $trailing))
                    : $this->budgetedCalls($run, $provider, $model)->text($generation, $run,
                        function (TextResponse $response) use ($session, &$history, $runId, $tools): void {
                            $this->recordTurn($session, $this->newMessages($response, $history), $runId, $tools);
                        }, function (array $messages) use ($session, &$history, $runId, $tools): void {
                            $this->recordTurn($session, $this->newMessageObjects($messages, $history), $runId, $tools);
                            $history = $messages;
                        }, $this->starter($session, $runId, $run));
                if ($budget->maxCostUsd === null && ! $stepOnly) {
                    $this->recordTurn($session, $this->newMessages($response, $history), $runId, $tools);
                }
                $failed = in_array($response->finishReason, [FinishReason::Error, FinishReason::Unknown], true);
                if ($failed) {
                    $session->failRun($runId, $response->finishReason->value);
                } else {
                    $session->completeRun($runId, $response->finishReason->value, $this->toolCallNames($response));
                }

                // Shared trees charge each step before its provider call, and
                // StepCalls records what they cost. Ordinary runs retain
                // their aggregate accounting here.
                if ($budget->maxCostUsd === null && ! $stepOnly) {
                    $run->ledger->recordSteps(count($response->steps));
                    $run->ledger->recordCost($this->costOf($response));
                }

                $agentResponse = new AgentResponse(
                    runId: $runId,
                    response: $response,
                    parentRunId: $run->parentRunId,
                    rootRunId: $run->rootRunId(),
                );

                if ($failed) {
                    event(new RunFailed($session->key(), $runId, $response->finishReason->value,
                        $run->parentRunId, $run->rootRunId(), RunningStep::startedCalls($runId)));
                } else {
                    event(new RunFinished(
                        sessionKey: $session->key(),
                        runId: $runId,
                        finishReason: $response->finishReason->value,
                        steps: count($response->steps),
                        // Surfaced on the event, not left for a listener to infer
                        // from the finish reason: a paused run is what an
                        // application has to put in front of a person, and it is
                        // the one end state that needs someone to act.
                        awaitingApproval: $agentResponse->awaitingApproval(),
                        parentRunId: $run->parentRunId,
                        rootRunId: $run->rootRunId(),
                    ));
                }

                return $agentResponse;
            } catch (Throwable $failure) {
                if ($failure instanceof SessionLockLost && $failure->isWriteRejected()) {
                    throw self::surfaced($failure);
                }
                $policy = $failure instanceof PolicyCheckFailed;
                $failure = $this->ended($failure, $session, $runId, $tools ?? []);
                $this->markFailed($session, $runId, $failure instanceof RunNotPermitted ? 'budget' : $failure::class, $failure);

                event(new RunFailed(
                    sessionKey: $session->key(),
                    runId: $runId,
                    exception: $failure::class,
                    parentRunId: $run->parentRunId,
                    rootRunId: $run->rootRunId(),
                    startedToolCalls: RunningStep::startedCalls($runId),
                ));

                throw $policy ? $failure : self::surfaced($failure);
            }
        }, ttlSeconds: $this->integerConfig('lock_ttl', 300, $session), waitSeconds: $this->integerConfig('lock_wait', 0, $session));
    }

    /**
     * A turn whose answer is a document.
     *
     * The same run as {@see self::send()} — same mode, same tools, same budget,
     * same events, same lock — asking the provider for structured output and
     * checking what comes back against the schema before the caller sees it.
     *
     * WHAT THE THREAD KEEPS IS THE TEXT. The assistant message is the document
     * exactly as the model wrote it, with the parsed object attached beside it
     * as `structured` metadata. Never instead of it: a later turn replays this
     * conversation as messages, and a transcript that reads differently because
     * of the SHAPE of the request that produced it is the same defect as one
     * that reads differently when streamed — which {@see self::stream()} exists
     * to avoid. The metadata is stored and replayed; no provider map reads that
     * key, so nothing is sent back out with it.
     *
     * A FAILED DOCUMENT IS STILL RECORDED, and then raised. The exchange
     * happened: the model was asked and answered, and a thread that omits the
     * answer it did not like is a thread that cannot explain the retry sitting
     * next to it. The run is marked failed, `RunFailed` fires, and the caller
     * gets {@see StructuredSchemaViolation} carrying the document.
     *
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $additionalContent  media sent with the prompt; see TurnAttachments for what is refused
     *
     * @throws StructuredSchemaViolation when the model returns no document, or one the schema refuses
     */
    public function sendStructured(Session $session, string $prompt, Schema $schema, ?array $toolNames = null, ?RunContext $context = null, array $additionalContent = []): StructuredAgentResponse
    {
        $attachments = TurnAttachments::admit($prompt, $additionalContent);
        $context = $this->executionContext($context);
        $runId = null;

        try {
            return $this->sendStructuredLocked($session, $prompt, $schema, $toolNames, $context, $attachments, $runId);
        } catch (Throwable $failure) {
            StartedToolCalls::note($failure, $runId === null ? null : RunningStep::startedCalls($runId));

            throw $failure;
        } finally {
            if ($runId !== null) {
                ToolRefusals::forget($runId);
                RunningStep::forget($runId);
            }
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     */
    private function sendStructuredLocked(Session $session, string $prompt, Schema $schema, ?array $toolNames, ?RunContext $context, array $attachments, ?string &$runId): StructuredAgentResponse
    {
        return $session->fencedLock(function (Session $session) use ($prompt, $schema, $toolNames, $context, $attachments, &$runId): StructuredAgentResponse {
            $runId = 'run_'.bin2hex(random_bytes(12));

            try {
                $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());
                $provider = $session->provider() ?? $this->stringConfig('provider', $session);
                $model = $session->model() ?? $this->stringConfig('model', $session);
                $run = $context ?? RunContext::root($runId, new RunBudget(
                    maxSteps: $this->ceilingFor($session, $mode),
                    maxCostUsd: $this->floatConfig('max_cost_usd'),
                    maxSeconds: $this->nullableIntConfig('max_seconds'),
                    maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
                ));
                $run = $this->boundedAgentRun($session, $run);
            } catch (Throwable $failure) {
                // As in send(): no run exists yet, so there is no run state to
                // fail — only an event to fire.
                event(new RunFailed(
                    sessionKey: $session->key(),
                    runId: $runId,
                    exception: $failure::class,
                    parentRunId: $context?->parentRunId,
                    rootRunId: $context?->rootRunId(),
                ));

                throw self::surfaced($failure);
            }

            $session->beginRun($runId, $mode->name, $provider, $model);

            $this->continuePausedSteps($session, $prompt, $context, $run);
            $budget = $run->budget;

            event(new RunStarted(
                sessionKey: $session->key(),
                runId: $runId,
                mode: $mode->name,
                provider: $provider,
                model: $model,
                parentRunId: $run->parentRunId,
                rootRunId: $run->rootRunId(),
            ));

            $stop = $run->ledger->exhaustion($budget);
            if ($budget->maxCostUsd === null && $stop !== null) {
                $this->endSettledCalls($session, $runId);
                $this->markFailed($session, $runId, 'budget');

                throw RunNotPermitted::exhausted($stop);
            }

            try {
                $run = $this->observedRun($run);
                $this->assertMeteredCompaction($budget);
                $this->endRepeatedIdStep($session, $runId);
                $tools = $this->settled($session, $this->authorizedTools($mode, $session, $toolNames, $run, $runId), $mode, $runId, run: $run);
                $history = SentHistory::of($session->thread()->historyToSend());
                $userMessage = $prompt === '' ? null : new UserMessage($prompt, $attachments);

                $generation = Prism::structured()
                    ->using($provider, $model)
                    ->withSchema($schema)
                    ->withMessages($userMessage instanceof UserMessage ? [...$history, $userMessage] : $history)
                    ->withTelemetryMetadata(sessionId: $session->key());

                if ($mode->providerOptions !== []) {
                    $generation->withProviderOptions($mode->providerOptions);
                }

                $systemPrompt = app(MemoryHooks::class)->systemPrompt($this->skills->augmentPrompt($mode->systemPrompt, $mode->skills), $session, $prompt);
                if ($systemPrompt !== '') {
                    $generation->withSystemPrompt($systemPrompt);
                }

                // Time is asked before each model call, so a run with a time
                // limit makes one core call per step, as a run tree does.
                $stepOnly = $context !== null || $mode->subagents !== [] || $budget->maxSeconds !== null;
                $spend = new StepSpend($run->ledger);
                $recorder = $budget->maxCostUsd === null && ! $stepOnly ? ResolutionRecorder::for($history) : null;
                // Core would put the resolution after a later row: it is
                // resolved here first, its results after their step.
                $trailing = $budget->maxCostUsd === null && ! $stepOnly && $session->thread()->resolutionWouldTrail($prompt !== '');
                $watched = $trailing ? null : $recorder?->watch($tools);
                if ($tools !== []) {
                    $generation->withTools($watched ?? $tools)->withMaxSteps($budget->maxCostUsd === null ? $this->requestSteps($session, $run) : 1);
                }
                if ($budget->maxOutputTokensPerCall !== null) {
                    $generation->withMaxTokens($budget->maxOutputTokensPerCall);
                }
                RunningStep::follow($runId, $prompt === '' ? null : new UserMessage($prompt, $attachments), $run);
                $this->rememberingRunningCalls($generation, $session, $spend, $run, $runId);
                $response = $budget->maxCostUsd === null
                    ? ($stepOnly ? (new StepCalls)->structured($generation, $run,
                        function (StructuredResponse $response) use ($session, &$userMessage, $runId, $tools): void {
                            $this->refuseReusedCallIds($session, $response);
                            $this->recordTurn($session, StructuredTranscript::of($response, $userMessage, RunningStep::ran($runId), $this->toolNames($tools)), $runId, $tools);
                        }, function (array $messages) use ($session, &$history, &$userMessage, $runId, $tools): void {
                            $this->recordTurn($session, $this->newMessageObjects($messages, $history), $runId, $tools);
                            $history = $messages;
                            $userMessage = null;
                        }, $this->starter($session, $runId, $run), $spend) : $this->recordingResolution($recorder, $watched !== null, $generation, function (array $messages) use ($session, &$history, &$userMessage, $runId, $tools): void {
                            $this->recordTurn($session, $this->newMessageObjects($messages, $history), $runId, $tools);
                            $history = $messages;
                            $userMessage = null;
                        }, $session, $history, $runId, $tools, fn (): StructuredResponse => $generation->asStructured(), $this->starter($session, $runId, $run), $trailing))
                    : $this->budgetedCalls($run, $provider, $model)->structured($generation, $run,
                        function (StructuredResponse $response) use ($session, &$userMessage, $runId, $tools): void {
                            $this->refuseReusedCallIds($session, $response);
                            $this->recordTurn($session, StructuredTranscript::of($response, $userMessage, RunningStep::ran($runId), $this->toolNames($tools)), $runId, $tools);
                        }, function (array $messages) use ($session, &$history, &$userMessage, $runId, $tools): void {
                            $this->recordTurn($session, $this->newMessageObjects($messages, $history), $runId, $tools);
                            $history = $messages;
                            $userMessage = null;
                        }, $this->starter($session, $runId, $run));

                if ($budget->maxCostUsd === null && ! $stepOnly) {
                    $this->refuseReusedCallIds($session, $response);
                    $this->recordTurn($session, $this->resolvedFirstInTranscript($response, $userMessage, $history, RunningStep::ran($runId), $this->toolNames($tools)), $runId, $tools);
                }

                $violation = $this->violationIn($schema, $response, $this->toolNames($tools));

                if ($violation instanceof StructuredSchemaViolation) {
                    throw $violation;
                }

                $failed = in_array($response->finishReason, [FinishReason::Error, FinishReason::Unknown], true);
                if ($failed) {
                    $session->failRun($runId, $response->finishReason->value);
                } else {
                    $session->completeRun($runId, $response->finishReason->value, $this->structuredToolCallNames($response));
                }

                if ($budget->maxCostUsd === null && ! $stepOnly) {
                    $run->ledger->recordSteps(count($response->steps));
                    $run->ledger->recordCost($response->usage->cost);
                }

                if ($failed) {
                    event(new RunFailed($session->key(), $runId, $response->finishReason->value,
                        $run->parentRunId, $run->rootRunId(), RunningStep::startedCalls($runId)));
                } else {
                    event(new RunFinished(
                        sessionKey: $session->key(),
                        runId: $runId,
                        finishReason: $response->finishReason->value,
                        steps: count($response->steps),
                        // A structured run returns a document or raises, so it has
                        // no state in which somebody has to decide something.
                        awaitingApproval: false,
                        parentRunId: $run->parentRunId,
                        rootRunId: $run->rootRunId(),
                    ));
                }

                return new StructuredAgentResponse(
                    runId: $runId,
                    response: $response,
                    parentRunId: $run->parentRunId,
                    rootRunId: $run->rootRunId(),
                );
            } catch (Throwable $failure) {
                if ($failure instanceof SessionLockLost && $failure->isWriteRejected()) {
                    throw self::surfaced($failure);
                }
                $policy = $failure instanceof PolicyCheckFailed;
                $failure = $this->ended($failure, $session, $runId, $tools ?? []);
                $this->markFailed($session, $runId, $failure instanceof RunNotPermitted ? 'budget' : $failure::class, $failure);

                event(new RunFailed(
                    sessionKey: $session->key(),
                    runId: $runId,
                    exception: $failure::class,
                    parentRunId: $run->parentRunId,
                    rootRunId: $run->rootRunId(),
                    startedToolCalls: RunningStep::startedCalls($runId),
                ));

                throw $policy ? $failure : self::surfaced($failure);
            }
        }, ttlSeconds: $this->integerConfig('lock_ttl', 300, $session), waitSeconds: $this->integerConfig('lock_wait', 0, $session));
    }

    /**
     * What is wrong with this document, or null when nothing is.
     *
     * Prism leaves `structured` null when the text held no readable document,
     * so the two failures are told apart here rather than collapsed into one
     * message a caller has to read prose out of.
     *
     * A reply can hold a document and a call that waits, for a person or for
     * the client. The turn has not ended with an answer then.
     *
     * @param  list<string>  $offered  the names of the tools the run offered
     */
    private function violationIn(Schema $schema, StructuredResponse $response, array $offered): ?StructuredSchemaViolation
    {
        // Core's own tool hands the document over, and nobody answers it.
        $waiting = array_filter(StructuredTranscript::unanswered($response->steps->last() ?? $response), static fn (ToolCall $call): bool => $call->name !== ToolStructuredStrategy::STRUCTURED_OUTPUT_TOOL_NAME
            || in_array($call->name, $offered, true));
        if ($response->finishReason === FinishReason::ToolCalls && $waiting !== []) {
            return StructuredSchemaViolation::waits($response->text);
        }
        if ($response->structured === null) {
            return StructuredSchemaViolation::unreadable($response->text);
        }

        $problems = SchemaCheck::problems($schema, $response->structured);

        return $problems === []
            ? null
            : StructuredSchemaViolation::failsSchema($response->text, $problems);
    }

    /**
     * The tools a structured run invoked, in order.
     *
     * @return list<string>
     */
    private function structuredToolCallNames(StructuredResponse $response): array
    {
        return array_map(fn (ToolCall $call): string => $call->name, $response->toolCalls);
    }

    /**
     * The same run, delivered as it happens.
     *
     * Yields Prism's stream events UNTOUCHED, so an application already
     * rendering thinking, tool calls and results keeps exactly the payloads it
     * renders today. What this adds is the durable half: the turn is recorded
     * and the run is closed out when the stream ends.
     *
     * THE LOCK IS HELD FOR THE WHOLE ITERATION, which is the awkward part of
     * streaming through a durable session and is why the `finally` matters. A
     * consumer that abandons the generator — a disconnected browser, an
     * exception upstream — would otherwise leave the run open and the session
     * locked until the TTL expired. PHP runs a generator's `finally` when it is
     * destroyed, so the run is closed on that path too, recorded with whatever
     * the stream had produced by then rather than discarded.
     *
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $additionalContent  media sent with the prompt; see TurnAttachments for what is refused
     * @return Generator<int, StreamEvent>
     */
    public function stream(Session $session, string $prompt, ?array $toolNames = null, array $additionalContent = [], ?RunContext $context = null): Generator
    {
        yield from $this->taggedStream($session, $prompt, $toolNames, $additionalContent, $this->executionContext($context),
            new RunStepTagger($context?->turnId, buffered: false));
    }

    /**
     * The same run as {@see self::stream()}, delivered as tagged {@see RunStep}s.
     *
     * The run is identical — the same paths, the same recording, the same
     * events, including a {@see RunStepped} per step — and what the caller
     * receives is the step stream instead of core's events. A core event with
     * no step mapping is still observed by the run; it is just not forwarded.
     *
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $additionalContent
     * @return Generator<int, RunStep>
     */
    public function streamSteps(Session $session, string $prompt, ?array $toolNames = null, array $additionalContent = [], ?RunContext $context = null): Generator
    {
        $tagger = new RunStepTagger($context?->turnId, buffered: true);
        foreach ($this->taggedStream($session, $prompt, $toolNames, $additionalContent, $this->executionContext($context), $tagger) as $event) {
            foreach ($tagger->drain() as $step) {
                yield $step;
            }
        }
        foreach ($tagger->drain() as $step) {
            yield $step;
        }
    }

    /**
     * Continue a run parked for approval, as tagged steps.
     *
     * The session lock is taken first; then `$record` writes the decisions,
     * through the same code as decide(), and reports where the parked run's
     * sequence ended. Only then are they reported and the run resumed on the
     * step path, which resolves
     * approvals from the thread. A dropped stream has lost nothing, and a
     * second resume finds every approved call already answered and runs none
     * of them again.
     *
     * The resumed run keeps the parked run's id when the session still knows
     * it, so `seq` continues from where that run's stream ended.
     *
     * @internal Called by Session::streamDecision().
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @param  Closure(): array{0: ?string, 1: int, 2?: list<ToolApprovalResponse>}  $record  runs inside the lock
     * @param  Closure(): list<string>  $deny  records the denials of a held session, and returns their approval ids
     * @return Generator<int, RunStep>
     */
    public function streamDecisionSteps(Session $session, array $decisions, Closure $record, ?RunContext $context, Closure $deny): Generator
    {
        // The lock FIRST, before an approval is written or any provider is
        // called. While another request holds the session only the denials
        // are written, before waiting for it: its run reads them right
        // before it starts a call.
        $ttl = $this->integerConfig('lock_ttl', 300, $session);
        $wait = $this->integerConfig('lock_wait', 0, $session);
        try {
            $release = $session->holdFencedLock($ttl, 0);
        } catch (SessionLocked $held) {
            $denied = $deny();
            try {
                $release = $wait > 0 ? $session->holdFencedLock($ttl, $wait) : throw $held;
            } catch (SessionLocked $held) {
                throw $held->withDenied($denied);
            }
        }
        try {
            // Iterated rather than delegated with `yield from`, so an abandoned
            // stream destroys the run (closing it out under the fence) BEFORE
            // the lock is released.
            foreach ($this->resumeLocked($session, $decisions, $record, $context) as $step) {
                yield $step;
            }
        } finally {
            $release();
        }
    }

    /**
     * @param  list<ToolApprovalResponse>  $decisions
     * @param  Closure(): array{0: ?string, 1: int, 2?: list<ToolApprovalResponse>}  $record
     * @return Generator<int, RunStep>
     */
    private function resumeLocked(Session $session, array $decisions, Closure $record, ?RunContext $context): Generator
    {
        $written = $record();
        [$parkedRunId, $lastSeq] = $written;
        // Report what was RECORDED, which is what the run acts on: a step
        // whose call ids repeat stores a reason of its own for a denial.
        $decisions = $written[2] ?? $decisions;
        $tagger = new RunStepTagger($context?->turnId, buffered: true, seq: $lastSeq, resumeRunId: $parkedRunId);
        $actor = $context?->actor;
        $context = $this->executionContext($context);
        $runId = $tagger->claimRunId();
        $tagger->bind($session->key(), $runId, $context?->parentRunId, $context?->rootRunId());
        foreach ($decisions as $decision) {
            // From the APP's run context, never from the model or the request.
            $tagger->decision($decision->approvalId, $decision->approved, $decision->reason, $actor);
        }
        foreach ($tagger->drain() as $step) {
            yield $step;
        }

        // The step path, always. It resolves approvals from the thread before
        // any provider call and records the merge first, and it takes an empty
        // prompt as "continue" rather than as a turn to record.
        $capped = ($context === null ? $this->floatConfig('max_cost_usd') : $context->budget->maxCostUsd) !== null;
        $events = $capped
            ? $this->streamCapped($session, '', null, $context, [], $tagger)
            : $this->streamStepTree($session, '', null, $context, [], $tagger);
        try {
            foreach ($events as $event) {
                foreach ($tagger->drain() as $step) {
                    yield $step;
                }
            }
        } catch (Throwable $failure) {
            throw $this->named($failure, $tagger);
        }
        foreach ($tagger->drain() as $step) {
            yield $step;
        }
    }

    /** A streamed run is over: what is kept of it by its id is dropped. */
    private function leave(string $runId, RunStepTagger $tagger): void
    {
        $tagger->startedCalls ??= RunningStep::startedCalls($runId);
        ToolRefusals::forget($runId);
        RunningStep::forget($runId);
    }

    /** The error a stream ends with, with the calls the run started named beside it. */
    private function named(Throwable $failure, RunStepTagger $tagger): Throwable
    {
        $this->leave($tagger->claimRunId(), $tagger);
        StartedToolCalls::note($failure, $tagger->startedCalls);

        return $failure;
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $additionalContent
     * @return Generator<int, StreamEvent>
     */
    private function taggedStream(Session $session, string $prompt, ?array $toolNames, array $additionalContent, ?RunContext $context, RunStepTagger $tagger): Generator
    {
        // First, before a run begins. A generator runs nothing until it is
        // iterated, so this refuses on the first iteration rather than at the
        // call, which is still before any run state exists.
        $attachments = TurnAttachments::admit($prompt, $additionalContent);

        // THE SESSION LOCK, held for the whole iteration — every path below
        // (plain, step tree, capped) runs inside it, as send() runs inside
        // fencedLock(). Taken before any run state or provider call, so a
        // session another request is running refuses with SessionLocked and
        // nothing else happens.
        $release = $session->holdFencedLock($this->integerConfig('lock_ttl', 300, $session), $this->integerConfig('lock_wait', 0, $session));
        try {
            // Iterated rather than delegated with `yield from`: when the
            // consumer abandons the stream, the loop's iterator is freed before
            // this `finally` runs, so the run is closed out — its state written
            // under the fence — BEFORE the lock is released. Keys pass through.
            foreach ($this->lockedStream($session, $prompt, $toolNames, $context, $attachments, $tagger) as $key => $event) {
                yield $key => $event;
            }
        } catch (Throwable $failure) {
            throw $this->named($failure, $tagger);
        } finally {
            $release();
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     * @return Generator<int, StreamEvent>
     */
    private function lockedStream(Session $session, string $prompt, ?array $toolNames, ?RunContext $context, array $attachments, RunStepTagger $tagger): Generator
    {

        if (($context === null ? $this->floatConfig('max_cost_usd') : $context->budget->maxCostUsd) !== null) {
            yield from $this->streamCapped($session, $prompt, $toolNames, $context, $attachments, $tagger);

            return;
        }

        if ($this->observerFor($context) !== null) {
            throw RunNotPermitted::callBudget('budget_observer_uncapped');
        }

        $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());
        if ($context !== null || $mode->subagents !== [] || $this->nullableIntConfig('max_seconds') !== null || $this->resumesUnwatchedTool($session, $mode, $toolNames) || $session->thread()->resolutionWouldTrail($prompt !== '')) {
            yield from $this->streamStepTree($session, $prompt, $toolNames, $context, $attachments, $tagger);

            return;
        }
        $provider = $session->provider() ?? $this->stringConfig('provider', $session);
        $model = $session->model() ?? $this->stringConfig('model', $session);
        $runId = $tagger->claimRunId();
        $tagger->bind($session->key(), $runId, null, null);
        $tagger->history(fn (): iterable => $session->thread()->messages());

        $namedRun = $session->agent() === null ? null : $this->boundedAgentRun($session, RunContext::root($runId, new RunBudget(
            maxSteps: $this->ceilingFor($session, $mode),
            maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
        )));
        $pausedSteps = $this->pausedSteps($session, $prompt, $context);
        $namedRun?->ledger->recordSteps($pausedSteps);
        if ($namedRun !== null && ($stop = $namedRun->ledger->exhaustion($namedRun->budget)) !== null) {
            $this->endSettledCalls($session, $runId);

            throw RunNotPermitted::exhausted($stop);
        }
        if ($namedRun === null && $pausedSteps >= $mode->maxSteps) {
            $this->endSettledCalls($session, $runId);

            throw RunNotPermitted::exhausted(sprintf('step budget exhausted (%d of %d used)', $pausedSteps, $mode->maxSteps));
        }

        $session->beginRun($runId, $mode->name, $provider, $model);

        event(new RunStarted(
            sessionKey: $session->key(),
            runId: $runId,
            mode: $mode->name,
            provider: $provider,
            model: $model,
        ));

        // ASSEMBLED BY CORE, NOT REBUILT HERE. See the loop below.
        /** @var array{messages: list<mixed>, response: TextResponse}|null $collected */
        $collected = null;
        $tools = [];
        $finishReason = FinishReason::Unknown;
        $streamStarted = false;
        /** @var list<Message> $history */
        $history = [];
        /** @var list<ToolResult> $resolvedFirst */
        $resolvedFirst = [];

        $ended = false;
        $recorded = false;
        $cause = null;
        try {
            $this->endRepeatedIdStep($session, $runId);
            $generation = Prism::text()
                ->using($provider, $model)
                ->withTelemetryMetadata(sessionId: $session->key());

            if ($mode->providerOptions !== []) {
                $generation->withProviderOptions($mode->providerOptions);
            }

            $systemPrompt = app(MemoryHooks::class)->systemPrompt($this->skills->augmentPrompt($mode->systemPrompt, $mode->skills), $session, $prompt);
            if ($systemPrompt !== '') {
                $generation->withSystemPrompt($systemPrompt);
            }

            if ($session->agent() !== null) {
                $tools = $this->ownedOffer($mode, $session, $toolNames, $namedRun, $runId)['tools'];
            } else {
                $names = $this->toolNamesFor($mode, $toolNames);
                if ($mode->skills !== []) {
                    $names[] = 'skill_read';
                }
                $resolved = $this->tools->resolve(array_values(array_unique($names)), $session);
                foreach ($resolved as $name => $tool) {
                    if ($mode->needsApproval($name)) {
                        $resolved[$name] = (clone $tool)->requiresApproval(true);
                    }
                }
                $tools = $this->offered($session, $resolved);
            }
            $tools = $this->settled($session, $this->approvalScopedOffer($session, $tools), $mode, $runId, $closed);
            $tagger->offered($this->toolNames($tools));
            yield from $this->closedCalls($tagger, $closed);
            // Read once the paused step is settled, as send() reads it: a
            // call that may have run already is sent answered, never open.
            $history = SentHistory::of($session->thread()->historyToSend());
            $generation->withMessages($prompt === '' ? $history : [...$history, new UserMessage($prompt, $attachments)]);
            $this->followingSteps($generation, $runId, $prompt, $attachments, $namedRun);
            // Core resolves a resumed run's approved calls inside the stream:
            // each one's started row is written right before it runs.
            // Which calls those are is read from the messages core is given,
            // not from the table again: what was stored meanwhile is not in
            // them. With a message behind the step by now, the harness
            // resolves them first, as send() does. A tool that cannot be
            // watched ends the run here, before any call starts.
            $trailing = $session->thread()->resolutionWouldTrail($prompt !== '');
            $recorder = $trailing ? null : ResolutionRecorder::for($history);
            $recorder?->startWith($this->starter($session, $runId, $namedRun));
            $watched = $recorder?->watch($tools);
            if ($recorder !== null && $watched === null) {
                throw new \LogicException('A resumed stream reached a tool it cannot watch.');
            }
            // A step naming a tool the turn does not offer runs none of its
            // calls (see StepCallIds::observe()).
            $gate = new StepGate($runId);
            $offer = GatedStepTool::all($watched ?? $tools, $gate);
            if ($offer === null) {
                $gate = null;
            }
            if ($tools !== []) {
                $generation->withTools($offer ?? $watched ?? $tools)->withMaxSteps($namedRun === null ? $mode->maxSteps - $pausedSteps : $this->requestSteps($session, $namedRun));
            }
            $maxOutput = $namedRun === null
                ? $this->nullableIntConfig('max_output_tokens_per_call', $session)
                : $namedRun->budget->maxOutputTokensPerCall;
            if ($maxOutput !== null) {
                $generation->withMaxTokens($maxOutput);
            }
            if ($trailing) {
                $events = (new ApprovedTools)->resolve($generation, function (array $messages) use ($session, $history, $runId, $tools, &$recorded): void {
                    $this->recordTurn($session, $this->newMessageObjects($messages, $history), $runId, $tools);
                    $recorded = true;
                }, $this->starter($session, $runId, $namedRun));
                foreach ($events as $event) {
                    $tagger->observe($event);
                    yield $event;
                }
            }

            // The transcript is assembled by CORE, not rebuilt here.
            //
            // An earlier draft accumulated deltas into messages itself, and had
            // to document that the result could differ from what `send()`
            // stores. That difference is invisible by construction: a thread is
            // replayed to a model as context, so a message assembled slightly
            // wrong never surfaces as an error — only, much later, as a model
            // that remembers the conversation differently than it happened.
            // Telling callers to choose between streaming and a faithful record
            // was a workaround for a gap on our side, not a design.
            //
            // `StreamCollector` yields every event through untouched and hands
            // back the same Message objects and Response the non-streaming path
            // builds. A streamed turn and a sent turn now record the SAME
            // transcript, because the same code wrote both.
            $collector = new StreamCollector(
                $generation->asStream(),
                null,
                function (mixed $pending, Collection $messages, TextResponse $response) use (&$collected): void {
                    $collected = ['messages' => $messages->all(), 'response' => $response];
                },
            );

            $stepIds = [];
            $turnIds = new TurnCallIds($session);
            $offered = StepCallIds::offeredBy($generation);
            $byName = PairingFormat::byName($generation->providerKey());
            foreach ($collector->collect() as $event) {
                // Stops the stream at a call whose id the step, or an earlier
                // step of the conversation, already used, before core runs any call of the step.
                StepCallIds::observe($event, $stepIds, $offered, $gate, $byName);
                if ($turnIds->observe($event, $byName, $gate)) {
                    continue;
                }
                // Core resolves a resumed run's approvals first, and yields
                // each resolved call's result before the provider's stream
                // starts. Kept, in case the turn ends before core's own
                // record of them arrives (see the finally below).
                if ($event instanceof StreamStartEvent) {
                    $streamStarted = true;
                } elseif (! $streamStarted && $event instanceof ToolResultEvent) {
                    $resolvedFirst[] = $event->toolResult;
                }
                if ($event instanceof ErrorEvent) {
                    $finishReason = FinishReason::Error;
                } elseif ($event instanceof StreamEndEvent && $finishReason !== FinishReason::Error) {
                    $finishReason = $event->finishReason === FinishReason::Error
                        ? FinishReason::Error
                        : ($event->usage === null && $event->finishReason !== FinishReason::ToolCalls ? FinishReason::Unknown : $event->finishReason);
                }

                $tagger->observe($event);
                yield $event;
            }
            $turnIds->finish();
        } catch (Throwable $failure) {
            $cause = $failure;
            $failure = PolicyCheckFailed::unwrapped($failure);
            $ended = true;
            $this->markFailed($session, $runId, $failure::class, $failure);

            event(new RunFailed(
                sessionKey: $session->key(),
                runId: $runId,
                exception: $failure::class,
                startedToolCalls: RunningStep::startedCalls($runId),
            ));

            throw $cause instanceof PolicyCheckFailed ? $failure : self::surfaced($failure);
        } finally {
            if ($namedRun !== null && $collected !== null) {
                $namedRun->ledger->recordSteps(count($collected['response']->steps));
                $namedRun->ledger->recordCost($this->costOf($collected['response']));
            }
            // A resumed run's approved calls that core ran before the stream
            // ended without its own record of them (the consumer abandoned
            // the stream, or a tool threw its own exception): their results
            // are recorded, after the prompt as in the request, as one tool
            // result row with only what is new. Otherwise the next resume
            // would run those calls again.
            // Read beside the messages the run was given, as send() reads
            // them: a step stored meanwhile would hide what they returned.
            $resolution = $collected === null && $resolvedFirst !== []
                ? ResolvedApprovals::merged($history, $resolvedFirst)
                : null;
            $resolution = $resolution === null ? [] : [$resolution[count($resolution) - 1]];
            // Reached on completion, on an exception, AND when an abandoned
            // generator is destroyed. Recording whatever arrived beats losing a
            // partial turn: a conversation missing the half the user already
            // watched stream past is the worse outcome.
            if (! $ended && $session->run()['status'] === 'running') {
                // The user's own turn, then whatever core assembled. A stream
                // abandoned before StreamEnd never fires the collector's
                // callback, so `$collected` is null and only the prompt is
                // recorded — a partial turn kept rather than a whole one lost,
                // and honest about how far it got. An empty prompt continues
                // the turn at the tail, as it does for send(): it records no
                // user row, so the turn keeps its step count.
                $messages = [...($prompt === '' || $recorded ? [] : [new UserMessage($prompt, $attachments)]), ...$resolution, ...($collected['messages'] ?? [])];

                try {
                    $this->recordTurn($session, $messages, $runId, $tools);
                } catch (DuplicateToolCallId|InvalidToolCallId|UnavailableToolCall|UnreplayableStoredContent $refused) {
                    // What can be sent back of the turn is written when one
                    // of its tools was started; the run ends here.
                    $this->markFailed($session, $runId, $refused::class, $refused);
                    event(new RunFailed(sessionKey: $session->key(), runId: $runId, exception: $refused::class, startedToolCalls: RunningStep::startedCalls($runId)));
                    $this->leave($runId, $tagger);

                    throw $refused;
                }
                $resolution = [];
                if (in_array($finishReason, [FinishReason::Error, FinishReason::Unknown], true)) {
                    $unstored = $this->markFailed($session, $runId, $finishReason->value);
                    event(new RunFailed($session->key(), $runId, $finishReason->value, startedToolCalls: RunningStep::startedCalls($runId)));
                    if ($unstored instanceof SessionLocked) {
                        throw $unstored;
                    }
                } else {
                    $session->completeRun($runId, $finishReason->value);
                    event(new RunFinished(
                        sessionKey: $session->key(),
                        runId: $runId,
                        finishReason: $finishReason->value,
                        steps: count($collected['response']->steps ?? []),
                        awaitingApproval: false,
                    ));
                }
            }
            if ($resolution !== []) {
                // The run already failed (a tool's own exception), so no turn
                // was recorded above; the resolved calls' results still are.
                $this->recordTurn($session, $resolution, $runId, $tools);
            }
            if ($cause !== null) {
                $this->ended($cause, $session, $runId, $tools);
            }
            $this->rememberSeq($session, $runId, $tagger);
            $this->leave($runId, $tagger);
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     * @return Generator<StreamEvent>
     */
    private function streamStepTree(Session $session, string $prompt, ?array $toolNames, ?RunContext $context, array $attachments, RunStepTagger $tagger): Generator
    {
        $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());
        $provider = $session->provider() ?? $this->stringConfig('provider', $session);
        $model = $session->model() ?? $this->stringConfig('model', $session);
        $runId = $tagger->claimRunId();
        $run = $context ?? RunContext::root($runId, new RunBudget(
            maxSteps: $this->ceilingFor($session, $mode),
            maxSeconds: $this->nullableIntConfig('max_seconds'),
            maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
        ));
        $run = $this->boundedAgentRun($session, $run);
        $this->continuePausedSteps($session, $prompt, $context, $run);
        $tagger->bind($session->key(), $runId, $run->parentRunId, $run->rootRunId());
        $tagger->history(fn (): iterable => $session->thread()->messages());
        $session->beginRun($runId, $mode->name, $provider, $model);
        // A parked run continued under its own id has already STARTED once;
        // a second RunStarted for it would read as a new run.
        event($tagger->resuming()
            ? new RunResumed($session->key(), $runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId())
            : new RunStarted($session->key(), $runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId()));
        $recorded = false;
        $finish = FinishReason::Unknown;
        $steps = 0;
        $awaitingApproval = false;
        $ended = false;
        try {
            $run = $this->observedRun($run);
            $this->endRepeatedIdStep($session, $runId);
            $tools = $this->settled($session, $this->authorizedTools($mode, $session, $toolNames, $run, $runId), $mode, $runId, $closed, $run);
            $history = SentHistory::of($session->thread()->historyToSend());
            $generation = Prism::text()->using($provider, $model)
                ->withMessages($prompt === '' ? $history : [...$history, new UserMessage($prompt, $attachments)])
                ->withTelemetryMetadata(sessionId: $session->key());
            $this->followingSteps($generation, $runId, $prompt, $attachments, $run);
            if ($mode->providerOptions !== []) {
                $generation->withProviderOptions($mode->providerOptions);
            }
            $systemPrompt = app(MemoryHooks::class)->systemPrompt($this->skills->augmentPrompt($mode->systemPrompt, $mode->skills), $session, $prompt);
            if ($systemPrompt !== '') {
                $generation->withSystemPrompt($systemPrompt);
            }
            $tagger->offered($this->toolNames($tools));
            yield from $this->closedCalls($tagger, $closed);
            $gate = new StepGate($runId);
            $offer = GatedStepTool::all($tools, $gate);
            if ($offer === null) {
                $gate = null;
            }
            if ($tools !== []) {
                $generation->withTools($offer ?? $tools);
            }
            if ($run->budget->maxOutputTokensPerCall !== null) {
                $generation->withMaxTokens($run->budget->maxOutputTokensPerCall);
            }
            yield from $this->observed($tagger, (new StepCalls)->stream($generation, $run,
                function (array $messages, TextResponse $response) use ($session, $prompt, $attachments, $runId, $tools, &$recorded, &$finish, &$steps, &$awaitingApproval): void {
                    $this->recordTurn($session, [
                        ...(! $recorded && $prompt !== '' ? [new UserMessage($prompt, $attachments)] : []), ...$messages,
                    ], $runId, $tools);
                    $recorded = true;
                    $finish = $response->finishReason;
                    $steps++;
                    foreach ($messages as $message) {
                        if ($message instanceof AssistantMessage && $message->toolApprovalRequests !== []) {
                            $awaitingApproval = true;
                        }
                    }
                }, function (array $messages) use ($session, &$history, $runId, $tools, &$recorded): void {
                    $this->recordTurn($session, $this->newMessageObjects($messages, $history), $runId, $tools);
                    $history = $messages;
                    $recorded = true;
                }, $this->starter($session, $runId, $run), $gate, new TurnCallIds($session)));
        } catch (Throwable $failure) {
            $policy = $failure instanceof PolicyCheckFailed;
            $failure = $this->ended($failure, $session, $runId, $tools ?? []);
            $ended = true;
            $this->markFailed($session, $runId, $failure instanceof RunNotPermitted ? 'budget' : $failure::class, $failure);
            event(new RunFailed($session->key(), $runId, $failure::class, $run->parentRunId, $run->rootRunId(), RunningStep::startedCalls($runId)));

            throw $policy ? $failure : self::surfaced($failure);
        } finally {
            if (! $ended && ($session->run()['status'] ?? null) === 'running') {
                if (! $recorded && $prompt !== '') {
                    $session->thread()->recordForRun([new UserMessage($prompt, $attachments)], $runId);
                }
                if (in_array($finish, [FinishReason::Error, FinishReason::Unknown], true)) {
                    $unstored = $this->markFailed($session, $runId, $finish->value);
                    event(new RunFailed($session->key(), $runId, $finish->value, $run->parentRunId, $run->rootRunId(), RunningStep::startedCalls($runId)));
                    if ($unstored instanceof SessionLocked) {
                        throw $unstored;
                    }
                } else {
                    $session->completeRun($runId, $finish->value);
                    event(new RunFinished($session->key(), $runId, $finish->value, $steps, $awaitingApproval,
                        $run->parentRunId, $run->rootRunId()));
                }
            }
            $this->rememberSeq($session, $runId, $tagger);
            $this->leave($runId, $tagger);
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     * @return Generator<int, StreamEvent>
     */
    private function streamCapped(Session $session, string $prompt, ?array $toolNames, ?RunContext $context, array $attachments, RunStepTagger $tagger): Generator
    {
        $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());
        $provider = $session->provider() ?? $this->stringConfig('provider', $session);
        $model = $session->model() ?? $this->stringConfig('model', $session);
        $runId = $tagger->claimRunId();
        $run = $context ?? RunContext::root($runId, new RunBudget(
            maxSteps: $this->ceilingFor($session, $mode),
            maxCostUsd: $this->floatConfig('max_cost_usd'),
            maxSeconds: $this->nullableIntConfig('max_seconds'),
            maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
        ));
        $run = $this->boundedAgentRun($session, $run);
        $this->continuePausedSteps($session, $prompt, $context, $run);
        $tagger->bind($session->key(), $runId, $run->parentRunId, $run->rootRunId());
        $tagger->history(fn (): iterable => $session->thread()->messages());
        $session->beginRun($runId, $mode->name, $provider, $model);
        // A parked run continued under its own id has already STARTED once;
        // a second RunStarted for it would read as a new run.
        event($tagger->resuming()
            ? new RunResumed($session->key(), $runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId())
            : new RunStarted($session->key(), $runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId()));
        $recorded = false;
        $finish = FinishReason::Unknown;
        $steps = 0;
        $awaitingApproval = false;
        $ended = false;
        try {
            $run = $this->observedRun($run);
            $this->assertMeteredCompaction($run->budget);
            $this->endRepeatedIdStep($session, $runId);
            $tools = $this->settled($session, $this->authorizedTools($mode, $session, $toolNames, $run, $runId), $mode, $runId, $closed, $run);
            $history = SentHistory::of($session->thread()->historyToSend());
            $generation = Prism::text()->using($provider, $model)
                ->withMessages($prompt === '' ? $history : [...$history, new UserMessage($prompt, $attachments)])
                ->withTelemetryMetadata(sessionId: $session->key());
            $this->followingSteps($generation, $runId, $prompt, $attachments, $run);
            if ($mode->providerOptions !== []) {
                $generation->withProviderOptions($mode->providerOptions);
            }
            $systemPrompt = app(MemoryHooks::class)->systemPrompt($this->skills->augmentPrompt($mode->systemPrompt, $mode->skills), $session, $prompt);
            if ($systemPrompt !== '') {
                $generation->withSystemPrompt($systemPrompt);
            }
            $tagger->offered($this->toolNames($tools));
            yield from $this->closedCalls($tagger, $closed);
            $gate = new StepGate($runId);
            $offer = GatedStepTool::all($tools, $gate);
            if ($offer === null) {
                $gate = null;
            }
            if ($tools !== []) {
                $generation->withTools($offer ?? $tools);
            }
            yield from $this->observed($tagger, $this->budgetedCalls($run, $provider, $model)->stream($generation, $run,
                function (array $messages, TextResponse $response) use ($session, $prompt, $attachments, $runId, $tools, &$recorded, &$finish, &$steps, &$awaitingApproval): void {
                    $this->recordTurn($session, [
                        ...(! $recorded && $prompt !== '' ? [new UserMessage($prompt, $attachments)] : []), ...$messages,
                    ], $runId, $tools);
                    $recorded = true;
                    $finish = $response->finishReason;
                    $steps++;
                    foreach ($messages as $message) {
                        if ($message instanceof AssistantMessage && $message->toolApprovalRequests !== []) {
                            $awaitingApproval = true;
                        }
                    }
                }, function (array $messages) use ($session, &$history, $runId, $tools, &$recorded): void {
                    $this->recordTurn($session, $this->newMessageObjects($messages, $history), $runId, $tools);
                    $history = $messages;
                    $recorded = true;
                }, $this->starter($session, $runId, $run), $gate, new TurnCallIds($session)));
        } catch (Throwable $failure) {
            $policy = $failure instanceof PolicyCheckFailed;
            $failure = $this->ended($failure, $session, $runId, $tools ?? []);
            $ended = true;
            $this->markFailed($session, $runId, $failure instanceof RunNotPermitted ? 'budget' : $failure::class, $failure);
            event(new RunFailed($session->key(), $runId, $failure::class, $run->parentRunId, $run->rootRunId(), RunningStep::startedCalls($runId)));

            throw $policy ? $failure : self::surfaced($failure);
        } finally {
            if (! $ended && ($session->run()['status'] ?? null) === 'running') {
                if (! $recorded && $prompt !== '') {
                    $session->thread()->recordForRun([new UserMessage($prompt, $attachments)], $runId);
                }
                if (in_array($finish, [FinishReason::Error, FinishReason::Unknown], true)) {
                    $unstored = $this->markFailed($session, $runId, $finish->value);
                    event(new RunFailed($session->key(), $runId, $finish->value, $run->parentRunId, $run->rootRunId(), RunningStep::startedCalls($runId)));
                    if ($unstored instanceof SessionLocked) {
                        throw $unstored;
                    }
                } else {
                    $session->completeRun($runId, $finish->value);
                    event(new RunFinished($session->key(), $runId, $finish->value, $steps, $awaitingApproval,
                        $run->parentRunId, $run->rootRunId()));
                }
            }
            $this->rememberSeq($session, $runId, $tagger);
            $this->leave($runId, $tagger);
        }
    }

    /**
     * The context a run EXECUTES under.
     *
     * A context carrying only a turnId and/or an actor is metadata: the run
     * takes exactly the path, and the budget, it would take with no context at
     * all. Only a context that states a run tree changes how a run executes.
     */
    private function executionContext(?RunContext $context): ?RunContext
    {
        return $context?->metadataOnly === true ? null : $context;
    }

    /**
     * The event of each call this run closed because nobody decided it. Keys
     * below zero, so none is one of core's (see observed()).
     *
     * @param  list<ToolResult>  $closed
     * @return Generator<int, StreamEvent>
     */
    private function closedCalls(RunStepTagger $tagger, array $closed): Generator
    {
        $messageId = EventID::generate();
        foreach ($closed as $index => $result) {
            $event = new ToolResultEvent(EventID::generate(), time(), $result, $messageId, false, Thread::NO_ANSWER_RESULT);
            $tagger->observe($event);
            yield $index - count($closed) => $event;
        }
    }

    /**
     * Pass core's events through UNCHANGED, keys included, observing each.
     *
     * @param  iterable<array-key, StreamEvent>  $events
     * @return Generator<array-key, StreamEvent>
     */
    private function observed(RunStepTagger $tagger, iterable $events): Generator
    {
        foreach ($events as $key => $event) {
            $tagger->observe($event);
            yield $key => $event;
        }
    }

    /**
     * @param  list<Tool>  $tools
     * @return list<string>
     */
    private function toolNames(array $tools): array
    {
        return array_map(fn (Tool $tool): string => $tool->name(), $tools);
    }

    /**
     * Where this run's step sequence ended, so a resumed run continues it.
     *
     * Last, and isolated: the run is already closed out, and failing to note
     * a sequence number must not turn a finished run into a failed one.
     */
    private function rememberSeq(Session $session, string $runId, RunStepTagger $tagger): void
    {
        if ($tagger->seq() === 0) {
            return;
        }
        try {
            $session->rememberStepSeq($runId, $tagger->seq());
        } catch (Throwable $failure) {
            report($failure);
        }
    }

    /**
     * Stores that the run failed. When the lock for that cannot be had, its
     * record stays "running" until the next turn: that failure is reported and
     * returned, so it never takes the place of the error that ended the run.
     * Nor does the refusal to close a run the session no longer holds. A lost
     * session lock is thrown, and has the run's own error as its previous one.
     */
    private function markFailed(Session $session, string $runId, string $failure, ?Throwable $own = null): ?SessionLocked
    {
        try {
            $session->failRun($runId, $failure);
        } catch (SessionLocked $unstored) {
            report($unstored);

            return $unstored;
        } catch (SessionLockLost $lost) {
            throw $own instanceof Throwable ? $lost->after($own) : $lost;
        } catch (\LogicException $refused) {
            if (! $own instanceof Throwable) {
                throw $refused;
            }
            report($refused);
        }

        return null;
    }

    private function budgetedCalls(RunContext $run, string $provider, string $model): BudgetedCalls
    {
        return new BudgetedCalls(CallBudget::forRun($run, $provider, $model, $this->pricing));
    }

    private function observerFor(?RunContext $run): ?CallCostObserver
    {
        return $run->observer ?? $run?->ledger->inheritCostObserver(null)
            ?? ($this->costObserver === null ? null : ($this->costObserver)());
    }

    private function observedRun(RunContext $run): RunContext
    {
        $observer = $this->observerFor($run);
        if ($observer === null) {
            return $run;
        }
        if ($run->budget->maxCostUsd === null) {
            throw RunNotPermitted::callBudget('budget_observer_uncapped');
        }

        return $run->observer !== null ? $run : new RunContext($run->ledger, $run->budget,
            $run->parentRunId, $run->parentThreadId, $run->depth, $run->pricing, $observer, $run->turnId, $run->actor);
    }

    private function assertMeteredCompaction(RunBudget $budget): void
    {
        if ($budget->maxCostUsd !== null && app(CompactionStrategy::class) instanceof SummarisingCompaction) {
            throw RunNotPermitted::callBudget('budget_compaction_unmetered');
        }
    }

    /**
     * The tools this run may actually offer the model, resolved and authorized.
     *
     * One method because every turn shape needs the same four steps in the same
     * order, and a second copy of them is how a text turn and a structured turn
     * end up with different authority for the same mode.
     *
     * @return list<array{name: string, owner: string, source: string}>
     */
    public function effectiveTools(Session $session, ?string $modeName = null): array
    {
        $mode = $this->modes->forAgent($session->agent())->resolve($modeName ?? $session->mode());

        return $this->ownedOffer($mode, $session, null, inspection: true)['descriptors'];
    }

    /**
     * What a workflow may offer the model for this session: each tool's name,
     * description and schema, with nothing that can execute.
     *
     * @internal Read through {@see FlowToolset}.
     *
     * @param  list<string>|null  $toolNames  narrows the mode, and cannot widen it
     * @return list<Tool>
     */
    public function flowOffer(Session $session, ?array $toolNames = null): array
    {
        return array_map(static function (array $entry): Tool {
            $tool = $entry['tool'];
            $copy = (new Tool)->as($tool->name())->for($tool->description())->clientExecuted();
            foreach ($tool->parameters() as $name => $schema) {
                $copy->withParameter($schema, in_array($name, $tool->requiredParameters(), true));
            }
            $options = $tool->providerOptions();
            if (is_array($options)) {
                $copy->withProviderOptions($options);
            }

            return $copy;
        }, array_values($this->flowEntries($session, $toolNames)));
    }

    /**
     * Decide one model step as a whole, before any of its calls is handed over.
     *
     * @internal Called through {@see FlowToolset}.
     *
     * @param  list<string>|null  $toolNames
     * @param  list<string>  $offered  what this request offered the model
     * @param  list<array{name: string, id: string, arguments: array<array-key, mixed>|null, callIds?: list<string>}>  $calls
     *
     * @throws ToolNotAvailable when any call in the step may not run
     */
    public function admitFlowCalls(Session $session, ?array $toolNames, array $offered, array $calls): void
    {
        $entries = $this->flowEntries($session, $toolNames);
        $ids = [];
        $admitted = [];

        foreach ($calls as $call) {
            $name = $call['name'];
            // Only an id the provider issued can repeat. A call without one is
            // distinct, and every check below still applies to it.
            foreach ($call['callIds'] ?? [] as $callId) {
                if (isset($ids[$callId])) {
                    throw ToolNotAvailable::repeatedCall($name);
                }
            }
            foreach ($call['callIds'] ?? [] as $callId) {
                $ids[$callId] = true;
            }
            if (! in_array($name, $offered, true) || ! isset($entries[$name])) {
                throw ToolNotAvailable::named($name, $offered);
            }
            if ($call['arguments'] === null) {
                throw ToolNotAvailable::unreadableArguments($name);
            }
            $admitted[] = [$entries[$name], $call['arguments']];
        }

        $refusal = null;
        foreach ($admitted as [$entry, $arguments]) {
            $refused = $this->flowRefusal($session, $entry, $arguments);
            $refusal ??= $refused;
        }

        if ($refusal instanceof ToolNotAvailable) {
            throw $refusal;
        }
    }

    /**
     * Run one workflow tool call, deciding it again at the moment it runs.
     *
     * @internal Called through {@see FlowToolset}.
     *
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $arguments
     * @param  (callable(): void)|null  $starting  called once the call is allowed, just before its handler
     *
     * @throws ToolNotAvailable when the call may not run
     */
    public function runFlowTool(Session $session, ?array $toolNames, string $name, array $arguments, ?callable $starting = null): mixed
    {
        // The decision and the handler both run inside the session lock.
        return $this->flowLocked(
            $session,
            fn (Session $session): mixed => $this->runFlowToolLocked($session, $toolNames, $name, $arguments, $starting),
            static fn (SessionLocked $locked): ToolNotAvailable => ToolNotAvailable::sessionInUse($name, $locked),
        );
    }

    /**
     * Run a workflow's use of the session inside the lock an ordinary turn
     * holds, with the same timeout. While another holder has it the callback
     * does not run and the refusal is thrown instead; nothing waits beyond the
     * configured lock_wait. The lock is released on every exit.
     *
     * @internal Called by {@see runFlowTool()} and {@see PrismLlmClient}.
     *
     * @template TReturn
     *
     * @param  Closure(Session): TReturn  $callback
     * @param  Closure(SessionLocked): ToolNotAvailable  $refusal
     * @return TReturn
     */
    public function flowLocked(Session $session, Closure $callback, Closure $refusal): mixed
    {
        $entered = false;

        try {
            return $session->fencedLock(function (Session $session) use ($callback, &$entered): mixed {
                $entered = true;

                return $callback($session);
            }, ttlSeconds: $this->integerConfig('lock_ttl', 300, $session), waitSeconds: $this->integerConfig('lock_wait', 0, $session));
        } catch (SessionLocked $locked) {
            if ($entered) {
                // Thrown from inside the callback, not by taking this lock.
                throw $locked;
            }

            throw $refusal($locked);
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $arguments
     * @param  (callable(): void)|null  $starting
     */
    private function runFlowToolLocked(Session $session, ?array $toolNames, string $name, array $arguments, ?callable $starting): mixed
    {
        $entries = $this->flowEntries($session, $toolNames);

        if (! isset($entries[$name])) {
            throw ToolNotAvailable::named($name, array_keys($entries));
        }

        $refusal = $this->flowRefusal($session, $entries[$name], $arguments);

        if ($refusal instanceof ToolNotAvailable) {
            throw $refusal;
        }

        if ($starting !== null) {
            $starting();
        }

        return $entries[$name]['tool']->handle(...$arguments);
    }

    /**
     * The most model steps one workflow loop may take on this session.
     *
     * @internal Called through {@see FlowToolset}.
     */
    public function flowStepLimit(Session $session): int
    {
        $session->forgetCachedState();

        return $this->ceilingFor($session, $this->modes->forAgent($session->agent())->resolve($session->mode()));
    }

    /**
     * The tools a workflow may run right now, read fresh from the session's
     * store. Subagents are left out: a subagent call spends from a run budget,
     * and a workflow node has no run to charge.
     *
     * @param  list<string>|null  $toolNames
     * @return array<string, array{tool: Tool, gated: bool}>
     */
    private function flowEntries(Session $session, ?array $toolNames): array
    {
        $session->forgetCachedState();
        $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());

        [$resolved, $offered] = $session->resolveReadOnly($mode->name, function (Session $view) use ($mode, $toolNames): array {
            $wantsSkills = $toolNames === null || in_array('skill_read', $toolNames, true);
            $names = $this->toolNamesFor($mode, $toolNames);
            $additional = [];
            if ($view->agent() === null && $mode->skills !== [] && $wantsSkills) {
                $names[] = 'skill_read';
            }
            if ($view->agent() !== null && $wantsSkills && in_array('skill_read', $mode->tools, true)) {
                $additional['skill_read'] = ['tool' => $this->skills->readerTool($mode->skills), 'owner' => 'harness', 'source' => 'builtin'];
            }
            $subagents = array_map(static fn ($subagent): string => $subagent->name, array_values($mode->subagents));
            $detailed = $this->tools->resolveDetailed(array_values(array_unique(array_diff($names, $subagents))), $view, $additional);
            $resolved = [];
            foreach (array_diff_key($detailed, array_flip($subagents)) as $name => $entry) {
                $resolved[$name] = $entry['tool'];
            }
            if ($view->agent() !== null && isset($resolved['complete_task'])) {
                $authorizer = $this->authorizer->forSession($view);
                if (! $authorizer->enabled() || ! $authorizer->hasCallPolicy()) {
                    throw new \LogicException('Named task completion requires enabled authorization and an explicit call policy.');
                }
            }

            return [$resolved, $this->authorizer->allowed($view, $resolved)];
        });

        $entries = [];
        foreach ($this->approvalScopedOffer($session, $offered) as $tool) {
            $name = $tool->name();
            $entries[$name] = ['tool' => $resolved[$name], 'gated' => $mode->needsApproval($name)];
        }

        return $entries;
    }

    /**
     * Why this call may not run, or null. Records each refusal.
     *
     * @param  array{tool: Tool, gated: bool}  $entry
     * @param  array<array-key, mixed>  $arguments
     */
    private function flowRefusal(Session $session, array $entry, array $arguments): ?ToolNotAvailable
    {
        $tool = $entry['tool'];

        foreach (array_keys($arguments) as $key) {
            if (is_int($key) || preg_match('/\A[+-]?[0-9]+\z/', $key) === 1) {
                return $this->recordFlowRefusal($session, $tool, $arguments, 'arguments', ToolNotAvailable::positionalArguments($tool->name()));
            }
        }

        try {
            if ($tool->needsApproval($arguments)) {
                return $this->recordFlowRefusal($session, $tool, $arguments, 'approval', ToolNotAvailable::awaitingApproval($tool->name()));
            }
            if (! $this->authorizer->allowsCall($session, $tool, $arguments)) {
                return $this->recordFlowRefusal($session, $tool, $arguments, 'authorization', ToolNotAvailable::refusedByPolicy($tool->name()));
            }
            // Read last, so a change made while the checks above ran still counts.
            if ($entry['gated']) {
                return $this->recordFlowRefusal($session, $tool, $arguments, 'approval', ToolNotAvailable::awaitingApproval($tool->name()));
            }
        } catch (Throwable $failure) {
            return $this->recordFlowRefusal($session, $tool, $arguments, 'check_failed', ToolNotAvailable::failed($tool->name(), $failure));
        }

        return null;
    }

    /** @param array<array-key, mixed> $arguments */
    private function recordFlowRefusal(Session $session, Tool $tool, array $arguments, string $reason, ToolNotAvailable $refusal): ToolNotAvailable
    {
        event(new FlowToolRefused($session->key(), self::FLOW_RUN, $tool->name(), $reason));

        return $refusal;
    }

    /**
     * @param  list<string>|null  $requested
     * @return array{tools: list<Tool>, descriptors: list<array{name: string, owner: string, source: string}>}
     */
    private function ownedOffer(AgentMode $mode, Session $session, ?array $requested, ?RunContext $run = null, string $runId = 'inspection', bool $inspection = false): array
    {
        return $session->resolveReadOnly($mode->name, function (Session $view) use ($mode, $requested, $run, $runId, $inspection): array {
            $names = $this->toolNamesFor($mode, $requested, $view->agent() !== null);
            if ($view->agent() === null && $mode->skills !== []) {
                $names[] = 'skill_read';
            }
            $additional = [];
            if ($view->agent() !== null && in_array('skill_read', $mode->tools, true)) {
                $additional['skill_read'] = ['tool' => $this->skills->readerTool($mode->skills), 'owner' => 'harness', 'source' => 'builtin'];
            }
            foreach ($mode->subagents as $subagent) {
                if ($view->agent() !== null && ! in_array($subagent->name, $mode->tools, true)) {
                    continue;
                }
                if ($this->subagentRunner === null) {
                    throw new \LogicException('No Harness subagent runner is configured.');
                }
                if (! $inspection && $run === null) {
                    throw new \LogicException('Named subagent streaming requires a RunContext.');
                }
                if ($view->agent() === null) {
                    $names[] = $subagent->name;
                }
                $additional[$subagent->name] = ['tool' => ($this->subagentRunner)()->tool($subagent, $view, $run, $runId), 'owner' => 'harness.subagent', 'source' => 'builtin'];
            }
            $detailed = $this->tools->resolveDetailed($names, $view, $additional);
            $resolved = [];
            foreach ($detailed as $name => $entry) {
                $resolved[$name] = $mode->needsApproval($name) ? (clone $entry['tool'])->requiresApproval(true) : $entry['tool'];
            }
            if ($view->agent() !== null && isset($resolved['complete_task'])) {
                $authorizer = $this->authorizer->forSession($view);
                if (! $authorizer->enabled() || ! $authorizer->hasCallPolicy()) {
                    throw new \LogicException('Named task completion requires enabled authorization and an explicit call policy.');
                }
            }
            $offered = $inspection ? $this->authorizer->allowed($view, $resolved) : $this->offered($view, $resolved);
            $descriptors = [];
            foreach ($offered as $tool) {
                $descriptors[] = ['name' => $tool->name(), 'owner' => $detailed[$tool->name()]['owner'], 'source' => $detailed[$tool->name()]['source']];
            }

            return ['tools' => $offered, 'descriptors' => $descriptors];
        });
    }

    /**
     * @param  list<string>|null  $toolNames
     * @return list<Tool>
     */
    private function authorizedTools(AgentMode $mode, Session $session, ?array $toolNames, RunContext $run, string $runId): array
    {
        if ($session->agent() !== null) {
            return $this->approvalScopedOffer($session, $this->ownedOffer($mode, $session, $toolNames, $run, $runId)['tools']);
        }
        $names = $this->toolNamesFor($mode, $toolNames);
        if ($mode->skills !== []) {
            $names[] = 'skill_read';
        }
        $resolved = $this->tools->resolve(array_values(array_unique($names)), $session);

        // Subagents are authority, so they go through the SAME authorization
        // pass as any other tool rather than around it.
        foreach ($this->subagentTools($mode, $session, $run, $runId) as $name => $tool) {
            $resolved[$name] = $tool;
        }

        // Marked BEFORE authorization, so an approval-gated tool that the policy
        // then removes never reaches the model at all — rather than being
        // offered and stopping the run on a request nobody can grant.
        foreach ($resolved as $name => $tool) {
            if ($mode->needsApproval($name)) {
                $resolved[$name] = (clone $tool)->requiresApproval(true);
            }
        }

        return $this->approvalScopedOffer($session, $this->offered($session, $resolved));
    }

    /**
     * The tools the application lets this run offer. A policy that cannot
     * answer ends the run with its own error, as before a call.
     *
     * @param  array<string, Tool>  $tools
     * @return list<Tool>
     */
    private function offered(Session $session, array $tools): array
    {
        try {
            return $this->authorizer->allowed($session, $tools);
        } catch (Throwable $failure) {
            throw new PolicyCheckFailed($failure);
        }
    }

    /**
     * @param  list<Tool>  $tools
     * @return list<Tool>
     */
    private function approvalScopedOffer(Session $session, array $tools): array
    {
        $scope = $session->thread()->approvalToolNames();

        // Intersect AFTER resolving and authorizing the current mode, including
        // builtins. A changed mode or registry cannot expand the stored offer.
        return $scope === null ? $tools : array_values(array_filter($tools,
            static fn (Tool $tool): bool => in_array($tool->name(), $scope, true)));
    }

    /** The codes with which core refuses to send a request built from the stored conversation. */
    private const CORE_REFUSALS = ['unreplayable_stored_content', 'unresolved_tool_result', 'duplicate_tool_call_id'];

    /**
     * A failure as the caller receives it: core's refusal to send a request
     * built from the stored conversation is the harness's refusal, carrying
     * the code core refused with, and core's refusal of an empty id is the
     * harness's invalid_tool_call_id. A core
     * refusal is known by its code, so one a newer core adds under that code
     * is mapped too; any other failure is left as raised.
     */
    private static function surfaced(Throwable $failure): Throwable
    {
        if ($failure instanceof PrismStoredContentRefused) {
            return UnreplayableStoredContent::from($failure);
        }
        if ($failure instanceof PrismException && method_exists($failure, 'code')) {
            $code = $failure->code();
            if ($code === 'invalid_tool_call_id') {
                return InvalidToolCallId::from($failure);
            }
            if (is_string($code) && in_array($code, self::CORE_REFUSALS, true)) {
                return UnreplayableStoredContent::from($failure);
            }
        }

        return $failure;
    }

    /**
     * Refuse a structured turn, before anything of it is stored, when a call
     * of one of its steps reuses the call id of an earlier step's call. Asked
     * of the steps, since a step left waiting on an approval is not written
     * (see StructuredTranscript).
     */
    private function refuseReusedCallIds(Session $session, StructuredResponse $response): void
    {
        $steps = [];
        foreach ($response->steps->isEmpty() ? [$response] : $response->steps as $step) {
            if (StepCallIds::repeatCalls($step->toolCalls)) {
                // Refused as a repeat within the step (see StructuredTranscript).
                return;
            }
            $steps[] = new AssistantMessage('', $step->toolCalls);
        }
        $session->thread()->refuseReusedCallIds($steps);
    }

    /**
     * The core hands a sent step over before it runs any of its calls. They
     * are remembered as running, so a host step recorded from inside one
     * cannot take its id (see Thread::record()). The model has answered then. A
     * step reusing the id of an earlier step's call, or giving two of its calls
     * one id, is refused here, so none of its calls runs.
     *
     * @template TGeneration of TextPendingRequest|StructuredPendingRequest
     *
     * @param  TGeneration  $generation
     * @return TGeneration
     */
    private function rememberingRunningCalls(TextPendingRequest|StructuredPendingRequest $generation, Session $session, StepSpend $spend, RunContext $run, string $runId): TextPendingRequest|StructuredPendingRequest
    {
        $earlier = [];
        $byName = PairingFormat::byName($generation->providerKey());
        $generation->withStepAdmission(static function (array $calls, TextRequest|StructuredRequest $request, StepContext $context) use ($session, $spend, $run, $runId, $byName, &$earlier): null {
            $spend->replied();
            RunningStep::reached($runId, $calls, $request->messages(), $context->stepIndex);
            $keys = [];
            foreach ($calls as $call) {
                if ($call instanceof ToolCall) {
                    $keys[$session->thread()->pairingKey($call)] = true;
                }
            }
            if (! $byName && array_intersect_key($keys, $earlier + $session->thread()->sentCallKeys()) !== []) {
                throw DuplicateToolCallId::reusedByProviderStep();
            }
            // Two calls can share an item id and have call ids of their own.
            if (! $byName && StepCallIds::repeatCalls($calls)) {
                throw DuplicateToolCallId::inStep();
            }
            $earlier += $keys;
            $run->ledger->startCalls(count($calls));
            Session::rememberRunningCalls($session->key(), $keys);
            RunningStep::admitted($runId);

            return null;
        });

        return $generation;
    }

    /**
     * Follows what a streamed run does (see RunningStep).
     *
     * @param  array<array-key, mixed>  $attachments
     */
    private function followingSteps(TextPendingRequest $generation, string $runId, string $prompt, array $attachments, ?RunContext $run): void
    {
        RunningStep::follow($runId, $prompt === '' ? null : new UserMessage($prompt, $attachments), $run);
        $generation->withStepAdmission(static function (array $calls, TextRequest $request, StepContext $context) use ($runId): null {
            RunningStep::reached($runId, $calls, $request->messages(), $context->stepIndex);
            RunningStep::admitted($runId);

            return null;
        });
    }

    /**
     * The error the application receives; a policy's own when one could not be
     * asked. When the run started a call, what it did and has not stored yet
     * is stored first: the model is told of it later.
     * A run that lost the session's lock stores nothing more: another one can
     * hold the session by then.
     *
     * @param  list<Tool>  $tools
     */
    private function ended(Throwable $failure, Session $session, string $runId, array $tools): Throwable
    {
        $rows = $failure instanceof SessionLockLost ? [] : RunningStep::rows($runId);
        if ($rows === [] && ! $failure instanceof SessionLockLost) {
            $rows = $this->ranAlone($session, $runId);
        }
        if ($rows !== []) {
            $this->storeWhatRan($session, $rows, $runId, $tools);
        }

        return PolicyCheckFailed::unwrapped($failure);
    }

    /**
     * What a provider class of the application ran itself (see
     * RunningStep::alone()). A failure to read it is reported, never put in
     * place of the turn's own error.
     *
     * @param  list<Message>|null  $turn
     * @return list<Message>
     */
    private function ranAlone(Session $session, string $runId, ?array $turn = null): array
    {
        try {
            return RunningStep::alone($runId, $session->thread()->heldCallIds(), $turn);
        } catch (Throwable $unread) {
            report($unread);

            return [];
        }
    }

    /**
     * Store the messages of a turn that ends with an error after one of its
     * tools was started, without the provider content that cannot be sent back
     * (see LeftOutContent). A failure to store is reported, never put in place
     * of the turn's own error.
     *
     * @param  list<Message>  $messages
     * @param  list<Tool>  $tools
     */
    private function storeWhatRan(Session $session, array $messages, string $runId, array $tools): void
    {
        try {
            $this->storeTurn($session, LeftOutContent::sendable($messages, $session->provider() ?? $this->stringConfig('provider', $session)), $runId, $tools);
        } catch (Throwable $unrecorded) {
            report($unrecorded);
        }
        RunningStep::stored($runId, $messages);
    }

    /**
     * @param  iterable<Message>  $messages
     * @param  list<Tool>  $tools
     */
    private function recordTurn(Session $session, iterable $messages, string $runId, array $tools): void
    {
        // Materialised once: the thread and the observers both read it.
        $messages = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        try {
            $received = $this->received($session, $messages);
        } catch (DuplicateToolCallId|InvalidToolCallId|UnavailableToolCall|UnreplayableStoredContent $refused) {
            // The turn is refused. A tool of it that was started is never
            // dropped with it.
            if (RunningStep::ran($runId)) {
                $alone = $refused instanceof UnreplayableStoredContent ? [] : $this->ranAlone($session, $runId, $messages);
                $this->storeWhatRan($session, $alone === [] ? $messages : $alone, $runId, $tools);
            }

            throw $refused;
        }
        $this->storeTurn($session, $received, $runId, $tools);
    }

    /**
     * The messages of a turn as they are stored, or the refusal of a step
     * that cannot be sent back as it is.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    private function received(Session $session, array $messages): array
    {
        // A step holds only the calls its raw blocks give it (see
        // FallbackCalls): one made before a fallback is dropped.
        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage) {
                $messages[$index] = FallbackCalls::served($message) ?? throw UnreplayableStoredContent::atReceipt();
            }
        }
        // A provider step whose calls repeat an id is refused here, before
        // anything of the turn is written: its results could not say which
        // call each answers, and a provider can refuse every later request
        // that replays it.
        StepCallIds::assertReceivable($messages, $session->provider() ?? $this->stringConfig('provider', $session));
        // So is one reusing the call id of an earlier step's call.
        $session->thread()->refuseReusedCallIds($messages);

        return $messages;
    }

    /**
     * @param  list<Message>  $messages
     * @param  list<Tool>  $tools
     */
    private function storeTurn(Session $session, array $messages, string $runId, array $tools): void
    {
        $session->thread()->recordForRun($messages, $runId, array_map(static fn (Tool $tool): string => $tool->name(), $tools), Session::answering($session->key()));
        RunningStep::stored($runId, $messages);
        // AFTER the durable record, so an observer can never lose a turn the
        // thread kept, and its failure (isolated in MemoryHooks) cannot undo one.
        app(MemoryHooks::class)->recorded($session, $runId, $messages);
    }

    /**
     * The tool names a run may resolve.
     *
     * THE MODE IS A CEILING, NOT A DEFAULT. A caller-supplied list narrows it
     * and can never widen it. Before this, `$toolNames ?? $mode->tools` let the
     * caller's list REPLACE the mode's, so a mode named `readonly` guaranteed
     * nothing: any caller could name any registered tool, and `'*'` reached
     * everything the registry held.
     *
     * That was survivable while a run was something an application started for
     * itself. It stops being survivable with subagents, whose entire safety
     * story is a narrowed toolset — a child that can widen its own authority
     * back to the registry is not narrowed, it is merely described that way.
     *
     * `'*'` is read in whichever position it appears:
     *  - in the MODE, it is an unrestricted ceiling, so the caller's list stands;
     *  - from the CALLER, it means "everything this mode allows" — never more.
     *
     * @param  list<string>|null  $requested
     * @return list<string>
     */
    private function toolNamesFor(AgentMode $mode, ?array $requested, bool $strict = false): array
    {
        $ceiling = $mode->tools;

        if ($requested === null || in_array('*', $requested, true)) {
            return $ceiling;
        }

        if (in_array('*', $ceiling, true)) {
            return $requested;
        }

        if ($strict && array_diff($requested, $ceiling) !== []) {
            throw new \LogicException('A requested tool is not available in the active agent mode.');
        }

        return array_values(array_intersect($requested, $ceiling));
    }

    /**
     * The step ceiling for THIS run: the mode's default unless the caller asked
     * for something else, and never more than the operator allows.
     *
     * A mode's constant is a sensible default, not a fact about every task run
     * in that mode. A caller holding a frozen, approved budget knows the size
     * of the job better than the config does — and when the two disagree the
     * agent is told one number and cut off at another, which discards work
     * rather than bounding it.
     *
     * `max_steps_ceiling` is the operator's word and outranks both. Without it
     * this method would let any caller lift its own limit, which is the exact
     * shape `RunBudget::nestedWithin()` refuses for subagents.
     */
    private function ceilingFor(Session $session, AgentMode $mode): int
    {
        if ($session->agent() !== null) {
            $requested = $session->maxSteps() ?? $mode->maxSteps;
            $ceiling = $this->nullableIntConfig('max_steps_ceiling', $session);

            return $ceiling === null ? $requested : min($requested, $ceiling);
        }
        $requested = $session->maxSteps();

        if ($requested === null) {
            return $mode->maxSteps;
        }

        $ceiling = $this->nullableIntConfig('max_steps_ceiling');

        return $ceiling === null ? $requested : min($requested, $ceiling);
    }

    /**
     * The nested agents this mode may call, as tools.
     *
     * Empty unless the mode declares them — a run cannot reach a subagent it
     * was not given, and being nested grants nothing by itself.
     *
     * @return array<string, Tool>
     */
    private function subagentTools(AgentMode $mode, Session $session, RunContext $run, string $runId): array
    {
        if ($mode->subagents === [] || ! $this->subagentRunner instanceof Closure) {
            return [];
        }

        $runner = ($this->subagentRunner)();
        $tools = [];

        foreach ($mode->subagents as $subagent) {
            $tools[$subagent->name] = $runner->tool($subagent, $session, $run, $runId);
        }

        return $tools;
    }

    /**
     * What this turn ADDED to the conversation. That is not `$response->messages`.
     *
     * A real provider handler builds `$response->messages` from the request it
     * sent, and the request carries the history. Recording that list whole
     * re-appended the entire conversation on every turn, so a thread doubled
     * each time. The Lab's commentary thread reached 2,046 rows holding 20
     * distinct messages after ten runs, 2^11 - 2 exactly. It went unseen for
     * every release from v0.2.0 on because `Prism::fake()` returns only the
     * messages a test gives it, and every test gave it one exchange.
     *
     * The history is dropped by IDENTITY. It is exactly the objects this run
     * handed to Prism, and a handler that echoes them returns those same
     * instances, so every message that is not one of them is new. A response
     * with none of them (a fake, or a handler that returns only the new
     * exchange) is recorded whole.
     *
     * By identity, not as a prefix. Resuming an approval, Prism removes the
     * tool result messages after the assistant and appends one merged message,
     * so the response no longer BEGINS with the history. Matched as a prefix,
     * that recorded the whole conversation again, the doubling this method
     * exists to prevent, on the approval path only.
     *
     * @param  list<Message>  $history
     * @return list<Message>
     */
    private function newMessages(TextResponse $response, array $history): array
    {
        return $this->newMessageObjects($response->messages->values()->all(), $history);
    }

    /**
     * A structured turn's transcript, with the result of the approvals core
     * resolved inside the turn.
     *
     * When a structured turn resumes approved calls, core runs them inside
     * its generation and merges their results into the messages it sends (the
     * first step's messages), not into the steps the transcript is rebuilt
     * from. Without that message the record lost the results, and the next
     * resume ran the approved calls again. It goes right after the prompt,
     * where core put it in the request.
     *
     * @param  list<Message>  $history
     * @param  list<string>  $offered  the names of the tools the run offered
     * @return list<Message>
     */
    private function resolvedFirstInTranscript(StructuredResponse $response, ?UserMessage $prompt, array $history, bool $ran, array $offered): array
    {
        $transcript = StructuredTranscript::of($response, $prompt, $ran, $offered);
        $first = $response->steps->first();
        if (! $first instanceof StructuredStep) {
            return $transcript;
        }
        // The resolution's merged message is the one core builds with the
        // approval decisions on it; the step's own tool results carry none.
        $resolution = array_values(array_filter(
            $this->newMessageObjects(array_values($first->messages), $prompt instanceof UserMessage ? [...$history, $prompt] : $history),
            fn (Message $message): bool => $message instanceof ToolResultMessage && $message->toolApprovalResponses !== [],
        ));
        if ($resolution === []) {
            return $transcript;
        }
        $at = $prompt instanceof UserMessage ? 1 : 0;

        return [...array_slice($transcript, 0, $at), ...$resolution, ...array_slice($transcript, $at)];
    }

    /**
     * A plain send() or structured turn, with the results of the approved
     * calls core resolved inside it recorded when the turn throws.
     *
     * Core keeps those results until the generation returns, so a turn that
     * throws after they ran (a tool built withoutErrorHandling(), a provider
     * failure on a later step) lost them, and the next resume ran the calls
     * again. They are recorded before the failure goes on, as one tool result
     * row with only what is new; a failure to record is reported, never put
     * in place of the turn's own failure.
     *
     * When an approved call's tool cannot be watched (see ObservedTool), the
     * approvals are resolved here first, before the turn, and recorded at
     * once, as on the step-by-step paths; their telemetry then follows those
     * paths too (no ToolInvoked unless the application has a telemetry
     * context open).
     *
     * @template T
     *
     * @param  Closure(list<Message>): void  $resolved  records the messages a resolution here produced
     * @param  list<Message>  $history
     * @param  list<Tool>  $tools
     * @param  Closure(): T  $generate
     * @param  (Closure(ToolCall, Closure(): bool): ?string)|null  $started  asked right before an approved call runs
     * @return T
     */
    private function recordingResolution(?ResolutionRecorder $recorder, bool $watching, TextPendingRequest|StructuredPendingRequest $generation, Closure $resolved, Session $session, array $history, string $runId, array $tools, Closure $generate, ?Closure $started = null, bool $trailing = false): mixed
    {
        if (($recorder !== null || $trailing) && ! $watching) {
            (new ApprovedTools)->resolve($generation, $resolved, $started);
            $recorder = null;
        }
        // Core resolves the approved calls inside the generation: each one's
        // started row is written right before it runs.
        $recorder?->startWith($started);
        try {
            return $generate();
        } catch (Throwable $failure) {
            $resolved = $recorder === null ? null : ResolvedApprovals::merged($history, $recorder->results());
            if ($resolved !== null) {
                try {
                    $this->recordTurn($session, $this->newMessageObjects($resolved, $history), $runId, $tools);
                } catch (Throwable $unrecorded) {
                    report($unrecorded);
                }
            }

            throw self::surfaced($failure);
        }
    }

    /** @param list<Message> $messages
     * @param  list<Message>  $history
     * @return list<Message>
     */
    private function newMessageObjects(array $messages, array $history): array
    {
        $sent = [];

        foreach ($history as $message) {
            $sent[spl_object_id($message)] = true;
        }

        // A call with unusable arguments can get its result inside this turn.
        // Core then hands its step back as a copy without them (see
        // SentHistory), and that copy is not a new message either.
        $there = array_fill_keys(array_map(spl_object_id(...), $messages), true);
        $copied = array_filter($history, static fn (Message $message): bool => $message instanceof AssistantMessage && ! isset($there[spl_object_id($message)])
            && array_filter($message->toolCalls, static fn (ToolCall $call): bool => $call->hasMalformedArguments()) !== []);
        $isCopy = static function (Message $message) use (&$copied): bool {
            foreach ($copied as $at => $step) {
                if ($step instanceof AssistantMessage && $message instanceof AssistantMessage && count($step->toolCalls) === count($message->toolCalls)
                    && $message == $step->withToolCalls(array_map(static fn (ToolCall $call, ToolCall $now): ToolCall => $call == $now ? $call : $call->withoutMalformedArguments(), $step->toolCalls, $message->toolCalls))) {
                    // One copy for each step: a second one came from the provider.
                    unset($copied[$at]);

                    return true;
                }
            }

            return false;
        };

        return array_values(array_filter(
            $messages,
            static fn (Message $message): bool => ! isset($sent[spl_object_id($message)]) && ! $isCopy($message),
        ));
    }

    /**
     * The tools a run actually invoked, in order.
     *
     * @return list<string>
     */
    private function toolCallNames(TextResponse $response): array
    {
        $names = [];

        foreach ($response->steps as $step) {
            foreach ($step->toolCalls as $call) {
                $names[] = $call->name;
            }
        }

        return $names;
    }

    private function floatConfig(string $key): ?float
    {
        return RunBudget::usd($this->config[$key] ?? null);
    }

    private function nullableIntConfig(string $key, ?Session $session = null): ?int
    {
        $value = $session === null ? ($this->config[$key] ?? null) : $this->agentValue($session, $key);

        return match ($key) {
            'max_seconds' => RunBudget::seconds($value),
            'max_output_tokens_per_call' => RunBudget::outputTokens($value),
            default => RunBudget::steps($value),
        };
    }

    /**
     * What a response cost, or null when the provider did not say.
     *
     * Passed through as null rather than coerced to zero — see
     * {@see RunLedger::recordCost()} for why that distinction is the whole
     * difference between an enforced cost cap and a decorative one.
     */
    private function costOf(TextResponse $response): ?float
    {
        return $response->usage->cost;
    }

    private function stringConfig(string $key, ?Session $session = null): string
    {
        $value = $session === null ? ($this->config[$key] ?? null) : $this->agentValue($session, $key);
        if (! is_string($value) || $value === '') {
            throw new \RuntimeException(sprintf('Harness runtime [%s] is not configured.', $key));
        }

        return $value;
    }

    private function integerConfig(string $key, int $default, ?Session $session = null): int
    {
        $value = $session === null ? ($this->config[$key] ?? $default) : $this->agentValue($session, $key);

        return is_int($value) && $value >= 0 ? $value : $default;
    }

    private function agentValue(Session $session, string $key): mixed
    {
        $options = $session->agent() === null ? [] : ($this->agents[$session->agent()] ?? []);

        return is_array($options) && array_key_exists($key, $options) ? $options[$key] : ($this->config[$key] ?? null);
    }

    /**
     * Steps the turn has already taken, when this send continues it.
     *
     * An empty prompt records no user row, so it continues the turn at the
     * tail: a resume with an approval waiting, or a send after the run
     * stopped at its step limit. Either way it continues that turn's step
     * count and never opens a new allowance. A new prompt is a new run. A
     * child run is left alone: its steps are already on the tree ledger its
     * caller passes back in.
     */
    private function pausedSteps(Session $session, string $prompt, ?RunContext $context): int
    {
        if ($prompt !== '' || $context !== null) {
            return 0;
        }

        return $session->thread()->turnSteps();
    }

    /**
     * Before a turn reads the conversation: a paused step whose call ids
     * repeat gives each of its calls still without a result the denial
     * as its result, matched by position, so none of them runs and each has
     * exactly one outcome (see {@see Thread::endRepeatedIdStep()}).
     */
    private function endRepeatedIdStep(Session $session, string $runId): void
    {
        // Before the first look at the rows: what is stored from here on was
        // not read by this run, and a message among it holds the approved calls.
        $readUpTo = (int) $session->thread()->storedMessages()->max('position');
        // The step this run answers: its result rows name it, and a
        // host row written from inside this run leaves it to the run.
        $session->thread()->readOnce(function () use ($session, $runId): void {
            Session::rememberAnswering($session->key(), $session->thread()->pausedStepPosition());
            $this->endSettledCalls($session, $runId);
        });
        // What the run reads: a denial recorded after this refuses a call it
        // has not started.
        Session::rememberReadUpTo($session->key(), $readUpTo, $runId);
    }

    /**
     * Give each call of the paused step whose outcome is settled already its
     * one stored outcome: every call of a step whose ids repeat, and
     * a requested call whose tool this session's mode does not offer or that
     * takes no approval. No resolution answers
     * any of them. Done before a run reads the conversation, and also when
     * a resume is refused for its budget, so a refused turn leaves no call
     * of the step without its outcome.
     */
    private function endSettledCalls(Session $session, string $runId): void
    {
        $this->endSettledCallsOfPausedStep($session, $runId);
        // A stored step whose calls share an id is no longer sent: it is
        // marked recovered, and the conversation continues without it.
        $recovered = $session->thread()->recoverRepeatedIdStepsInRun($approved);
        foreach ($recovered as $step) {
            event(new StepMarkedUnreplayable($session->key(), $step['position'], $step['call_ids']));
        }
        $this->tellNotCarriedOut($session, $runId, $approved);
        if ($recovered !== []) {
            // The step now paused may be an earlier one: settle its calls too.
            Session::rememberAnswering($session->key(), $session->thread()->pausedStepPosition());
            $this->endSettledCallsOfPausedStep($session, $runId);
        }
    }

    private function endSettledCallsOfPausedStep(Session $session, string $runId): void
    {
        $this->tellNotCarriedOut($session, $runId, $session->thread()->endRepeatedIdStep(Session::REPEATED_CALL_ID_REASON, $runId));
        foreach ($session->thread()->endCallsAMessageFollowed($runId) as $call) {
            event(new ApprovalNotCarriedOut($session->key(), $runId, $call['approval_id'], $call['tool_call_id'], $call['result']));
        }
        // An approval that was not given again before this turn does not run its
        // call: the application is told once, and settled() closes the call.
        $told = $session->capability(self::TOLD_ONCE) ?? [];
        $untold = array_diff_key($session->thread()->approvalsToGiveAgain(), $told);
        foreach ($untold as $approvalId => $callId) {
            event(new ApprovalNotCarriedOut($session->key(), $runId, (string) $approvalId, $callId, Thread::INTERRUPTED_RESULT));
        }
        if ($untold !== []) {
            $session->usingCapability(self::TOLD_ONCE, $told + array_fill_keys(array_keys($untold), true));
        }
        $session->thread()->endRequestedCallsNotOffered($this->requestedCallOutcome($session), $runId);
    }

    /**
     * Tells the application of the approved calls that ended with a step no
     * longer sent, except those an earlier turn told it of.
     *
     * @param  list<array{approval_id: string, tool_call_id: string, result: string}>  $approved
     */
    private function tellNotCarriedOut(Session $session, string $runId, array $approved): void
    {
        $told = $approved === [] ? [] : ($session->capability(self::TOLD_ONCE) ?? []);
        foreach ($approved as $call) {
            if (! isset($told[$call['approval_id']])) {
                event(new ApprovalNotCarriedOut($session->key(), $runId, $call['approval_id'], $call['tool_call_id'], $call['result']));
            }
        }
    }

    /** The durable session entry naming the approvals an event was sent for. */
    private const TOLD_ONCE = 'harness_approvals_told';

    /**
     * The tools this run offers, once every requested call of the paused step
     * whose tool is not one of them has its one stored outcome. The turn's own
     * list can leave the tool out, nothing may register it any more, or the
     * authorizer may refuse it. Such a call could not run in this run, and an
     * approval is for this resume: it does not wait until the tool is back.
     * Done before the run reads the conversation, so no request holds a call
     * without a result. Then each call nobody decided gets its result, and
     * `$closed` holds those.
     *
     * @param  list<Tool>  $tools
     * @param  list<ToolResult>|null  $closed
     *
     * @param-out list<ToolResult>  $closed
     *
     * @return list<Tool>
     */
    private function settled(Session $session, array $tools, AgentMode $mode, string $runId, ?array &$closed = null, ?RunContext $run = null): array
    {
        // Before any question is closed: a run refused here leaves each one open.
        $run?->ledger->assertCallAvailable($run->budget);
        $offered = [];
        foreach ($tools as $tool) {
            $offered[$tool->name()] = $tool->hasApprovalConfigured();
        }
        $closed = $session->thread()->endUnansweredCalls(static fn (string $name): bool => $offered[$name] ?? false,
            static fn (string $name): ?string => isset($offered[$name]) ? null : Thread::NOT_OFFERED_RESULT, $runId);

        // Asked again before each call: the mode can be switched during the run.
        return CurrentModeTool::all($tools, $session->key(), $session->agent(), $mode->name, $runId, array_keys($mode->subagents));
    }

    /**
     * The outcome a requested, open call of the paused step gets before the
     * run reads the conversation, by tool name, or null to leave it to the
     * resolution:
     *  - not offered: a tool the mode does not list (under a `*` mode, any
     *    name), or a listed one the registry does not resolve;
     *  - offered but taking no approval: neither the mode nor the tool asks
     *    for it.
     * The skill builtin and subagents are left to the resolution. A static
     * tool is read without building it. A factory's or provider's tool the
     * mode does not gate is built only here, for a requested call that has
     * no outcome yet, and a build that fails leaves the call to the run.
     *
     * @return Closure(string): ?string
     */
    private function requestedCallOutcome(Session $session): Closure
    {
        $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());
        $registry = $this->tools->forAgent($session->agent());

        return function (string $name) use ($mode, $registry, $session): ?string {
            if (($name === 'skill_read' && $mode->skills !== []) || array_key_exists($name, $mode->subagents)) {
                return null;
            }
            if (! in_array('*', $mode->tools, true) && ! in_array($name, $mode->tools, true)) {
                return Thread::NOT_OFFERED_RESULT;
            }
            // A tool the mode gates is the resolution's: nothing is built
            // for it here, so a build that fails fails the run's own turn,
            // and the next resume runs an approved call.
            if ($mode->needsApproval($name)) {
                return null;
            }
            $configured = $registry->approvalConfigured($name);
            if ($configured === null) {
                try {
                    $tool = $registry->resolve([$name], $session)[$name] ?? null;
                } catch (Throwable) {
                    // A build that fails says nothing about the tool: the
                    // run's own resolution surfaces the error.
                    return null;
                }
                if (! $tool instanceof Tool) {
                    return Thread::NOT_OFFERED_RESULT;
                }
                $configured = $tool->hasApprovalConfigured();
            }

            return $configured ? null : Thread::NOT_GATED_RESULT;
        };
    }

    /**
     * Whether `$name` is offered by `$mode` and takes no approval there: the
     * mode does not gate it, and the tool asks for none. A tool whose own
     * setting is not known without building it counts as taking none: a call
     * of it is then read as possibly run, never as held back. The skill
     * builtin and subagents are not such tools.
     */
    public static function takesNoApproval(AgentMode $mode, ToolRegistry $registry, string $name): bool
    {
        if (($name === 'skill_read' && $mode->skills !== []) || array_key_exists($name, $mode->subagents)) {
            return false;
        }
        if (! in_array('*', $mode->tools, true) && ! in_array($name, $mode->tools, true)) {
            return false;
        }

        return ! $mode->needsApproval($name) && $registry->approvalConfigured($name) !== true;
    }

    /**
     * Whether a plain stream would resume an approval whose tool cannot be
     * watched (see ObservedTool): then no started row could be written
     * right before core runs it, so the stream takes the step path, which
     * resolves approvals itself.
     *
     * @param  list<string>|null  $toolNames
     */
    private function resumesUnwatchedTool(Session $session, AgentMode $mode, ?array $toolNames): bool
    {
        $waiting = $session->thread()->approvalToolNames();
        if ($waiting === null || $waiting === []) {
            return false;
        }
        $names = array_values(array_intersect($this->toolNamesFor($mode, $toolNames), $waiting));
        foreach ($this->tools->resolve($names, $session) as $tool) {
            if (! DelegatingTool::canWrap($tool)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a resolver asks right before it runs an approved call:
     * record the call's write-ahead STARTED row. Null: recorded, run it.
     * Otherwise it must not run, and this is what it reads: NO_RESULT, which
     * is never stored, when another worker started or answered it, and
     * NOT_OPEN when the step this run resolves is unknown, or the call is no
     * longer open. When its approval was denied after the run read the
     * conversation, it reads that denial. When a message was stored behind the step meanwhile, it
     * is the result stored for the call, and the application is told.
     * A run that is cancelled or out of time starts none: it throws, nothing
     * is stored for the call, and a later run starts it.
     *
     * Its second argument is asked in the step that stores the start. When it
     * answers no, the mode or a policy refuses the call: no row is written
     * then, and null lets the call read that refusal.
     *
     * @return Closure(ToolCall, (Closure(): bool)=): ?string
     */
    private function starter(Session $session, string $runId, ?RunContext $run): Closure
    {
        return static function (ToolCall $call, ?Closure $starts = null) use ($session, $runId, $run): ?string {
            // An approved call before this one may have cancelled the run, or taken its time.
            $stop = $run?->stopped();
            if ($stop !== null) {
                throw RunNotPermitted::exhausted($stop);
            }
            $position = Session::answering($session->key());

            $starting = true;
            $started = $position === null ? false : $session->thread()->recordStarted($runId, $position, $call, Session::readUpTo($session->key()),
                static function () use ($starts, &$starting): bool {
                    return $starting = $starts === null || $starts();
                });
            if ($started instanceof ApprovalNotCarriedOut) {
                event($started);

                return $started->result;
            }
            if (is_string($started)) {
                return $started;
            }
            if ($started !== true) {
                return $position !== null && $session->thread()->startedOrAnswered($position, $call) ? ToolResultRuns::NO_RESULT : ApprovedTools::NOT_OPEN;
            }
            if ($starting) {
                Session::rememberRunningCalls($session->key(), [$session->thread()->pairingKey($call) => true]);
                RunningStep::starting($runId, $call);
                $run?->ledger->startCalls();
            }

            return null;
        };
    }

    private function continuePausedSteps(Session $session, string $prompt, ?RunContext $context, RunContext $run): void
    {
        $run->ledger->recordSteps($this->pausedSteps($session, $prompt, $context));
    }

    private function requestSteps(Session $session, RunContext $run): int
    {
        return max(0, $run->budget->maxSteps - $run->ledger->steps());
    }

    private function boundedAgentRun(Session $session, RunContext $run): RunContext
    {
        if ($session->agent() === null) {
            return $run;
        }
        $steps = $this->nullableIntConfig('max_steps_ceiling', $session);
        $output = $this->nullableIntConfig('max_output_tokens_per_call', $session);
        $budget = $run->budget;

        return new RunContext(
            ledger: $run->ledger,
            budget: new RunBudget(
                maxSteps: $steps === null ? $budget->maxSteps : min($budget->maxSteps, $run->ledger->steps() + $steps),
                maxCostUsd: $budget->maxCostUsd,
                maxSeconds: $budget->maxSeconds,
                maxOutputTokensPerCall: $output === null ? $budget->maxOutputTokensPerCall : min($budget->maxOutputTokensPerCall ?? $output, $output),
            ),
            parentRunId: $run->parentRunId, parentThreadId: $run->parentThreadId,
            depth: $run->depth, pricing: $run->pricing, observer: $run->observer,
            turnId: $run->turnId, actor: $run->actor,
        );
    }
}
