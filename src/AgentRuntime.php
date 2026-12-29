<?php

declare(strict_types=1);

namespace Prism\Harness;

use Closure;
use Generator;
use Illuminate\Container\Container;
use Prism\Harness\Context\MemoryHooks;
use Prism\Harness\Context\SummarisingCompaction;
use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Events\FlowToolRefused;
use Prism\Harness\Events\HarnessEvent;
use Prism\Harness\Events\HeldToolsCancelled;
use Prism\Harness\Events\PendingToolSettled;
use Prism\Harness\Events\RunAwaitingTool;
use Prism\Harness\Events\RunCancelled;
use Prism\Harness\Events\RunCancelRequested;
use Prism\Harness\Events\RunContinued;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\RunInputInjected;
use Prism\Harness\Events\RunResumed;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Events\RunStepped;
use Prism\Harness\Events\StepMarkedUnreplayable;
use Prism\Harness\Events\ToolApprovalAsked;
use Prism\Harness\Events\ToolApproved;
use Prism\Harness\Events\ToolAutoAllowed;
use Prism\Harness\Events\ToolDecision;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Events\ToolsActivated;
use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Exceptions\InvalidToolCallId;
use Prism\Harness\Exceptions\PlanRefused;
use Prism\Harness\Exceptions\PolicyCheckFailed;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Exceptions\StepDeadlineExceeded;
use Prism\Harness\Exceptions\StructuredSchemaViolation;
use Prism\Harness\Exceptions\ToolNotAvailable;
use Prism\Harness\Exceptions\UnavailableToolCall;
use Prism\Harness\Exceptions\UnreplayableStoredContent;
use Prism\Harness\Fallback\FallbackBinding;
use Prism\Harness\Fallback\FallbackChain;
use Prism\Harness\Fallback\FallbackPlan;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Fallback\PortableHistory;
use Prism\Harness\Flow\FlowToolset;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\AgentMode;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Plans\PlanMachine;
use Prism\Harness\Plans\Plans;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionAddress;
use Prism\Harness\Sessions\StartView;
use Prism\Harness\Skills\SkillRegistry;
use Prism\Harness\Skills\ToolOffer;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Steps\RunStepTagger;
use Prism\Harness\Structured\SchemaCheck;
use Prism\Harness\Structured\StructuredTranscript;
use Prism\Harness\Subagents\ApprovedTools;
use Prism\Harness\Subagents\AskedSubagents;
use Prism\Harness\Subagents\BudgetedCalls;
use Prism\Harness\Subagents\CallBudget;
use Prism\Harness\Subagents\ChildBinding;
use Prism\Harness\Subagents\ResolvedApprovals;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunBudgets;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunStarts;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\StepCalls;
use Prism\Harness\Subagents\StepSpend;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Support\BlankTurns;
use Prism\Harness\Support\CallPairing;
use Prism\Harness\Support\ClassLabel;
use Prism\Harness\Support\DurableFence;
use Prism\Harness\Support\FallbackCalls;
use Prism\Harness\Support\GatedStepTool;
use Prism\Harness\Support\HostValues;
use Prism\Harness\Support\InjectedInput;
use Prism\Harness\Support\InRunRecording;
use Prism\Harness\Support\LeftOutContent;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\PairingFormat;
use Prism\Harness\Support\PausedStep;
use Prism\Harness\Support\RunHooks;
use Prism\Harness\Support\RunLeases;
use Prism\Harness\Support\RunningStep;
use Prism\Harness\Support\RunOutcome;
use Prism\Harness\Support\RunSettles;
use Prism\Harness\Support\SentHistory;
use Prism\Harness\Support\StepCallIds;
use Prism\Harness\Support\StepDeadline;
use Prism\Harness\Support\StepGate;
use Prism\Harness\Support\StoredStepCheck;
use Prism\Harness\Support\ToolResultRuns;
use Prism\Harness\Support\TurnAttachments;
use Prism\Harness\Support\TurnCallIds;
use Prism\Harness\Tools\CancelGuardedTool;
use Prism\Harness\Tools\CanonicalJson;
use Prism\Harness\Tools\CurrentModeTool;
use Prism\Harness\Tools\DelegatingTool;
use Prism\Harness\Tools\GatedTool;
use Prism\Harness\Tools\PendingTools;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolPolicy;
use Prism\Harness\Tools\ToolPolicySlot;
use Prism\Harness\Tools\ToolRefusals;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStoredContentRefused;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Anthropic\Handlers\StructuredStrategies\ToolStructuredStrategy;
use Prism\Prism\Providers\Azure\Azure;
use Prism\Prism\Providers\DeepSeek\DeepSeek;
use Prism\Prism\Providers\Groq\Groq;
use Prism\Prism\Providers\Ollama\Ollama;
use Prism\Prism\Providers\OpenAI\OpenAI;
use Prism\Prism\Providers\Perplexity\Perplexity;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Providers\Qwen\Qwen;
use Prism\Prism\Providers\Replicate\Replicate;
use Prism\Prism\Providers\XAI\XAI;
use Prism\Prism\Providers\Z\Z;
use Prism\Prism\Streaming\EventID;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Support\UnclearQuestion;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\StepContext;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolOutput;
use Prism\Prism\ValueObjects\ToolResult;
use RuntimeException;
use Throwable;
use WeakMap;

final readonly class AgentRuntime
{
    /** The run id on decisions made for a workflow node, which has no harness run. */
    private const FLOW_RUN = 'flow';

    /**
     * Where the host tool policy is kept when no container slot is bound (a
     * runtime built by hand). In an application it lives in the container's
     * SCOPED slot instead: see {@see self::policySlot()}.
     */
    private ToolPolicySlot $policySlot;

    /**
     * The result messages a runner start ended calls with (G-387), until
     * they are recorded: marked as ended in the thread, and announced as
     * denied only once durable. Each names the approval ids of the calls
     * it ended, which the thread's mark keeps.
     *
     * @var WeakMap<ToolResultMessage, list<string>>
     */
    private WeakMap $endedByStart;

    /** @var \ArrayObject<string, RunContext> the context each run reads under, by run id (G-391.6 A) */
    private \ArrayObject $readingRuns;

    /**
     * The results a runner start ends the open calls of its child with, by
     * run id, until they are stored with the first rows of the start.
     *
     * @var \ArrayObject<string, ToolResultMessage>
     */
    private \ArrayObject $startEnds;

    /**
     * The runs that failed and were announced, by run id, until they are
     * left: their stored record can still read "running", when the lock for
     * writing it was not to be had.
     *
     * @var \ArrayObject<string, true>
     */
    private \ArrayObject $failed;

    /**
     * What ends a runner start's own view and, when it failed before its
     * task row, puts its records back and returns its holds (G-387), by
     * run id. Called by whichever path ends the run, BEFORE that path
     * writes the run's end or emits its terminal event, so a listener never
     * observes (or races) a hold that is about to be released. Once only.
     */
    private RunSettles $startSettles;

    /**
     * The start views THIS runtime entered (G-387): the only ones that
     * confirm a start's records. A view a host sets with
     * Session::enterStart() itself is not in here, so it confirms nothing,
     * whatever the run slot says.
     *
     * @var WeakMap<StartView, true>
     */
    private WeakMap $enteredStarts;

    /**
     * The journal rows each run wrote for the ungated calls core ran inside
     * its model steps (G-387 round 16), until the write that stores their
     * results removes them: by run id, each row's id and its call's key.
     *
     * @var \ArrayObject<string, list<array{id: int, key: string}>>
     */
    private \ArrayObject $journal;

    /** @var \ArrayObject<string, Closure(): void> by run id, what detaches its loop hooks ({@see RunHooks}) */
    private \ArrayObject $hooksOff;

    /**
     * Each run's blank end_turn state (G-391.3), by run id: how many
     * continuations it took, and which messages it flagged or wrote, until
     * the run ends.
     *
     * @var \ArrayObject<string, BlankTurns>
     */
    private \ArrayObject $blankTurns;

    /**
     * The tools each run asks a person about itself: neither its mode nor the
     * tool asks (see approvalScopedOffer()).
     *
     * @var \ArrayObject<string, array<string, true>> by run id, then by tool name
     */
    private \ArrayObject $asking;

    /** @var \ArrayObject<string, array<array-key, mixed>> by run id: the subagents its mode offers, as {@see AskedSubagents::of()} gives them */
    private \ArrayObject $declaredTo;

    /**
     * What each run reads for the calls it holds because another question is
     * open, until the turn is answered (see withoutHeldTexts()).
     *
     * @var \ArrayObject<string, list<ToolResult>> by run id
     */
    private \ArrayObject $heldTexts;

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
        $this->policySlot = new ToolPolicySlot;
        $this->endedByStart = new WeakMap;
        /** @var \ArrayObject<string, ToolResultMessage> $startEnds */
        $startEnds = new \ArrayObject;
        $this->startEnds = $startEnds;
        /** @var \ArrayObject<string, true> $failed */
        $failed = new \ArrayObject;
        $this->failed = $failed;
        /** @var \ArrayObject<string, list<array{id: int, key: string}>> $journal */
        $journal = new \ArrayObject;
        $this->journal = $journal;
        /** @var \ArrayObject<string, RunContext> $readingRuns */
        $readingRuns = new \ArrayObject;
        $this->readingRuns = $readingRuns;
        /** @var \ArrayObject<string, Closure(): void> $hooksOff */
        $hooksOff = new \ArrayObject;
        $this->hooksOff = $hooksOff;
        /** @var \ArrayObject<string, BlankTurns> $blankTurns */
        $blankTurns = new \ArrayObject;
        $this->blankTurns = $blankTurns;
        /** @var \ArrayObject<string, array<string, true>> $asking */
        $asking = new \ArrayObject;
        $this->asking = $asking;
        /** @var \ArrayObject<string, array<array-key, mixed>> $declaredTo */
        $declaredTo = new \ArrayObject;
        $this->declaredTo = $declaredTo;
        /** @var \ArrayObject<string, list<ToolResult>> $heldTexts */
        $heldTexts = new \ArrayObject;
        $this->heldTexts = $heldTexts;
        $this->startSettles = new RunSettles;
        $this->enteredStarts = new WeakMap;
        // A malformed step deadline is refused before anything runs (G-430).
        StepDeadline::parse($config['step_deadline'] ?? null, 'prism-harness.agent');
        foreach ($agents as $agent => $options) {
            SessionAddress::validateAgent($agent);
            if (! is_array($options)) {
                throw new \InvalidArgumentException('Agent settings must be a map.');
            }
            StepDeadline::parse($options['step_deadline'] ?? null, sprintf('agent [%s]', $agent));
            foreach (['provider', 'model'] as $key) {
                if (array_key_exists($key, $options) && $options[$key] !== null && (! is_string($options[$key]) || $options[$key] === '')) {
                    throw new \InvalidArgumentException('Agent provider/model defaults must be nonempty strings or null.');
                }
            }
            if (array_key_exists('spend_ceiling', $options) && $options['spend_ceiling'] !== null
                && (! (is_int($options['spend_ceiling']) || is_float($options['spend_ceiling']))
                    || ! is_finite((float) $options['spend_ceiling']) || $options['spend_ceiling'] <= 0)) {
                throw new \InvalidArgumentException('Agent spend_ceiling must be a positive finite number of USD or null.');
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
        // The actor a metadata-only context names stays the run's actor: it is
        // whose task claims a pending tool may hold (G-391.6 review F11).
        $actor = $context?->metadataOnly === true ? $context->actor : null;
        $context = $this->executionContext($context);
        $runId = null;

        try {
            return $this->sendLocked($session, $prompt, $toolNames, $context, $attachments, $runId, actor: $actor);
        } catch (Throwable $failure) {
            throw self::startedNamed($failure, $runId);
        } finally {
            $this->forgetRun($runId);
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     * @param  array{mode: string, parent: Session, root: string, tree_left: ?int, base: int, context_left: int}|null  $start  a runner start the start gate let through (G-387)
     * @param  array{tool_names: list<string>, steps_left: int, cost_left: ?float, actor: ?string, plans: list<array{session: string, plan: string, step: string}>}|null  $resumeBudget  what a turn resumed after its pending tools had left (G-391.6 A)
     */
    private function sendLocked(Session $session, string $prompt, ?array $toolNames, ?RunContext $context, array $attachments, ?string &$runId, ?array $start = null, ?array $resumeBudget = null, ?string $actor = null): AgentResponse
    {
        return $session->fencedLock(function (Session $session) use ($prompt, $toolNames, $context, $attachments, &$runId, $start, $resumeBudget, $actor): AgentResponse {
            self::nestBeneathParent($session, $context);
            // A turn waiting on a tool that outlasts it takes nothing new
            // (G-391.6 A): refused before any decision is written or any run exists.
            $this->settleOrRefuse($session);

            // The id comes FIRST, before anything that can throw.
            //
            // Mode resolution and provider config used to run ahead of it, so a
            // misconfigured mode threw before there was a run to fail: no
            // `failRun`, no RunFailed event, and an application watching the
            // stream saw a run it had started simply never end. A configuration
            // error is the most likely failure here and was the one least
            // visible.
            $runId = 'run_'.bin2hex(random_bytes(12));
            $undo = null;
            $delegation = null;
            $answers = false;

            try {
                // A runner start runs in the mode its declaration names; the
                // session's mode slot is written only once the start commits.
                $mode = $this->modes->forAgent($session->agent())->resolve($start['mode'] ?? $session->mode());
                $this->assertUsableLimits($session, $mode, $context);
                // Which run tree this run belongs to: decided once, here (G-381).
                $membership = app(RunTrees::class)->begin($session, $runId, $context, $prompt);
                // And how many steps it may take, from facts this runtime holds (G-387).
                [$facts, $paused] = $this->ownFacts($session, $mode, $context, $prompt);
                if ($start !== null) {
                    // A runner start is held to what the gate READ (G-387):
                    // steps the context spent since count against it.
                    $facts['context_left'] = $start['context_left'];
                }
                [$provider, $model, $child, $save] = $this->resolveBinding($session, $mode, $context);
                // The thread reads what this provider can be sent.
                Session::rememberProvider($session->key(), $provider);
                if ($save) {
                    // A runner start the start gate let through (G-387): its
                    // tree hold, then the child's records in one locked write.
                    if ($start === null || $child === null) {
                        throw new \LogicException('A runner start begins only through the start gate.');
                    }
                    [$undo, $delegation, $answers] = $this->commitRunnerStart($session, $membership, $facts, $child, $start, $runId, app(Plans::class)->worksOn((string) $context?->parentRunId));
                    // From here until its run ends, the start's own run reads
                    // what (b) committed on this Session object (G-387); every
                    // other reader keeps the provisional rule. Only a view
                    // this runtime entered confirms anything.
                    $this->enteredStarts[$session->enterStart($runId)] = true;
                    // Whatever ends this run settles the start first (G-387).
                    // Registered after the view is entered, and settled by
                    // the catch below too, so nothing between commit (b) and
                    // the run can leave it unsettled.
                    $this->startSettles->put($runId, function (bool $failed) use (&$undo, $session, $runId): void {
                        // The start's own view ends first: what follows
                        // reads the child as every other reader does.
                        $session->leaveStart();
                        $pending = $undo;
                        $undo = null;
                        // The success path NEVER undoes a start (round 13):
                        // it completed, so its task row is recorded and the
                        // delegation stands. Nor does a failure once this
                        // runtime wrote the task row, which it knows in
                        // memory, before any store read.
                        if ($pending === null || ! $failed || $this->startSettles->recorded($runId)) {
                            return;
                        }
                        // A runner start that failed before its task row was
                        // recorded never happened. Its records are
                        // provisional, and with no task row every reader
                        // already sees them as absent; putting the child's
                        // records, its count and the thread link back, and
                        // returning the tree hold, is housekeeping, and its
                        // failure changes nothing. A store read that cannot
                        // say whether a row was recorded undoes nothing: the
                        // records stay unconfirmed, and read as absent.
                        try {
                            $recorded = Thread::existingAt($session->address())?->storedMessages()->where('run_id', $runId)->exists() ?? false;
                        } catch (Throwable $unknown) {
                            report(new RuntimeException('A subagent start could not be checked: '.ClassLabel::of($unknown).'.'));

                            return;
                        }
                        if ($recorded) {
                            return;
                        }
                        try {
                            $pending();
                        } catch (Throwable $undoFailure) {
                            report(new RuntimeException('A subagent start could not be undone: '.ClassLabel::of($undoFailure).'.'));
                        }
                    });
                }
            } catch (Throwable $failure) {
                // A start committed before this threw never ran: settled as
                // failed (its view ended, and undone) before RunFailed.
                $this->settleStart($runId);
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
                    exception: ClassLabel::of($failure),
                    parentRunId: $context?->parentRunId,
                    rootRunId: $context?->rootRunId(),
                    harnessAgent: $session->agent(),
                ));

                throw self::surfaced($failure);
            }

            $resumedFrom = $this->resumedFrom($session, $prompt);
            $begun = false;
            try {
                // A cancelled run never resumes (G-285): refused before it begins.
                if ($session->resumesCancelledRun($prompt)) {
                    throw RunNotPermitted::cancelled();
                }
                if ($start !== null && $undo !== null) {
                    // Commit step (c) of a runner start: the thread link,
                    // then the run itself. The mode went with (b).
                    $undo = $this->linkStart($session, $start, $undo);
                }
                $session->beginRun($runId, $mode->name, $provider, $model, $context?->parentRunId, $context?->rootRunId() ?? $runId,
                    tree: $membership, provisional: $undo !== null, leaseSeconds: $this->integerConfig('lock_ttl', 300, $session));
                $begun = true;

                // A root run opens the tree's account; a child inherits it. Either
                // way there is exactly one ledger per tree from here down.
                // A turn resumed after its pending tools settled (G-391.6 A)
                // spends what its run had left, never a fresh budget.
                $run = $this->atMemberDepth($membership, $context ?? RunContext::root($runId, new RunBudget(
                    maxSteps: $resumeBudget === null ? $this->ceilingFor($session, $mode) : min($this->ceilingFor($session, $mode), $resumeBudget['steps_left']),
                    maxCostUsd: $this->resumeCost($resumeBudget),
                    maxSeconds: $this->nullableIntConfig('max_seconds'),
                    maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
                ))->withActor($actor));
                $run = $this->boundedAgentRun($session, $this->workflowNodeRun($session, $mode, $run));
                $this->continuePausedSteps($session, $prompt, $context, $run, $runId, $facts, $paused);
                $run = $this->planRun($session, $runId, $run, $context, $prompt, $membership, begun: true, facts: $facts,
                    readBase: $start['base'] ?? null, started: $delegation);
                $budget = $run->budget;
                $unwatch = $this->watchCancel($session, $runId, $run, $resumedFrom);
                try {
                    return $this->sendRun($session, $prompt, $toolNames, $attachments, $runId, $mode, $provider, $model, $run, $budget, $start !== null, $answers);
                } finally {
                    $unwatch();
                }
            } catch (Throwable $failure) {
                // Clean up FIRST, each step on its own, reading nothing of
                // the failure but its class (G-387): a runner start is
                // settled (its view ended; undone, holds returned, if it
                // never recorded its task row) BEFORE its run is failed and
                // RunFailed emitted. A run that began and was not ended by
                // the path that threw is failed here, with its RunFailed.
                $this->settleStart($runId);
                if ($begun) {
                    $this->closeRun($session, $runId, $context, $failure);
                }

                // One the run already ended with is the one the caller gets.
                throw isset($this->failed[$runId]) ? $failure : self::surfaced($failure);
            } finally {
                // Every failure exit settled the start above; what is left
                // here is the success path, which keeps it (round 13).
                $this->settleStart($runId, failed: false);
                $session->leaveStart();
            }
        }, ttlSeconds: $this->integerConfig('lock_ttl', 300, $session), waitSeconds: $this->integerConfig('lock_wait', 0, $session));
    }

    /** What a call the child was parked on reads when a runner start ends it (G-387). */
    private const ENDED_BY_START = 'Not run: the delegation this call was proposed under ended.';

    /**
     * The calls of the paused step that have no result, each ENDED with a
     * fixed result and never run (G-387): what a runner start records with
     * its task row in place of acting on them. A decision recorded on one is
     * not acted on. A call that may have run already is never said to have
     * been ended: it reads that. One a person stopped before the start reads
     * that it was stopped. Null when nothing is open.
     */
    private function endedCalls(Session $session): ?ToolResultMessage
    {
        $thread = $session->thread();
        $ended = self::endedCallsOf($thread->pausedStepMessages());
        if ($ended === null) {
            return null;
        }
        $texts = array_fill_keys($thread->openCallsThatMayHaveRun(), Thread::INTERRUPTED_RESULT);
        foreach ($thread->cancelledCalls(static fn (string $id): ?string => $session->approvalStop($id, $thread))[1] as $stopped) {
            $texts[$stopped->toolCallId] ??= $stopped->result;
        }
        $message = new ToolResultMessage(array_map(static fn (ToolResult $result): ToolResult => isset($texts[$result->toolCallId])
            ? new ToolResult($result->toolCallId, $result->toolName, $result->args, $texts[$result->toolCallId], $result->toolCallResultId)
            : $result, $ended['message']->toolResults));
        // Recorded marked as ended, naming the approvals of the calls it
        // ended, and announced only once it is durable.
        $this->endedByStart[$message] = $ended['approvals'];

        return $message;
    }

    /**
     * Ends the calls a runner start finds open ({@see self::endedCalls()}).
     * They are stored behind the task of the start, with its first rows.
     */
    private function endForStart(Session $session, string $runId): ?ToolResultMessage
    {
        $thread = $session->thread();
        $readUpTo = $thread->lastPosition();
        Session::rememberAnswering($session->key(), $thread->pausedStepPosition());
        $ended = $this->endedCalls($session);
        Session::rememberReadUpTo($session->key(), $readUpTo, $runId);
        if ($ended !== null) {
            $this->startEnds[$runId] = $ended;
        }

        return $ended;
    }

    /**
     * `$history` with the results a runner start ended calls with directly
     * behind their step, as every provider requires. They are stored with
     * the start's task, so the request holds them before they are.
     *
     * @param  list<Message>  $history
     * @return list<Message>
     */
    private static function withEndedCalls(array $history, ?ToolResultMessage $ended): array
    {
        if ($ended === null) {
            return $history;
        }
        $at = null;
        foreach ($history as $index => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $at = $index;
            }
        }
        if ($at === null) {
            return $history;
        }
        $next = $history[$at + 1] ?? null;
        $held = $next instanceof ToolResultMessage;
        $ids = array_fill_keys(array_map(static fn (ToolResult $result): string => $result->toolCallId, $ended->toolResults), true);
        // One the request was given in place of a missing result gives way.
        $kept = $held ? array_values(array_filter($next->toolResults, static fn (ToolResult $result): bool => ! isset($ids[$result->toolCallId]))) : [];
        array_splice($history, $at + 1, $held ? 1 : 0, [new ToolResultMessage([...$kept, ...$ended->toolResults], $held ? $next->toolApprovalResponses : [])]);

        return $history;
    }

    /**
     * What {@see self::endedCalls()} ends, and the approvals the ended calls
     * were asked under, in call order. Pure: the cross-language thread-rows
     * corpus drives it, so every port writes the same row (G-387).
     *
     * @internal
     *
     * @param  list<Message>  $history
     * @return array{message: ToolResultMessage, approvals: list<string>}|null
     */
    public static function endedCallsOf(array $history): ?array
    {
        // The paused step, chosen by the ONE rule every paused-step reader
        // uses (G-397; round 14): never merely the newest step with calls.
        $index = PausedStep::indexIn($history);
        if ($index === null) {
            return null;
        }
        /** @var AssistantMessage $assistant */
        $assistant = $history[$index];
        // By POSITION, never by call id (round 13): a call is answered only
        // by a result of its own, and a request names only its own call, so
        // a gated call that shares its id with an ungated one that ran is
        // still ended here, under its own approval.
        $calls = CallPairing::ofCalls($assistant->toolCalls);
        $rows = [];
        $ran = null;
        for ($i = $index + 1, $n = count($history); $i < $n; $i++) {
            if ($history[$i] instanceof ToolResultMessage) {
                if ($ran === null && $history[$i]->toolApprovalResponses !== []) {
                    $ran = CallPairing::answered($calls, $rows);
                }
                $rows[] = CallPairing::ofResults($history[$i]->toolResults);
            }
        }
        $answered = CallPairing::answered($calls, $rows);
        $requests = array_values($assistant->toolApprovalRequests);
        $paired = CallPairing::requests($calls, array_map(static fn ($request): string => $request->toolCallId, $requests), $ran ?? $answered);
        $ended = [];
        $approvals = [];
        foreach (array_values($assistant->toolCalls) as $at => $call) {
            if ($answered[$at]) {
                continue;
            }
            foreach ($requests as $k => $request) {
                if ($paired[$k] === $at) {
                    $approvals[] = $request->approvalId;
                }
            }
            $ended[] = new ToolResult(
                toolCallId: $call->id,
                toolName: $call->name,
                args: $call->argumentsForResult(),
                result: self::ENDED_BY_START,
                toolCallResultId: $call->resultId,
            );
        }
        if ($ended === []) {
            return null;
        }

        return ['message' => new ToolResultMessage($ended), 'approvals' => array_values(array_unique($approvals))];
    }

    /**
     * Record `$record` as the run's OWN rows (DECISION B): the only way a row
     * counts as written inside a run ({@see InRunRecording}). Private, so a
     * run id a caller passes, through Thread::record() or any other public
     * route, is always outside.
     *
     * @template T
     *
     * @param  Closure(): T  $record
     * @param  array<string, mixed>  $context  what the one record call is handed (the step its result rows answer)
     * @return T
     */
    private static function recordInRun(Session $session, string $runId, Closure $record, array $context = []): mixed
    {
        // FENCED BY THE LEASE (G-414, round 18 A1; atomic since G-472 W2b):
        // a run that lost its session lease (a call outlived lock_ttl, or
        // another worker took the session) writes no row of its turn. The
        // write checks the lease INSIDE its own transaction, at its start and
        // just before it commits ({@see RunLeases}), so no lapse or takeover
        // lands between a check and the write. It fails with
        // session_lock_lost and no failure cleanup; a call it started keeps
        // its started row, read and replayed as interrupted, its one outcome.
        $context['lease'] = $session->runLease();
        /** @var Closure(): T $during */
        $during = Closure::bind(static fn (): mixed => InRunRecording::during($runId, $record, $context), null, InRunRecording::class);

        return $during();
    }

    /**
     * Settle the runner start `$runId` is, if it is one and was not settled
     * yet (G-387). `$failed` is false only on the success path, which never
     * undoes a start (round 13).
     */
    private function settleStart(string $runId, bool $failed = true): void
    {
        $settle = $this->startSettles->take($runId);
        if ($settle !== null) {
            $settle($failed);
        }
    }

    /**
     * Whether `$view` is a start view this runtime entered on a runner
     * start's own Session (G-387). A view a host made is not.
     *
     * @internal Read by Session for the start's own view.
     */
    public function enteredStart(StartView $view): bool
    {
        return isset($this->enteredStarts[$view]);
    }

    /**
     * End a run that began and that the path which threw did not end
     * (G-387): failed (or cancelled), with its RunFailed event, each step
     * on its own so one failing cannot skip the next. Reads nothing of the
     * failure but its class and, for the harness's own final refusal, its
     * code. A lost lock whose writes are rejected is left to its holder.
     */
    private function closeRun(Session $session, string $runId, ?RunContext $context, Throwable $failure): void
    {
        $this->settleStart($runId);
        if ($failure instanceof SessionLockLost && $failure->isWriteRejected()) {
            return;
        }
        if (isset($this->failed[$runId])) {
            // Failed and announced already. Its record can still read
            // "running": the lock for writing it was not to be had.
            return;
        }
        try {
            if ($session->runStatus($runId) !== 'running') {
                return;
            }
        } catch (Throwable) {
            // Unknown: ended here, which an ended run refuses harmlessly.
        }
        $cancelled = $this->cancelledBy($session, $runId, $context, $failure);
        try {
            if ($cancelled) {
                $session->cancelRun($runId);
            } else {
                $session->failRun($runId, self::failureOf($failure, $context), self::deadlineFailure($failure, $context));
            }
        } catch (Throwable $unwritten) {
            if ($unwritten instanceof SessionLockLost && $unwritten->isWriteRejected()) {
                // The lease was lost meanwhile (G-414): the session is another
                // worker's, so the end it refused is not announced either,
                // cancelled or failed. The caller gets the lease loss.
                throw $unwritten;
            }
            report(new RuntimeException('A failed run could not be closed: '.ClassLabel::of($unwritten).'.'));
            try {
                app(RunTrees::class)->finished($session, $runId);
            } catch (Throwable) {
                // Its holds are charged in full once they expire.
            }
        }
        if ($cancelled) {
            // A run that began and was refused for a cancel (a turn that
            // would continue a cancelled run tree) is announced like every
            // other cancelled run: its RunCancelled, never nothing (G-285).
            $turnId = $session->runStatus($runId) === 'cancelled' ? ($session->state()['run']['turn_id'] ?? null) : null;
            event(new RunCancelled($session->key(), $runId, $context?->parentRunId, $context?->rootRunId() ?? $runId,
                $session->agent(), is_string($turnId) ? $turnId : null));
        } else {
            event(new RunFailed(
                sessionKey: $session->key(),
                runId: $runId,
                exception: ClassLabel::of($failure),
                parentRunId: $context?->parentRunId,
                rootRunId: $context?->rootRunId() ?? $runId,
                startedToolCalls: RunningStep::startedCalls($runId),
                harnessAgent: $session->agent(),
            ));
        }
    }

    /**
     * A run that has spent only its steps or its cost, and that resumes calls
     * a person has answered and that have no result yet, still carries those
     * answers out: it runs the approved calls and stores every result, and
     * the step check after that stops it with no model step. Refused here,
     * every later resume would be refused the same way.
     */
    private function actsOnDecisionsFirst(Session $session, RunContext $run, RunBudget $budget, string $prompt): bool
    {
        return $prompt === '' && $run->ledger->onlyStepsSpent($budget) && $session->thread()->decidedCallsAwaitingResult();
    }

    /**
     * Refuse, BEFORE a decision is recorded, one the resuming turn could not
     * act on at all (G-387): run the checks that turn would run first. A
     * linked child that lost its binding, or a supplied context that is
     * cancelled or whose time or tool-call limit is spent, would refuse the
     * resume after the decision was written, consuming the approval with
     * nothing done. Steps and cost do not refuse to store a decision: it
     * stays, and a run with steps left acts on it. A cancelled run tree is
     * refused by RunTrees.
     *
     * @internal Called by the session before it records decisions.
     *
     * @throws RunNotPermitted
     */
    public function assertDecisionsActionable(Session $session, ?RunContext $context, bool $onlyDenials = false): void
    {
        $context = $this->executionContext($context);
        $route = ChildBinding::route(
            app(RunTrees::class)->bindingContextKind($context),
            $context?->binding !== null,
            $session->childBinding() !== null,
            $session->thread()->parent_thread_id !== null || $session->childTree() !== null || $session->childPlanLedger() !== null,
        );
        if ($route['binding'] === 'refused') {
            throw RunNotPermitted::unboundChild();
        }
        if ($context !== null) {
            // A denial runs nothing, so a spent tool-call or time limit does
            // not refuse it; a cancelled run still does.
            if ($onlyDenials) {
                if ($context->ledger->cancelRequested()) {
                    throw RunNotPermitted::cancelled();
                }

                return;
            }
            $stop = $context->ledger->resolutionStop($context->budget);
            if ($stop !== null) {
                throw $context->ledger->refusal($stop);
            }
        }
    }

    /**
     * Refuse, before any provider call, a run with nothing it may spend: the
     * tree's allowance, not this node's wish. The same check, and the same
     * ending (failed on its budget, or cancelled), on send, structured and
     * the step stream (G-387), which used to end a spent run three different
     * ways. A capped run's own cost is admitted by its call reservation; its
     * step allowance is checked here like any other run's. A run that
     * resumes a person's stored answer is not refused for its steps or its
     * cost: it carries the answer out first.
     */
    private function refuseSpentRun(Session $session, string $runId, RunContext $run, RunBudget $budget, string $prompt): void
    {
        $stop = $run->ledger->exhaustion($run->capped()
            ? new RunBudget($budget->maxSteps, maxSeconds: $budget->maxSeconds, maxToolCalls: $budget->maxToolCalls) : $budget);
        if ($stop !== null && ! $this->actsOnDecisionsFirst($session, $run, $budget, $prompt)) {
            $refusal = $run->ledger->refusal($stop);
            $this->endSettledCalls($session, $runId);
            $this->endRun($session, $runId, $run, $refusal->code() === 'run_cancelled' ? 'cancelled' : 'budget');

            throw $refusal;
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     */
    private function sendRun(Session $session, string $prompt, ?array $toolNames, array $attachments, string $runId, AgentMode $mode, string $provider, string $model, RunContext $run, RunBudget $budget, bool $committedStart = false, bool $answers = false): AgentResponse
    {
        event(new RunStarted(
            sessionKey: $session->key(),
            runId: $runId,
            mode: $mode->name,
            provider: $provider,
            model: $model,
            parentRunId: $run->parentRunId,
            rootRunId: $run->rootRunId(),
            harnessAgent: $session->agent(),
        ));

        // A runner start was decided by the start gate and is committed: a
        // stop that landed since only stops its model steps (the loop's
        // gate), it never refuses the start (G-387).
        if (! $committedStart) {
            $this->refuseSpentRun($session, $runId, $run, $budget, $prompt);
        }

        try {
            $blank = $this->blankTurnsFor($session, $mode, $runId, $run);
            $run = $this->observedRun($run);
            $this->assertMeteredCompaction($run);
            // A runner start first carries out the answers a person had
            // stored when it was committed ($answers), as any turn with a
            // message does. Otherwise the calls the child was parked on are
            // ended with its task row and never run: nobody can answer them,
            // and an answer stored since then is not carried out. A step
            // that repeats a call id is ended as in any other run.
            $ending = $committedStart && ! $answers && ! $session->thread()->pausedStepRepeatsCallIds();
            $ended = $ending ? $this->endForStart($session, $runId) : null;
            if (! $ending) {
                $this->endRepeatedIdStep($session, $runId);
            }
            $this->beginReading($session, $runId, $run);
            $offer = new ToolOffer;
            $tools = $this->heldBack($offer, $mode, $this->settled($session, $this->authorizedTools($mode, $session, $toolNames, $run, $runId, $scoped),
                $mode, $runId, run: $run, closes: ! $ending, prompt: $committedStart ? '' : $prompt), $scoped);
            // The history is read HERE, once, and handed to Prism as
            // messages rather than as a Thread. See newMessages() for why
            // this run has to know exactly which message objects it sent.
            $history = SentHistory::of(self::withEndedCalls($session->thread()->historyToSend(), $ended));
            $turn = $prompt === '' ? [] : [new UserMessage($prompt, $attachments)];

            $generation = Prism::text()
                ->using($provider, $model)
                ->withMessages([...PortableHistory::forCurrent($history, $provider, $model), ...$turn])
                ->withTelemetryMetadata(sessionId: $session->key());

            if ($mode->providerOptions !== []) {
                $generation->withProviderOptions($mode->providerOptions);
            }

            $systemPrompt = app(MemoryHooks::class)->systemPrompt($this->skills->augmentPrompt($mode->systemPrompt, $mode->skills), $session, $prompt);
            if ($systemPrompt !== '') {
                $generation->withSystemPrompt($systemPrompt);
            }

            // G-391.4: activated tools, and a person's injected messages,
            // recorded with everything the run has not yet recorded.
            $delivered = false;
            $this->armBoundary($session, $runId, $run, $offer, function (array $current, array $person) use ($session, &$history, &$delivered, $runId, $offer): void {
                $delivered = true;
                $all = [...$current, ...array_column($person, 'message')];
                $this->recordTurn($session, $this->newMessageObjects($all, $history), $runId, $offer->current(), $person);
                $history = $all;
            });
            if ($tools !== []) {
                $generation->withTools($tools)->withMaxSteps(! $run->capped() ? $this->requestSteps($session, $run) : 1);
            }
            if ($budget->maxOutputTokensPerCall !== null) {
                $generation->withMaxTokens($budget->maxOutputTokensPerCall);
            }
            // ONE MODEL STEP PER PROVIDER REQUEST, always (G-285). The run's
            // cancel flag is read before every step and before every tool, so
            // a Stop from another process lands at the next step rather than
            // after the whole run. Core's own multi-step loop has no point
            // between steps where it could be read.
            // Its sequential fallback, priced before the first call (G-391.6).
            $fallback = $this->fallbackPlan($session, $runId, $mode, $provider, $model, $run);
            RunningStep::follow($runId, $prompt === '' ? null : new UserMessage($prompt, $attachments), $run);
            $spend = new StepSpend($run->ledger);
            $this->rememberingRunningCalls($generation, $session, $spend, $run, $runId);
            $response = ! $run->capped()
                ? (new StepCalls($this->stepDeadline($session, $mode)))->text($generation, $run,
                    function (TextResponse $response) use ($session, &$history, &$delivered, $runId, $offer): void {
                        $this->recordTurn($session, $this->newMessages($response, $history, $delivered), $runId, $offer->current());
                    }, function (array $messages) use ($session, &$history, $runId, $offer): void {
                        $this->recordTurn($session, $this->withoutHeldTexts($this->newOfResolution($messages, $history), $runId), $runId, $offer->current());
                        $history = $messages;
                    }, $this->starter($session, $runId, $run), $spend, $fallback, $blank)
                : $this->budgetedCalls($run, $provider, $model, $this->stepDeadline($session, $mode))->text($generation, $run,
                    function (TextResponse $response) use ($session, &$history, &$delivered, $runId, $offer): void {
                        $this->recordTurn($session, $this->newMessages($response, $history, $delivered), $runId, $offer->current());
                    }, function (array $messages) use ($session, &$history, $runId, $offer): void {
                        $this->recordTurn($session, $this->withoutHeldTexts($this->newOfResolution($messages, $history), $runId), $runId, $offer->current());
                        $history = $messages;
                    }, $this->starter($session, $runId, $run), $fallback, $blank);
            $failed = in_array($response->finishReason, [FinishReason::Error, FinishReason::Unknown], true);
            $awaited = $failed ? [] : $this->awaitedBy($session, $runId);
            // A blank end_turn its continuations did not recover (G-391.3). A
            // turn holding a pending call (G-391.6 A) is never empty: it ended
            // on a call, not on a blank turn, and it resumes.
            $empty = ! $failed && $awaited === [] && $blank->empty();
            $legacyFinish = RunOutcome::legacyFinish($response->finishReason, $empty);
            if ($empty) {
                $response = self::emptyText($response);
            }
            if ($failed) {
                $this->settleStart($runId);
                $session->failRun($runId, $response->finishReason->value);
            } elseif ($awaited !== []) {
                $session->awaitTool($runId, $this->toolCallNames($response));
            } else {
                $session->completeRun($runId, $legacyFinish, $this->toolCallNames($response));
            }

            // Every step was charged before its provider call, and its
            // reported cost was recorded when it answered (see StepSpend).
            if ($awaited !== []) {
                $this->noteResume($session, $runId, $run);
            }

            // Injected messages the turn ended before delivering (G-391.4):
            // still in the inbox, and the next turn opens with them.
            $carried = count($session->pendingInjections());
            $agentResponse = new AgentResponse(
                runId: $runId,
                response: $response,
                parentRunId: $run->parentRunId,
                rootRunId: $run->rootRunId(),
                awaitingTool: $awaited,
                blankContinuations: $blank->used(),
                empty: $empty,
                injectionsCarried: $carried,
            );

            $cancelled = $this->announceEnd($session, $runId, $run, $failed
                ? new RunFailed($session->key(), $runId, $response->finishReason->value,
                    $run->parentRunId, $run->rootRunId(), startedToolCalls: RunningStep::startedCalls($runId), harnessAgent: $session->agent())
                : ($awaited !== [] ? $this->awaitingEvent($session, $runId, $run, $awaited) : new RunFinished(
                    sessionKey: $session->key(),
                    runId: $runId,
                    finishReason: $legacyFinish,
                    steps: count($response->steps),
                    // Surfaced on the event, not left for a listener to infer
                    // from the finish reason: a paused run is what an
                    // application has to put in front of a person, and it is
                    // the one end state that needs someone to act.
                    awaitingApproval: $agentResponse->awaitingApproval(),
                    parentRunId: $run->parentRunId,
                    rootRunId: $run->rootRunId(),
                    harnessAgent: $session->agent(),
                    outcome: $agentResponse->outcome(),
                    stopReason: $agentResponse->stopReason(),
                    providerStopReason: $agentResponse->providerStopReason(),
                    blankContinuations: $blank->used(),
                    injectionsCarried: $carried,
                )));
        } catch (Throwable $failure) {
            // A committed start that a stop kept from its first model step
            // still records the task it was given: the delegation happened,
            // and the calls the child was parked on end with it (G-387).
            // Guarded: the run is failed below whatever this does.
            try {
                if ($committedStart && ! $answers && $prompt !== '' && $failure instanceof RunNotPermitted
                    && ! $session->thread()->storedMessages()->where('run_id', $runId)->exists()) {
                    if (! isset($this->startEnds[$runId]) && ! $session->thread()->pausedStepRepeatsCallIds()) {
                        $this->endForStart($session, $runId);
                    }
                    $this->storeTurn($session, [new UserMessage($prompt, $attachments)], $runId, []);
                }
            } catch (Throwable $unrecorded) {
                report(new RuntimeException('A subagent task could not be recorded: '.ClassLabel::of($unrecorded).'.'));
            }

            throw $this->failRunOn($session, $runId, $run, $failure, isset($offer) ? $offer->current() : []);
        }

        // A cancel that landed after the last step still ends the run
        // cancelled (G-285); its answer is kept in the thread.
        if ($cancelled) {
            throw RunNotPermitted::cancelled();
        }

        // What it lists is what is STILL pending (G-387 round 17): read again
        // after the end events, since a listener or the host may have moved
        // the conversation past the parked step. A turn waiting on a tool is
        // not yet waiting on anyone's approval (G-391.6 A).
        if ($awaited !== [] || ! $agentResponse->awaitingApproval()) {
            return $agentResponse;
        }
        $still = self::stillPendingOwn($session, $agentResponse->runId);
        $open = new AgentResponse($agentResponse->runId, $agentResponse->response, $agentResponse->parentRunId, $agentResponse->rootRunId, $still,
            blankContinuations: $agentResponse->blankContinuations, injectionsCarried: $agentResponse->injectionsCarried);

        // Its step is no longer the paused one (decision 8, as amended by the
        // round-17 review): say why, never "awaiting approval" with nothing to
        // approve. While its own step is still paused (a decision recorded
        // meanwhile only decided it), it is never reported replaced.
        if ($open->pendingApprovals() !== []) {
            return $open;
        }

        return self::stillPaused($session, $agentResponse->runId, $agentResponse->response)
            ? new AgentResponse($agentResponse->runId, $agentResponse->response, $agentResponse->parentRunId,
                $agentResponse->rootRunId, $still, decidedAwaitingResume: true, blankContinuations: $agentResponse->blankContinuations,
                injectionsCarried: $agentResponse->injectionsCarried)
            : new AgentResponse($agentResponse->runId, $agentResponse->response,
                $agentResponse->parentRunId, $agentResponse->rootRunId, $still, self::stoppedBecause($session, $still),
                blankContinuations: $agentResponse->blankContinuations, injectionsCarried: $agentResponse->injectionsCarried);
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
        $actor = $context?->metadataOnly === true ? $context->actor : null;
        $context = $this->executionContext($context);
        $runId = null;

        try {
            return $this->sendStructuredLocked($session, $prompt, $schema, $toolNames, $context, $attachments, $runId, $actor);
        } catch (Throwable $failure) {
            throw self::startedNamed($failure, $runId);
        } finally {
            $this->forgetRun($runId);
        }
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     */
    private function sendStructuredLocked(Session $session, string $prompt, Schema $schema, ?array $toolNames, ?RunContext $context, array $attachments, ?string &$runId, ?string $actor = null): StructuredAgentResponse
    {
        return $session->fencedLock(function (Session $session) use ($prompt, $schema, $toolNames, $context, $attachments, &$runId, $actor): StructuredAgentResponse {
            self::nestBeneathParent($session, $context);
            $this->settleOrRefuse($session);
            $runId = 'run_'.bin2hex(random_bytes(12));

            try {
                $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());
                $this->assertUsableLimits($session, $mode, $context);
                // Which run tree this run belongs to: decided once, here (G-381).
                $membership = app(RunTrees::class)->begin($session, $runId, $context, $prompt);
                // And how many steps it may take, from facts this runtime holds (G-387).
                [$facts, $paused] = $this->ownFacts($session, $mode, $context, $prompt);
                [$provider, $model] = $this->bindingFor($session, $mode, $context, $membership, $facts);
                Session::rememberProvider($session->key(), $provider);
            } catch (Throwable $failure) {
                // As in send(): no run exists yet, so there is no run state to
                // fail — only an event to fire.
                event(new RunFailed(
                    sessionKey: $session->key(),
                    runId: $runId,
                    exception: ClassLabel::of($failure),
                    parentRunId: $context?->parentRunId,
                    rootRunId: $context?->rootRunId(),
                    harnessAgent: $session->agent(),
                ));

                throw self::surfaced($failure);
            }

            // A cancelled run never resumes (G-285): refused before it begins.
            if ($session->resumesCancelledRun($prompt)) {
                throw RunNotPermitted::cancelled();
            }
            $resumedFrom = $this->resumedFrom($session, $prompt);
            $session->beginRun($runId, $mode->name, $provider, $model, $context?->parentRunId, $context?->rootRunId() ?? $runId,
                tree: $membership, leaseSeconds: $this->integerConfig('lock_ttl', 300, $session));

            // From here the run exists: ANY throw (a RunStarted listener's
            // included, an Error as much as an Exception) fails it, by class
            // name only, with its RunFailed, unless the path that threw
            // already ended it (G-387).
            try {
                $run = $this->atMemberDepth($membership, $context ?? RunContext::root($runId, new RunBudget(
                    maxSteps: $this->ceilingFor($session, $mode),
                    maxCostUsd: $this->floatConfig('max_cost_usd'),
                    maxSeconds: $this->nullableIntConfig('max_seconds'),
                    maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
                ))->withActor($actor));
                $run = $this->boundedAgentRun($session, $this->workflowNodeRun($session, $mode, $run));
                $this->continuePausedSteps($session, $prompt, $context, $run, $runId, $facts, $paused);
                $run = $this->planRun($session, $runId, $run, $context, $prompt, $membership, begun: true, facts: $facts);
                $unwatch = $this->watchCancel($session, $runId, $run, $resumedFrom);
                try {
                    return $this->sendStructuredRun($session, $prompt, $schema, $toolNames, $attachments, $runId, $mode, $provider, $model, $run, $context !== null);
                } finally {
                    $unwatch();
                }
            } catch (Throwable $failure) {
                $this->closeRun($session, $runId, $context, $failure);

                throw isset($this->failed[$runId]) ? $failure : self::surfaced($failure);
            }
        }, ttlSeconds: $this->integerConfig('lock_ttl', 300, $session), waitSeconds: $this->integerConfig('lock_wait', 0, $session));
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     * @param  bool  $supplied  whether the application or a parent run gave this run its context
     */
    private function sendStructuredRun(Session $session, string $prompt, Schema $schema, ?array $toolNames, array $attachments, string $runId, AgentMode $mode, string $provider, string $model, RunContext $run, bool $supplied = false): StructuredAgentResponse
    {
        $budget = $run->budget;

        event(new RunStarted(
            sessionKey: $session->key(),
            runId: $runId,
            mode: $mode->name,
            provider: $provider,
            model: $model,
            parentRunId: $run->parentRunId,
            rootRunId: $run->rootRunId(),
            harnessAgent: $session->agent(),
        ));

        $this->refuseSpentRun($session, $runId, $run, $budget, $prompt);

        try {
            $blank = $this->blankTurnsFor($session, $mode, $runId, $run);
            $run = $this->observedRun($run);
            $this->assertMeteredCompaction($run);
            $this->endRepeatedIdStep($session, $runId);
            $this->beginReading($session, $runId, $run);
            $offer = new ToolOffer;
            $tools = $this->heldBack($offer, $mode, $this->settled($session, $this->authorizedTools($mode, $session, $toolNames, $run, $runId, $scoped),
                $mode, $runId, run: $run, prompt: $prompt), $scoped);
            $history = SentHistory::of($session->thread()->historyToSend());
            $userMessage = $prompt === '' ? null : new UserMessage($prompt, $attachments);

            $generation = Prism::structured()
                ->using($provider, $model)
                ->withSchema($schema)
                ->withMessages($userMessage instanceof UserMessage ? [...PortableHistory::forCurrent($history, $provider, $model), $userMessage] : PortableHistory::forCurrent($history, $provider, $model))
                ->withTelemetryMetadata(sessionId: $session->key());

            if ($mode->providerOptions !== []) {
                $generation->withProviderOptions($mode->providerOptions);
            }

            $systemPrompt = app(MemoryHooks::class)->systemPrompt($this->skills->augmentPrompt($mode->systemPrompt, $mode->skills), $session, $prompt);
            if ($systemPrompt !== '') {
                $generation->withSystemPrompt($systemPrompt);
            }

            // G-391.4: activated tools only. A structured turn's transcript is
            // rebuilt from its steps, so injected input waits for a turn that
            // delivers it (the next one).
            $this->armBoundary($session, $runId, $run, $offer, null);
            if ($tools !== []) {
                $generation->withTools($tools)->withMaxSteps(! $run->capped() ? $this->requestSteps($session, $run) : 1);
            }
            if ($budget->maxOutputTokensPerCall !== null) {
                $generation->withMaxTokens($budget->maxOutputTokensPerCall);
            }
            // One model step per provider request, so the cancel flag is read
            // between steps (G-285); see send().
            // Its sequential fallback, priced before the first call (G-391.6).
            $fallback = $this->fallbackPlan($session, $runId, $mode, $provider, $model, $run);
            RunningStep::follow($runId, $prompt === '' ? null : new UserMessage($prompt, $attachments), $run);
            $spend = new StepSpend($run->ledger);
            $this->rememberingRunningCalls($generation, $session, $spend, $run, $runId);
            // Where core's structured turn does not look at approvals, a plain
            // turn leaves an approved call alone: the reply then stands behind
            // its approval, and the call never runs (README, "Structured turns").
            // One whose results core would put after a later row is still
            // carried out first. So is one of a turn that may go on at another
            // provider: core could run it there, with no start stored.
            $stepOnly = $supplied || $mode->subagents !== [] || $budget->maxSeconds !== null;
            $carriesOut = $stepOnly || $fallback !== null
                || self::structuredResolvesApprovals($generation->provider()) || $session->thread()->resolutionWouldTrail($prompt !== '');
            $response = ! $run->capped()
                ? (new StepCalls($this->stepDeadline($session, $mode)))->structured($generation, $run,
                    function (StructuredResponse $response) use ($session, &$userMessage, $runId, $offer, $blank, $schema, $spend, $stepOnly): void {
                        $this->refuseReusedCallIds($session, $response);
                        // A plain turn that an error ended stores its steps and no
                        // reply. One of a run tree, with subagents or a time limit
                        // stores the text of its last step as the reply too.
                        $this->recordTurn($session, StructuredTranscript::of($response, $userMessage, RunningStep::ran($runId), $this->toolNames($offer->current()), $blank,
                            $this->documentPassed($session, $runId, $schema, $response, $blank, $this->toolNames($offer->current())), ! $stepOnly && $spend->hasFailed()), $runId, $offer->current());
                    }, function (array $messages) use ($session, &$history, &$userMessage, $runId, $offer): void {
                        $this->recordTurn($session, $this->withoutHeldTexts($this->newOfResolution($messages, $history), $runId), $runId, $offer->current());
                        $history = $messages;
                        $userMessage = null;
                    }, $this->starter($session, $runId, $run), $spend, $fallback, $blank, $carriesOut)
                : $this->budgetedCalls($run, $provider, $model, $this->stepDeadline($session, $mode))->structured($generation, $run,
                    function (StructuredResponse $response) use ($session, &$userMessage, $runId, $offer, $blank, $schema): void {
                        $this->refuseReusedCallIds($session, $response);
                        $this->recordTurn($session, StructuredTranscript::of($response, $userMessage, RunningStep::ran($runId), $this->toolNames($offer->current()), $blank,
                            $this->documentPassed($session, $runId, $schema, $response, $blank, $this->toolNames($offer->current()))), $runId, $offer->current());
                    }, function (array $messages) use ($session, &$history, &$userMessage, $runId, $offer): void {
                        $this->recordTurn($session, $this->withoutHeldTexts($this->newOfResolution($messages, $history), $runId), $runId, $offer->current());
                        $history = $messages;
                        $userMessage = null;
                    }, $this->starter($session, $runId, $run), $fallback, $blank);

            // A turn holding a pending call (G-391.6 review round 2) has no
            // document yet either: never checked, never returned.
            $holding = ! in_array($response->finishReason, [FinishReason::Error, FinishReason::Unknown], true)
                && $this->awaitedBy($session, $runId) !== [];

            // A blank end_turn its continuations did not recover (G-391.3):
            // no document, and not a schema violation either. The run ends
            // EMPTY, reported as such, never read as a clean stop. A turn
            // holding a pending call (G-391.6 A) is never empty.
            $empty = ! in_array($response->finishReason, [FinishReason::Error, FinishReason::Unknown], true) && ! $holding && $blank->empty();
            $legacyFinish = RunOutcome::legacyFinish($response->finishReason, $empty);
            if ($empty) {
                $response = new StructuredResponse($response->steps, $response->text, null, FinishReason::Other,
                    $response->usage, $response->meta, $response->toolCalls, $response->providerToolCalls,
                    $response->toolResults, $response->additionalContent, $response->raw);
            }

            $violation = $holding || $empty ? null : $this->violationIn($schema, $response, $this->toolNames($offer->current()));
            if ($holding) {
                // A held turn has NO document yet: a provider may fill one on
                // the step that called the pending tool, and it was never
                // checked against the schema. Nothing unchecked is returned.
                // Its raw provider steps carry none either (PHP run17 Info 6a):
                // each step's document is cleared as the top-level one is.
                $steps = $response->steps->map(static fn (StructuredStep $step): StructuredStep => new StructuredStep(
                    $step->text, $step->finishReason, $step->usage, $step->meta, $step->messages, $step->systemPrompts,
                    $step->additionalContent, [], $step->toolCalls, $step->providerToolCalls, $step->toolResults, $step->raw,
                    $step->toolApprovalRequests));
                $response = new StructuredResponse($steps, $response->text, null, $response->finishReason,
                    $response->usage, $response->meta, $response->toolCalls, $response->providerToolCalls,
                    $response->toolResults, $response->additionalContent, $response->raw);
            }

            if ($violation instanceof StructuredSchemaViolation) {
                throw $violation;
            }

            $failed = in_array($response->finishReason, [FinishReason::Error, FinishReason::Unknown], true);
            $awaited = $failed ? [] : $this->awaitedBy($session, $runId);
            if ($failed) {
                $session->failRun($runId, $response->finishReason->value);
            } elseif ($awaited !== []) {
                $session->awaitTool($runId, $this->structuredToolCallNames($response));
            } else {
                $session->completeRun($runId, $legacyFinish, $this->structuredToolCallNames($response));
            }

            if ($awaited !== []) {
                $this->noteResume($session, $runId, $run);
            }

            $cancelled = $this->announceEnd($session, $runId, $run, $failed
                ? new RunFailed($session->key(), $runId, $response->finishReason->value,
                    $run->parentRunId, $run->rootRunId(), startedToolCalls: RunningStep::startedCalls($runId), harnessAgent: $session->agent())
                : ($awaited !== [] ? $this->awaitingEvent($session, $runId, $run, $awaited) : new RunFinished(
                    sessionKey: $session->key(),
                    runId: $runId,
                    finishReason: $legacyFinish,
                    steps: count($response->steps),
                    // A structured run returns a document or raises, so it has
                    // no state in which somebody has to decide something.
                    awaitingApproval: false,
                    parentRunId: $run->parentRunId,
                    rootRunId: $run->rootRunId(),
                    harnessAgent: $session->agent(),
                    outcome: RunOutcome::outcome($response->finishReason, false, $empty),
                    stopReason: RunOutcome::stopReason($response->finishReason, false, $empty),
                    providerStopReason: RunOutcome::providerStopReason($response->raw),
                    blankContinuations: $blank->used(),
                    injectionsCarried: count($session->pendingInjections()),
                )));
        } catch (Throwable $failure) {
            throw $this->failRunOn($session, $runId, $run, $failure, isset($offer) ? $offer->current() : []);
        }

        if ($cancelled) {
            throw RunNotPermitted::cancelled();
        }

        return new StructuredAgentResponse(
            runId: $runId,
            response: $response,
            parentRunId: $run->parentRunId,
            rootRunId: $run->rootRunId(),
            awaitingTool: $awaited,
            blankContinuations: $blank->used(),
            empty: $empty,
        );
    }

    /**
     * Whether a structured turn at this provider runs the approved calls of
     * the conversation it is given. Any class but core's own that does not is
     * taken to: the harness then runs them first, each with its start stored.
     */
    private static function structuredResolvesApprovals(Provider $provider): bool
    {
        if ($provider instanceof OpenAI && $provider::class === OpenAI::class) {
            return $provider->apiFormat !== 'chat_completions';
        }

        return ! in_array($provider::class, [Azure::class, DeepSeek::class, Groq::class, Ollama::class, Perplexity::class,
            Qwen::class, Replicate::class, XAI::class, Z::class], true);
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
     * Whether the document of this response may be stored as the answer: the
     * turn has ended with it and it satisfies the schema. A check that fails
     * for any other reason answers no, and the turn is stored without it.
     *
     * @param  list<string>  $offered  the names of the tools the run offered
     */
    private function documentPassed(Session $session, string $runId, Schema $schema, StructuredResponse $response, BlankTurns $blank, array $offered): bool
    {
        try {
            return ! $blank->empty()
                && $this->awaitedBy($session, $runId) === []
                && ! $this->violationIn($schema, $response, $offered) instanceof StructuredSchemaViolation;
        } catch (Throwable) {
            return false;
        }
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
        // The actor a metadata-only context names is the run's actor (review
        // round 2): as send() keeps it, for the claims a pending tool holds.
        yield from $this->taggedStream($session, $prompt, $toolNames, $additionalContent, $this->executionContext($context),
            new RunStepTagger($context?->turnId, buffered: false), $context?->metadataOnly === true ? $context->actor : null);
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
        $unwatch = $this->watchPlan($session, $tagger);
        try {
            foreach ($this->taggedStream($session, $prompt, $toolNames, $additionalContent, $this->executionContext($context), $tagger,
                $context?->metadataOnly === true ? $context->actor : null) as $event) {
                foreach ($tagger->drain() as $step) {
                    yield $step;
                }
            }
            foreach ($tagger->drain() as $step) {
                yield $step;
            }
        } finally {
            $unwatch();
        }
    }

    /**
     * Mix `plan_updated` steps into this stream when the host turned them on
     * (G-360, contract g282.3). Off by default: the stream then stays g282.1.
     *
     * @return Closure(): void the unwatch
     */
    private function watchPlan(Session $session, RunStepTagger $tagger, bool $written = false): Closure
    {
        $plans = app(Plans::class);
        if (! $plans->enabledFor($session) || ! $plans->limits()->runSteps) {
            return static function (): void {};
        }
        $tagger->plans(fn (): ?array => $plans->load($session), $written);

        return $plans->watch($session->key(), fn (array $plan) => $tagger->planUpdated($plan));
    }

    /**
     * Continue a run parked for approval, as tagged steps.
     *
     * The session lock is taken first; then `$record` writes the decisions,
     * through the same code as decide(), and reports where the parked run's
     * sequence ended. Only then are they reported and the run resumed on the
     * step path, which resolves
     * approvals from the thread. A dropped stream has lost nothing, and a
     * second decision for the same approval is refused before it is recorded,
     * because that approval is no longer pending (G-354).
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
            self::nestBeneathParent($session, $context);
            $this->settleOrRefuse($session);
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
        // A plan the decisions wrote is noted (G-360): this stream opens with
        // it even when the decision ended it, or the reader would never learn
        // that a draft was rejected.
        $decidedPlan = false;
        $capture = app(Plans::class)->watch($session->key(), function () use (&$decidedPlan): void {
            $decidedPlan = true;
        });
        try {
            $recorded = $record();
            [$parkedRunId, $lastSeq] = $recorded;
            // The decisions as RECORDED (round 13): on a step whose call ids
            // repeat every one is a denial, and the stream says so.
            $decisions = $recorded[2] ?? $decisions;
        } finally {
            $capture();
        }
        $tagger = new RunStepTagger($context?->turnId, buffered: true, seq: $lastSeq, resumeRunId: $parkedRunId);
        $unwatch = $this->watchPlan($session, $tagger, $decidedPlan);
        try {
            yield from $this->resumeTagged($session, $decisions, $context, $tagger);
        } finally {
            $unwatch();
        }
    }

    /**
     * @param  list<ToolApprovalResponse>  $decisions
     * @return Generator<int, RunStep>
     */
    private function resumeTagged(Session $session, array $decisions, ?RunContext $context, RunStepTagger $tagger): Generator
    {
        $actor = $context?->actor;
        $context = $this->executionContext($context);
        $runId = $tagger->claimRunId();
        $tagger->bind($session->key(), $runId, $context?->parentRunId, $context?->rootRunId(), $session->agent());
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
        $capped = $this->takesPricedPath($session, $context);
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
        $this->forgetRun($runId);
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
    private function taggedStream(Session $session, string $prompt, ?array $toolNames, array $additionalContent, ?RunContext $context, RunStepTagger $tagger, ?string $actor = null): Generator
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
            self::nestBeneathParent($session, $context);
            $this->settleOrRefuse($session);
            // Iterated rather than delegated with `yield from`: when the
            // consumer abandons the stream, the loop's iterator is freed before
            // this `finally` runs, so the run is closed out — its state written
            // under the fence — BEFORE the lock is released. Keys pass through.
            foreach ($this->lockedStream($session, $prompt, $toolNames, $context, $attachments, $tagger, $actor) as $key => $event) {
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
    private function lockedStream(Session $session, string $prompt, ?array $toolNames, ?RunContext $context, array $attachments, RunStepTagger $tagger, ?string $actor = null): Generator
    {

        if ($this->takesPricedPath($session, $context, $prompt)) {
            yield from $this->streamCapped($session, $prompt, $toolNames, $context, $attachments, $tagger, $actor);

            return;
        }

        if ($this->observerFor($context) !== null) {
            throw RunNotPermitted::callBudget('budget_observer_uncapped');
        }

        // The step path, always (G-285): it reads the run's cancel flag before
        // every model step and every tool call, which core's own multi-step
        // stream has no point to do.
        yield from $this->streamStepTree($session, $prompt, $toolNames, $context, $attachments, $tagger, $actor);
    }

    /**
     * @param  list<string>|null  $toolNames
     * @param  array<array-key, mixed>  $attachments
     * @return Generator<StreamEvent>
     */
    private function streamStepTree(Session $session, string $prompt, ?array $toolNames, ?RunContext $context, array $attachments, RunStepTagger $tagger, ?string $actor = null): Generator
    {
        $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());
        $this->assertUsableLimits($session, $mode, $context);
        $runId = $tagger->claimRunId();
        // Which run tree this run belongs to: decided once, here (G-381).
        $membership = app(RunTrees::class)->begin($session, $runId, $context, $prompt);
        // And how many steps it may take, from facts this runtime holds (G-387).
        [$facts, $paused] = $this->ownFacts($session, $mode, $context, $prompt);
        [$provider, $model] = $this->bindingFor($session, $mode, $context, $membership, $facts);
        Session::rememberProvider($session->key(), $provider);
        $run = $this->atMemberDepth($membership, $context ?? RunContext::root($runId, new RunBudget(
            maxSteps: $this->ceilingFor($session, $mode),
            maxSeconds: $this->nullableIntConfig('max_seconds'),
            maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
        ))->withActor($actor));
        $run = $this->boundedAgentRun($session, $run);
        // A cancelled run never resumes (G-285): refused before it begins.
        if ($session->resumesCancelledRun($prompt)) {
            throw RunNotPermitted::cancelled();
        }
        $this->continuePausedSteps($session, $prompt, $context, $run, $runId, $facts, $paused);
        $run = $this->planStreamRun($session, $runId, $run, $context, $prompt, $membership, $facts, $mode->name, $provider, $model, $tagger->turnId());
        $tagger->bind($session->key(), $runId, $run->parentRunId, $run->rootRunId(), $session->agent());
        $tagger->history(fn (): iterable => $session->thread()->messages());
        $resumedFrom = $this->resumedFrom($session, $prompt);
        $session->beginRun($runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId(), $tagger->turnId(),
            $membership, leaseSeconds: $this->integerConfig('lock_ttl', 300, $session));
        $unwatch = $this->watchCancel($session, $runId, $run, $resumedFrom);
        // A parked run continued under its own id has already STARTED once;
        // a second RunStarted for it would read as a new run.
        $this->announceStart($session, $runId, $run, $tagger->resuming()
            ? new RunResumed($session->key(), $runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId(), harnessAgent: $session->agent())
            : new RunStarted($session->key(), $runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId(), harnessAgent: $session->agent()),
            function () use ($unwatch, $session, $runId, $tagger): void {
                $unwatch();
                $this->rememberSeq($session, $runId, $tagger);
            });
        try {
            $this->refuseSpentRun($session, $runId, $run, $run->budget, $prompt);
        } catch (Throwable $refused) {
            $unwatch();
            $this->closeRun($session, $runId, $run, $refused);
            $this->rememberSeq($session, $runId, $tagger);
            $this->leave($runId, $tagger);

            throw self::surfaced($refused);
        }
        $recorded = false;
        $finish = FinishReason::Unknown;
        $providerStop = null;
        $blank = null;
        $steps = 0;
        $awaitingApproval = false;
        $ended = false;
        try {
            $blank = $this->blankTurnsFor($session, $mode, $runId, $run);
            $run = $this->observedRun($run);
            $this->endRepeatedIdStep($session, $runId);
            $this->beginReading($session, $runId, $run);
            $offer = new ToolOffer;
            $gate = new StepGate($runId);
            $tools = $this->settled($session, $this->authorizedTools($mode, $session, $toolNames, $run, $runId, $scoped), $mode, $runId, $closed, $run, prompt: $prompt);
            $stepTools = GatedStepTool::all($tools, $gate);
            if ($stepTools === null) {
                $gate = null;
            }
            $tools = $this->heldBack($offer, $mode, $stepTools ?? $tools, $scoped);
            $history = SentHistory::of($session->thread()->historyToSend());
            $generation = Prism::text()->using($provider, $model)
                ->withMessages($prompt === '' ? PortableHistory::forCurrent($history, $provider, $model) : [...PortableHistory::forCurrent($history, $provider, $model), new UserMessage($prompt, $attachments)])
                ->withTelemetryMetadata(sessionId: $session->key());
            $this->followingSteps($generation, $runId, $prompt, $attachments, $run);
            if ($mode->providerOptions !== []) {
                $generation->withProviderOptions($mode->providerOptions);
            }
            $systemPrompt = app(MemoryHooks::class)->systemPrompt($this->skills->augmentPrompt($mode->systemPrompt, $mode->skills), $session, $prompt);
            if ($systemPrompt !== '') {
                $generation->withSystemPrompt($systemPrompt);
            }
            // G-391.4: activated tools, and a person's injected messages. A
            // stream records each step as it ends, so only the prompt (when
            // no step recorded it yet) and the messages are new here.
            $this->armBoundary($session, $runId, $run, $offer, function (array $current, array $person) use ($session, $prompt, $attachments, $runId, $offer, &$recorded): void {
                $this->recordTurn($session, [
                    ...(! $recorded && $prompt !== '' ? [new UserMessage($prompt, $attachments)] : []), ...array_column($person, 'message'),
                ], $runId, $offer->current(), $person);
                $recorded = true;
            });
            $tagger->offered($this->toolNames($tools));
            yield from $this->closedCalls($tagger, $closed);
            if ($tools !== []) {
                $generation->withTools($tools);
            }
            if ($run->budget->maxOutputTokensPerCall !== null) {
                $generation->withMaxTokens($run->budget->maxOutputTokensPerCall);
            }
            // Its sequential fallback, priced before the first call (G-391.6).
            $fallback = $this->fallbackPlan($session, $runId, $mode, $provider, $model, $run);
            yield from $this->observed($tagger, (new StepCalls($this->stepDeadline($session, $mode)))->stream($generation, $run,
                function (array $messages, TextResponse $response) use ($session, $prompt, $attachments, $runId, $offer, &$recorded, &$finish, &$providerStop, &$steps, &$awaitingApproval): void {
                    $this->recordTurn($session, [
                        ...(! $recorded && $prompt !== '' ? [new UserMessage($prompt, $attachments)] : []), ...$messages,
                    ], $runId, $offer->current());
                    $recorded = true;
                    $finish = $response->finishReason;
                    $providerStop = RunOutcome::providerStopReason($response->raw);
                    $steps++;
                    foreach ($messages as $message) {
                        if ($message instanceof AssistantMessage && $message->toolApprovalRequests !== []) {
                            $awaitingApproval = true;
                        }
                    }
                }, $this->resolutionOf($session, $history, $runId, $offer, $recorded), $this->starter($session, $runId, $run), $gate, new TurnCallIds($session), $fallback, $blank));
        } catch (Throwable $failure) {
            $ended = true;

            throw $this->failRunOn($session, $runId, $run, $failure, isset($offer) ? $offer->current() : []);
        } finally {
            $unwatch();
            if (! $ended && ($session->run()['status'] ?? null) === 'running') {
                if (! $recorded && $prompt !== '') {
                    $thread = $session->thread();
                    $message = new UserMessage($prompt, $attachments);
                    self::recordInRun($session, $runId, static fn () => $thread->record([$message], $runId));
                }
                if (in_array($finish, [FinishReason::Error, FinishReason::Unknown], true)) {
                    $unstored = $this->markFailed($session, $runId, $finish->value);
                    $this->announceEnd($session, $runId, $run, new RunFailed($session->key(), $runId, $finish->value, $run->parentRunId, $run->rootRunId(),
                        startedToolCalls: RunningStep::startedCalls($runId), harnessAgent: $session->agent()));
                    if ($unstored instanceof SessionLocked) {
                        throw $unstored;
                    }
                } elseif (($awaited = $this->awaitedBy($session, $runId)) !== []) {
                    // Waiting on a tool that outlasts the turn (G-391.6 A): not finished.
                    $this->noteResume($session, $runId, $run);
                    $session->awaitTool($runId);
                    $this->announceEnd($session, $runId, $run, $this->awaitingEvent($session, $runId, $run, $awaited));
                } else {
                    // A blank end_turn its continuations did not recover (G-391.3).
                    $empty = $blank?->empty() ?? false;
                    $session->completeRun($runId, RunOutcome::legacyFinish($finish, $empty));
                    $this->announceEnd($session, $runId, $run, new RunFinished($session->key(), $runId, RunOutcome::legacyFinish($finish, $empty),
                        $steps, $awaitingApproval, $run->parentRunId, $run->rootRunId(), harnessAgent: $session->agent(),
                        outcome: RunOutcome::outcome($finish, $awaitingApproval, $empty),
                        stopReason: RunOutcome::stopReason($finish, $awaitingApproval, $empty),
                        providerStopReason: $providerStop, blankContinuations: $blank?->used() ?? 0,
                        injectionsCarried: count($session->pendingInjections())));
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
    private function streamCapped(Session $session, string $prompt, ?array $toolNames, ?RunContext $context, array $attachments, RunStepTagger $tagger, ?string $actor = null): Generator
    {
        $mode = $this->modes->forAgent($session->agent())->resolve($session->mode());
        $this->assertUsableLimits($session, $mode, $context);
        $runId = $tagger->claimRunId();
        // Which run tree this run belongs to: decided once, here (G-381).
        $membership = app(RunTrees::class)->begin($session, $runId, $context, $prompt);
        // And how many steps it may take, from facts this runtime holds (G-387).
        [$facts, $paused] = $this->ownFacts($session, $mode, $context, $prompt);
        [$provider, $model] = $this->bindingFor($session, $mode, $context, $membership, $facts);
        Session::rememberProvider($session->key(), $provider);
        $run = $this->atMemberDepth($membership, $context ?? RunContext::root($runId, new RunBudget(
            maxSteps: $this->ceilingFor($session, $mode),
            maxCostUsd: $this->floatConfig('max_cost_usd'),
            maxSeconds: $this->nullableIntConfig('max_seconds'),
            maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
        ))->withActor($actor));
        $run = $this->boundedAgentRun($session, $run);
        // A cancelled run never resumes (G-285): refused before it begins.
        if ($session->resumesCancelledRun($prompt)) {
            throw RunNotPermitted::cancelled();
        }
        $this->continuePausedSteps($session, $prompt, $context, $run, $runId, $facts, $paused);
        $run = $this->planStreamRun($session, $runId, $run, $context, $prompt, $membership, $facts, $mode->name, $provider, $model, $tagger->turnId());
        $tagger->bind($session->key(), $runId, $run->parentRunId, $run->rootRunId(), $session->agent());
        $tagger->history(fn (): iterable => $session->thread()->messages());
        $resumedFrom = $this->resumedFrom($session, $prompt);
        $session->beginRun($runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId(), $tagger->turnId(),
            $membership, leaseSeconds: $this->integerConfig('lock_ttl', 300, $session));
        $unwatch = $this->watchCancel($session, $runId, $run, $resumedFrom);
        // A parked run continued under its own id has already STARTED once;
        // a second RunStarted for it would read as a new run.
        $this->announceStart($session, $runId, $run, $tagger->resuming()
            ? new RunResumed($session->key(), $runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId(), harnessAgent: $session->agent())
            : new RunStarted($session->key(), $runId, $mode->name, $provider, $model, $run->parentRunId, $run->rootRunId(), harnessAgent: $session->agent()),
            function () use ($unwatch, $session, $runId, $tagger): void {
                $unwatch();
                $this->rememberSeq($session, $runId, $tagger);
            });
        // The same refusal as every other path, before anything is recorded:
        // no user row, and no result closing an approval still pending.
        try {
            $this->refuseSpentRun($session, $runId, $run, $run->budget, $prompt);
        } catch (Throwable $refused) {
            $unwatch();
            $this->closeRun($session, $runId, $run, $refused);
            $this->rememberSeq($session, $runId, $tagger);
            $this->leave($runId, $tagger);

            throw self::surfaced($refused);
        }
        $recorded = false;
        $finish = FinishReason::Unknown;
        $providerStop = null;
        $blank = null;
        $steps = 0;
        $awaitingApproval = false;
        $ended = false;
        try {
            $blank = $this->blankTurnsFor($session, $mode, $runId, $run);
            $run = $this->observedRun($run);
            $this->assertMeteredCompaction($run);
            $this->endRepeatedIdStep($session, $runId);
            $this->beginReading($session, $runId, $run);
            $offer = new ToolOffer;
            $gate = new StepGate($runId);
            $tools = $this->settled($session, $this->authorizedTools($mode, $session, $toolNames, $run, $runId, $scoped), $mode, $runId, $closed, $run, prompt: $prompt);
            $stepTools = GatedStepTool::all($tools, $gate);
            if ($stepTools === null) {
                $gate = null;
            }
            $tools = $this->heldBack($offer, $mode, $stepTools ?? $tools, $scoped);
            $history = SentHistory::of($session->thread()->historyToSend());
            $generation = Prism::text()->using($provider, $model)
                ->withMessages($prompt === '' ? PortableHistory::forCurrent($history, $provider, $model) : [...PortableHistory::forCurrent($history, $provider, $model), new UserMessage($prompt, $attachments)])
                ->withTelemetryMetadata(sessionId: $session->key());
            $this->followingSteps($generation, $runId, $prompt, $attachments, $run);
            if ($mode->providerOptions !== []) {
                $generation->withProviderOptions($mode->providerOptions);
            }
            $systemPrompt = app(MemoryHooks::class)->systemPrompt($this->skills->augmentPrompt($mode->systemPrompt, $mode->skills), $session, $prompt);
            if ($systemPrompt !== '') {
                $generation->withSystemPrompt($systemPrompt);
            }
            // G-391.4: activated tools, and a person's injected messages. A
            // stream records each step as it ends, so only the prompt (when
            // no step recorded it yet) and the messages are new here.
            $this->armBoundary($session, $runId, $run, $offer, function (array $current, array $person) use ($session, $prompt, $attachments, $runId, $offer, &$recorded): void {
                $this->recordTurn($session, [
                    ...(! $recorded && $prompt !== '' ? [new UserMessage($prompt, $attachments)] : []), ...array_column($person, 'message'),
                ], $runId, $offer->current(), $person);
                $recorded = true;
            });
            $tagger->offered($this->toolNames($tools));
            yield from $this->closedCalls($tagger, $closed);
            if ($tools !== []) {
                $generation->withTools($tools);
            }
            // Its sequential fallback, priced before the first call (G-391.6).
            $fallback = $this->fallbackPlan($session, $runId, $mode, $provider, $model, $run);
            yield from $this->observed($tagger, $this->budgetedCalls($run, $provider, $model, $this->stepDeadline($session, $mode))->stream($generation, $run,
                function (array $messages, TextResponse $response) use ($session, $prompt, $attachments, $runId, $offer, &$recorded, &$finish, &$providerStop, &$steps, &$awaitingApproval): void {
                    $this->recordTurn($session, [
                        ...(! $recorded && $prompt !== '' ? [new UserMessage($prompt, $attachments)] : []), ...$messages,
                    ], $runId, $offer->current());
                    $recorded = true;
                    $finish = $response->finishReason;
                    $providerStop = RunOutcome::providerStopReason($response->raw);
                    $steps++;
                    foreach ($messages as $message) {
                        if ($message instanceof AssistantMessage && $message->toolApprovalRequests !== []) {
                            $awaitingApproval = true;
                        }
                    }
                }, $this->resolutionOf($session, $history, $runId, $offer, $recorded), $this->starter($session, $runId, $run), $gate, new TurnCallIds($session), $fallback, $blank));
        } catch (Throwable $failure) {
            $ended = true;

            throw $this->failRunOn($session, $runId, $run, $failure, isset($offer) ? $offer->current() : []);
        } finally {
            $unwatch();
            if (! $ended && ($session->run()['status'] ?? null) === 'running') {
                if (! $recorded && $prompt !== '') {
                    $thread = $session->thread();
                    $message = new UserMessage($prompt, $attachments);
                    self::recordInRun($session, $runId, static fn () => $thread->record([$message], $runId));
                }
                if (in_array($finish, [FinishReason::Error, FinishReason::Unknown], true)) {
                    $unstored = $this->markFailed($session, $runId, $finish->value);
                    $this->announceEnd($session, $runId, $run, new RunFailed($session->key(), $runId, $finish->value, $run->parentRunId, $run->rootRunId(),
                        startedToolCalls: RunningStep::startedCalls($runId), harnessAgent: $session->agent()));
                    if ($unstored instanceof SessionLocked) {
                        throw $unstored;
                    }
                } elseif (($awaited = $this->awaitedBy($session, $runId)) !== []) {
                    // Waiting on a tool that outlasts the turn (G-391.6 A): not finished.
                    $this->noteResume($session, $runId, $run);
                    $session->awaitTool($runId);
                    $this->announceEnd($session, $runId, $run, $this->awaitingEvent($session, $runId, $run, $awaited));
                } else {
                    // A blank end_turn its continuations did not recover (G-391.3).
                    $empty = $blank?->empty() ?? false;
                    $session->completeRun($runId, RunOutcome::legacyFinish($finish, $empty));
                    $this->announceEnd($session, $runId, $run, new RunFinished($session->key(), $runId, RunOutcome::legacyFinish($finish, $empty),
                        $steps, $awaitingApproval, $run->parentRunId, $run->rootRunId(), harnessAgent: $session->agent(),
                        outcome: RunOutcome::outcome($finish, $awaitingApproval, $empty),
                        stopReason: RunOutcome::stopReason($finish, $awaitingApproval, $empty),
                        providerStopReason: $providerStop, blankContinuations: $blank?->used() ?? 0,
                        injectionsCarried: count($session->pendingInjections())));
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
     * The parked run an empty-prompt turn continues, read before the new run
     * begins (G-285): a cancel written for it while this turn waited on the
     * session lock must stop this turn too. Null for a new prompt.
     */
    private function resumedFrom(Session $session, string $prompt): ?string
    {
        $id = $prompt === '' ? ($session->run()['id'] ?? null) : null;

        return is_string($id) ? $id : null;
    }

    /**
     * Watch this run's durable cancel flag on its tree's ledger (G-285), for
     * as long as the run executes in this process. Returns the unwatch.
     *
     * @return Closure(): void
     */
    private function watchCancel(Session $session, string $runId, RunContext $run, ?string $resumedFrom = null): Closure
    {
        return $run->ledger->watchCancel(static fn (): bool => $session->cancelRequestedFor($runId)
            || ($resumedFrom !== null && $resumedFrom !== $runId && $session->cancelRequestedFor($resumedFrom)));
    }

    /**
     * End a run refused before it called anything: cancelled, with its event,
     * or failed on its budget, which has never announced itself.
     */
    private function endRun(Session $session, string $runId, RunContext $run, string $why): void
    {
        if ($why === 'cancelled') {
            $session->cancelRun($runId);
            $this->announceEnd($session, $runId, $run, null);

            return;
        }
        $session->failRun($runId, $why);
        if ($session->runStatus($runId) === 'cancelled') {
            $this->announceEnd($session, $runId, $run, null);
        }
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
     * The class label a step deadline recorded on the failure it raised for
     * THIS run (G-430): read only from a refusal StepDeadline built for $run,
     * never from one another run's step built (a nested step's, escaping into
     * this run) nor from one built anywhere else.
     */
    private static function deadlineFailure(Throwable $failure, ?RunContext $run): ?string
    {
        if (StepDeadline::builtFor($failure, $run) !== true) {
            return null;
        }

        return $failure instanceof StepDeadlineExceeded || $failure instanceof RunNotPermitted ? $failure->deadlineFailure() : null;
    }

    /**
     * What a failed run records as its failure: `budget` for this run's own
     * refusal; a step deadline refusal built for another run (a nested step's)
     * is recorded by its class, as any other failure.
     */
    private static function failureOf(Throwable $failure, ?RunContext $run): string
    {
        return $failure instanceof RunNotPermitted && StepDeadline::builtFor($failure, $run) !== false
            ? 'budget'
            : ClassLabel::of($failure);
    }

    /**
     * End a run that threw: cancelled when a cancel stopped it, failed
     * otherwise, and announced either way. What it did and has not stored
     * yet is stored first ({@see self::ended()}).
     *
     * @param  list<Tool>  $tools
     * @return Throwable the error the caller receives
     */
    private function failRunOn(Session $session, string $runId, RunContext $run, Throwable $failure, array $tools = []): Throwable
    {
        if ($failure instanceof SessionLockLost && $failure->isWriteRejected()) {
            // The lease is lost (G-414): the session is another worker's, so
            // this run writes nothing more, not even its end (as closeRun).
            $this->settleStart($runId);

            return self::surfaced($failure);
        }
        $policy = $failure instanceof PolicyCheckFailed;
        $failure = $this->ended($failure, $session, $runId, $tools);
        // A runner start is settled before its end is written or announced.
        $this->settleStart($runId);
        // Only a real cancel (G-285 R6): the code alone is not one.
        if ($this->cancelledBy($session, $runId, $run, $failure)) {
            $session->cancelRun($runId);
        } else {
            $this->markFailed($session, $runId, self::failureOf($failure, $run), $failure, self::deadlineFailure($failure, $run));
        }
        $this->failed[$runId] = true;
        $this->announceEnd($session, $runId, $run, new RunFailed($session->key(), $runId, ClassLabel::of($failure),
            $run->parentRunId, $run->rootRunId(), startedToolCalls: RunningStep::startedCalls($runId), harnessAgent: $session->agent()));

        return $policy ? $failure : self::surfaced($failure);
    }

    /**
     * Plan a streamed run, which plans BEFORE it begins (G-285 R2): a turn
     * refused for continuing a cancelled run tree still begins its run,
     * makes no provider call, and is closed cancelled with its own
     * RunCancelled and no RunStarted, exactly as on send().
     *
     * @param  array{tree: array{session: string, run: string}|'host'|'none', spends: string|null, depth: int, route: string}  $membership
     * @param  array<string, mixed>  $facts
     */
    private function planStreamRun(Session $session, string $runId, RunContext $run, ?RunContext $context, string $prompt, array $membership, array $facts, string $mode, string $provider, string $model, ?string $turnId): RunContext
    {
        try {
            return $this->planRun($session, $runId, $run, $context, $prompt, $membership, begun: false, facts: $facts);
        } catch (RunNotPermitted $refused) {
            if ($refused->code() === 'run_cancelled') {
                $session->beginRun($runId, $mode, $provider, $model, $run->parentRunId, $run->rootRunId(), $turnId, $membership);
                $this->endRun($session, $runId, $run, 'cancelled');
            }

            throw $refused;
        }
    }

    /**
     * Whether a run that threw was stopped by a cancel (G-285): the
     * harness's own `run_cancelled` refusal AND a cancel this run really
     * reads, its durable flag (or its tree's) or its own ledger. The code
     * alone is no cancel: host code (a tool without error handling, a
     * provider client) can throw the same refusal, and is never read as a
     * person's cancel. Such a run fails, with RunFailed.
     */
    private function cancelledBy(Session $session, string $runId, ?RunContext $run, Throwable $failure): bool
    {
        if (! $failure instanceof RunNotPermitted || $failure->code() !== 'run_cancelled') {
            return false;
        }
        try {
            return $session->cancelRequestedFor($runId) || ($run !== null && $run->ledger->cancelRequested());
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Fire a streamed run's start event (G-387). The run already began, so a
     * listener that throws (an Error as much as an Exception) fails it, by
     * class name only, with its RunFailed, after `$cleanup`; the throw then
     * propagates. A run is never left `running` by its own start event.
     *
     * @param  Closure(): void  $cleanup
     */
    private function announceStart(Session $session, string $runId, RunContext $run, HarnessEvent $event, Closure $cleanup): void
    {
        try {
            event($event);
        } catch (Throwable $failure) {
            try {
                $cleanup();
            } finally {
                $this->closeRun($session, $runId, $run, $failure);
            }

            throw $failure;
        }
    }

    /**
     * Fire the run's terminal event — or {@see RunCancelled} INSTEAD of it,
     * when the run ended cancelled (G-285). Returns whether it was cancelled.
     *
     * From the end this run STORED, never the cancel mask: a cancel that
     * settled the run after its end (parked on a person) announced its own
     * RunCancelled, so this run announces the end it wrote, and RunCancelled
     * is announced once.
     */
    private function announceEnd(Session $session, string $runId, RunContext $run, ?HarnessEvent $event): bool
    {
        if ($session->runStatus($runId) !== 'cancelled') {
            if ($event !== null) {
                event($event);
            }

            return false;
        }
        $turnId = $session->run()['turn_id'] ?? null;
        event(new RunCancelled($session->key(), $runId, $run->parentRunId, $run->rootRunId(), $session->agent(),
            is_string($turnId) ? $turnId : null));

        return true;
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
    private function markFailed(Session $session, string $runId, string $failure, ?Throwable $own = null, ?string $deadline = null): ?SessionLocked
    {
        try {
            $session->failRun($runId, $failure, $deadline);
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

    /**
     * The run's sequential provider fallback (G-391.6), or null when its mode
     * lists none (or the run narrowed it to none): such a run is exactly the
     * run it was before fallback existed.
     *
     * Every binding, the primary included, is priced HERE, before the first
     * call: an unpriced one refuses the run with `budget_unpriced` now, never
     * at failover.
     */
    private function fallbackPlan(Session $session, string $runId, AgentMode $mode, string $provider, string $model, RunContext $run): ?FallbackPlan
    {
        if ($mode->fallback === []) {
            return null;
        }
        $primary = new FallbackBinding($provider, $model);
        $chain = FallbackChain::narrowed($mode->fallback, $run->fallback, $primary);
        if ($chain === []) {
            return null;
        }
        $prices = [];
        foreach ([$primary, ...$chain] as $binding) {
            if ($run->capped()) {
                $prices[FallbackPlan::key($binding)] = CallBudget::forRun($run, $binding->provider, $binding->model, $this->pricing);
            } else {
                CallBudget::assertPriced($run, $binding->provider, $binding->model, $this->pricing);
            }
        }

        return new FallbackPlan(
            primary: $primary,
            chain: $chain,
            primaryOptions: $mode->providerOptions,
            retries: max(0, $this->integerConfig('step_retries', 2, $session)),
            // Capped: the wait is taken holding the session lock.
            backoffMs: min(FallbackPlan::MAX_BACKOFF_MS, max(0, $this->integerConfig('fallback_backoff_ms', 0, $session))),
            prices: $prices,
            announce: static function (HarnessEvent $event): void {
                event($event);
            },
            windows: app(LimitWindows::class),
            timer: app(FallbackTimer::class),
            sessionKey: $session->key(),
            runId: $runId,
            parentRunId: $run->parentRunId,
            rootRunId: $run->rootRunId(),
            harnessAgent: $session->agent(),
        );
    }

    private function budgetedCalls(RunContext $run, string $provider, string $model, ?float $stepDeadline = null): BudgetedCalls
    {
        return new BudgetedCalls(CallBudget::forRun($run, $provider, $model, $this->pricing), $stepDeadline);
    }

    /**
     * The deadline each model step of this run asks for (G-430): the
     * session object's own, else the mode's, else the named agent's or the
     * app's `step_deadline`. The run's remaining `max_seconds` cuts it per
     * step ({@see StepDeadline::start()}). Validated before the run began.
     */
    private function stepDeadline(Session $session, AgentMode $mode): ?float
    {
        return $session->stepDeadline() ?? $mode->stepDeadline
            ?? StepDeadline::parse($this->agentValue($session, 'step_deadline'), 'prism-harness.agent');
    }

    /** @internal The app's step deadline, for a workflow's model calls ({@see PrismLlmClient}). */
    public function flowStepDeadline(?Session $session): ?float
    {
        return StepDeadline::parse($session === null ? ($this->config['step_deadline'] ?? null) : $this->agentValue($session, 'step_deadline'), 'prism-harness.agent');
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
        if (! $run->capped()) {
            throw RunNotPermitted::callBudget('budget_observer_uncapped');
        }

        return $run->observer !== null ? $run : $run->withBudget($run->budget, $observer);
    }

    private function assertMeteredCompaction(RunContext $run): void
    {
        if ($run->capped() && app(CompactionStrategy::class) instanceof SummarisingCompaction) {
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
                // A workflow's model call or tool takes nothing from a turn
                // waiting on a tool that outlasts it (G-391.6 A, F8).
                $this->settleOrRefuse($session);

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

        if ($entries[$name]['gated']) {
            $this->emitToolDecision(ToolAutoAllowed::class, $session, self::FLOW_RUN, $entries[$name]['tool'], $name, $arguments, 'policy');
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
            $detailed = $this->modeSkillReader($mode, $this->tools->resolveDetailed(array_values(array_unique(array_diff($names, $subagents))), $view, $additional));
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
            if ($entry['gated'] && ! $this->toolPolicy()->allows($this->tools->declarationOf($tool))) {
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
        $this->emitToolDecision(ToolDenied::class, $session, self::FLOW_RUN, $tool, $tool->name(), $arguments, 'policy', $reason);
        // Deprecated, still emitted for listeners written against 0.26.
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
                $additional[$subagent->name] = ['tool' => ($this->subagentRunner)()->tool($subagent, $view, $run, $runId, $mode), 'owner' => 'harness.subagent', 'source' => 'builtin'];
            }
            // G-360: the plan tools, when the host and this mode turned plans on.
            if (! $inspection) {
                foreach (app(Plans::class)->tools($view, $mode->name) as $name => $tool) {
                    $names[] = $name;
                    $additional[$name] = ['tool' => $tool, 'owner' => 'harness.plans', 'source' => 'builtin'];
                }
            }
            $detailed = $this->modeSkillReader($mode, $this->tools->resolveDetailed($names, $view, $additional));
            $resolved = [];
            $gates = [];
            foreach ($detailed as $name => $entry) {
                // Plan tools gate themselves (G-360); the mode's gate never wraps them.
                $resolved[$name] = $mode->needsApproval($name) && ! in_array($name, PlanMachine::TOOLS, true)
                    ? $this->gated($view, $entry['tool'], $runId, $gates) : $entry['tool'];
            }
            if ($view->agent() !== null && isset($resolved['complete_task'])) {
                $authorizer = $this->authorizer->forSession($view);
                if (! $authorizer->enabled() || ! $authorizer->hasCallPolicy()) {
                    throw new \LogicException('Named task completion requires enabled authorization and an explicit call policy.');
                }
            }
            $offered = $inspection ? $this->authorizer->allowed($view, $resolved) : self::gatesAsked($this->offered($view, $resolved), $gates);
            $descriptors = [];
            foreach ($offered as $tool) {
                $descriptors[] = ['name' => $tool->name(), 'owner' => $detailed[$tool->name()]['owner'], 'source' => $detailed[$tool->name()]['source']];
            }

            return ['tools' => $offered, 'descriptors' => $descriptors];
        });
    }

    /**
     * The tools this run may offer, each asking for the run's own stop.
     *
     * @param  list<string>|null  $toolNames
     *
     * @param-out bool $scoped  whether the offer is a parked step's stored one
     *
     * @return list<Tool>
     */
    private function authorizedTools(AgentMode $mode, Session $session, ?array $toolNames, RunContext $run, string $runId, ?bool &$scoped = null): array
    {
        $scoped = false;
        if ($session->agent() !== null) {
            return $this->cancelGuarded($this->approvalScopedOffer($session, $this->ownedOffer($mode, $session, $toolNames, $run, $runId)['tools'], $runId, $scoped), $run, $runId);
        }
        $names = $this->toolNamesFor($mode, $toolNames);
        if ($mode->skills !== []) {
            $names[] = 'skill_read';
        }
        $resolved = array_map(static fn (array $entry): Tool => $entry['tool'],
            $this->modeSkillReader($mode, $this->tools->resolveDetailed(array_values(array_unique($names)), $session)));

        // Subagents are authority, so they go through the SAME authorization
        // pass as any other tool rather than around it.
        foreach ($this->subagentTools($mode, $session, $run, $runId) as $name => $tool) {
            $resolved[$name] = $tool;
        }

        // Marked BEFORE authorization, so an approval-gated tool that the policy
        // then removes never reaches the model at all — rather than being
        // offered and stopping the run on a request nobody can grant.
        $gates = [];
        foreach ($resolved as $name => $tool) {
            if ($mode->needsApproval($name)) {
                $resolved[$name] = $this->gated($session, $tool, $runId, $gates);
            }
        }

        // G-360: the plan tools, when the host and this mode turned plans on.
        // Added AFTER the mode's gate: they gate themselves (a draft, a change
        // and an approval pause are core approvals bound to their arguments),
        // so the host policy's per-call gate never sits in front of them.
        foreach (app(Plans::class)->tools($session, $mode->name) as $name => $tool) {
            $resolved[$name] = $tool;
        }

        return $this->cancelGuarded($this->approvalScopedOffer($session, self::gatesAsked($this->offered($session, $resolved), $gates), $runId, $scoped), $run, $runId);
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
     * Each gated tool, asked once more right before each of its calls: in
     * front of the application's policies, which are asked about the tool
     * itself.
     *
     * @param  list<Tool>  $tools
     * @param  array<string, Closure(array<array-key, mixed>): ?string>  $gates  by tool name ({@see self::gated()})
     * @return list<Tool>
     */
    private static function gatesAsked(array $tools, array $gates): array
    {
        return array_map(static fn (Tool $tool): Tool => isset($gates[$tool->name()]) ? GatedTool::of($tool, $gates[$tool->name()]) : $tool, $tools);
    }

    /**
     * `skill_read` reads only THIS mode's skills, on every path (G-391.4).
     * The registry holds one reader for every mode, able to open any skill in
     * the registry; a run, a workflow and an inspection get the mode's own
     * instead, so a model can neither read nor activate a skill outside its
     * mode. A mode with no skills gets a reader that refuses every skill.
     *
     * @template T of array{tool: Tool, owner: string, source: string}
     *
     * @param  array<string, T>  $detailed
     * @return array<string, T>
     */
    private function modeSkillReader(AgentMode $mode, array $detailed): array
    {
        if (isset($detailed['skill_read'])) {
            $detailed['skill_read']['tool'] = $this->skills->readerTool($mode->skills);
        }

        return $detailed;
    }

    /**
     * The run's first offer (G-391.4): the resolved offer without the tools
     * its mode's skills declare, which a successful `skill_read` of the
     * skill brings in at the next step. Only names the pipeline already
     * produced can be held back, so only those can ever be activated.
     *
     * @param  list<Tool>  $resolved
     * @return list<Tool>
     */
    private function heldBack(?ToolOffer $offer, AgentMode $mode, array $resolved, bool $scoped): array
    {
        if ($offer === null) {
            return $resolved;
        }
        $declared = [];
        foreach ($mode->skills as $skill) {
            $declared[$skill] = $this->skills->declaredTools($skill);
        }

        return $offer->settle($resolved, $declared, $scoped);
    }

    /**
     * Arm the run's step boundary (G-391.4): before each provider request,
     * after the step's tool results, the tools a skill read activated enter
     * the offer, and a person's injected messages are delivered.
     *
     * @param  (Closure(list<Message>, list<array{message: UserMessage, meta: array<string, mixed>}>): void)|null  $record  records what the run has not yet recorded, then the injected messages; null where the path does not deliver injected input mid-turn
     */
    private function armBoundary(Session $session, string $runId, RunContext $run, ToolOffer $offer, ?Closure $record): void
    {
        $continued = false;
        RunHooks::onBoundary($runId,
            function (TextPending|StructuredPending $generation) use ($session, $runId, $run, $offer, $record): void {
                $activated = $offer->apply();
                if ($activated !== []) {
                    $generation->withTools($offer->current());
                    foreach ($activated as $skill => $names) {
                        event(new ToolsActivated($session->key(), $runId, (string) $skill, $names, $run->parentRunId, $run->rootRunId(), $session->agent()));
                    }
                }
                if ($record !== null) {
                    $this->deliverInjections($session, $runId, $run, $generation, $record);
                }
            },
            function () use ($session, $run, $record, &$continued): bool {
                // At most once per run, only when the host chose `continue`,
                // and never for a cancelled run: the cancel is read FIRST
                // (G-285), before anything else decides on another step.
                if ($record === null || $run->ledger->cancelRequested() || $continued || ! InjectedInput::continuesOnTurnEnd()
                    || $session->pendingInjections() === [] || $session->thread()->pendingApprovalIds() !== []) {
                    return false;
                }
                $continued = true;

                return true;
            },
            static function (string $skill) use ($offer): void {
                $offer->read($skill);
            });
    }

    /**
     * Deliver the session's injected messages (G-391.4): recorded in the
     * thread as the PERSON'S rows first, then appended after the step's tool
     * results to the request about to be sent, then removed from the inbox.
     * A crash before the record leaves them in the inbox; nothing is lost.
     * EFFECTIVELY ONCE: each row carries its inbox entry's random id, and a
     * delivery skips (and clears) an entry the thread already holds, so a
     * crash between the record and the inbox write never delivers twice.
     *
     * Never while a step on the session waits on a person: a user row would
     * replace that step, and chat must never stand in for a decision.
     *
     * @param  Closure(list<Message>, list<array{message: UserMessage, meta: array<string, mixed>}>): void  $record
     */
    private function deliverInjections(Session $session, string $runId, RunContext $run, TextPending|StructuredPending $generation, Closure $record): void
    {
        // A cheap read first: no lock at a boundary with nothing queued.
        if ($session->pendingInjections() === []) {
            return;
        }
        $step = $run->ledger->steps();
        $delivered = $session->deliverInjections(function (array $entries) use ($session, $step, $generation, $record): bool {
            if ($session->thread()->pendingApprovalIds() !== []) {
                return false;
            }
            $person = [];
            foreach ($entries as $entry) {
                $person[] = ['message' => new UserMessage($entry['text']), 'meta' => [
                    'id' => $entry['id'], 'origin' => 'person', 'injected_at' => $entry['injected_at'], 'after_step' => $step,
                ]];
            }
            $current = array_values($generation->toRequest()->messages());
            $record($current, $person);
            $generation->withMessages([...$current, ...array_column($person, 'message')]);

            return true;
        });
        foreach ($delivered as $entry) {
            event(new RunInputInjected($session->key(), $runId, $step, $run->parentRunId, $run->rootRunId(), $session->agent()));
        }
    }

    /**
     * Every offered tool checks the run's cancel flag immediately before it
     * runs (G-285). See {@see CancelGuardedTool} for why, and for the tools
     * it leaves as they are.
     *
     * @param  list<Tool>  $tools
     * @return list<Tool>
     */
    private function cancelGuarded(array $tools, RunContext $run, string $runId): array
    {
        $ledger = $run->ledger;

        return array_map(static fn (Tool $tool): Tool => CancelGuardedTool::guard($tool,
            static fn (): bool => $ledger->cancelRequested(), $runId), $tools);
    }

    /**
     * @param  list<Tool>  $tools
     *
     * @param-out bool $scoped
     *
     * @return list<Tool>
     */
    private function approvalScopedOffer(Session $session, array $tools, ?string $runId = null, ?bool &$scoped = null): array
    {
        $scope = $session->thread()->approvalToolScope();
        // Whether the offer is a parked step's stored one (G-391.4).
        $scoped = $scope !== null;
        if ($scope === null) {
            return $tools;
        }

        // Intersect AFTER resolving and authorizing the current mode, including
        // builtins. A changed mode or registry cannot expand the stored offer.
        $offered = array_values(array_filter($tools, static fn (Tool $tool): bool => in_array($tool->name(), $scope['names'], true)));
        if ($runId === null) {
            return $offered;
        }

        // A tool the resumed step asked a person about is gated for the run
        // that resolves it, whatever the mode now says: a step the runtime
        // parked on for a tool it gated then (a person-gated one, say) is
        // resolved by its approvals, never run ungated (A2).
        //
        // On a step with no trusted offer (round 18, A2) every tool needs a
        // person for the WHOLE resumed run, whatever the mode or the host
        // policy says: a tool the mode does not gate, denied by a person,
        // never becomes callable by the model without one.
        return array_map(function (Tool $tool) use ($session, $runId, $scope): Tool {
            if ($scope['trusted'] && (! in_array($tool->name(), $scope['requested'], true) || $tool->hasApprovalConfigured())) {
                return $tool;
            }
            if (! $tool->hasApprovalConfigured()) {
                // Neither the mode nor the tool asks: this run does.
                $this->asking[$runId] = [...($this->asking[$runId] ?? []), $tool->name() => true];
            }
            $gates = [];
            $gated = $this->gated($session, DelegatingTool::beneath($tool, GatedTool::class), $runId, $gates, person: ! $scope['trusted']);

            return self::gatesAsked([$gated], $gates)[0];
        }, $offered);
    }

    /**
     * Mark that the run read its history now (G-387 rounds 15 and 16): the
     * step it resolves, where the thread ended, and the hooks its model loop
     * and its ungated tools reach ({@see RunHooks}).
     */
    private function beginReading(Session $session, string $runId, RunContext $run): void
    {
        $thread = $session->thread();
        Session::rememberAnswering($session->key(), $thread->pausedStepPosition());
        $readAt = $thread->lastPosition();
        $this->detachHooks($runId);
        // A tool of this run may go pending (G-391.6 A) only while it reads.
        app(PendingTools::class)->attach($runId, $session);
        $this->readingRuns[$runId] = $run;
        $this->hooksOff[$runId] = RunHooks::attach($run, $runId,
            function (string $tool, array $arguments) use ($session, $runId): void {
                // Resolved BEFORE the window: only the record call runs in it.
                $thread = $session->thread();
                $id = self::recordInRun($session, $runId, static fn (): int => $thread->recordJournal($runId, $tool, $arguments));
                $this->journal[$runId] = [...($this->journal[$runId] ?? []), ['id' => (int) $id, 'key' => self::journalKey($tool, $arguments)]];
            },
            static fn (): bool => $session->thread()->parkedAfter($readAt, $runId),
            static fn () => $session->renewRunLease(),
            static fn (): ?array => $session->runLease());
    }

    /**
     * A subagent's run writes only while every run above it still holds its
     * session: its lease is checked with its parent's at each write
     * ({@see RunLeases::nest()}). Called once its lock is held.
     */
    private static function nestBeneathParent(Session $session, ?RunContext $context): void
    {
        $lease = $session->runLease();
        $parent = $context?->parentRunId === null ? null : RunHooks::leaseOf($context->parentRunId);
        if ($lease !== null && $parent !== null) {
            RunLeases::nest($lease, $parent);
        }
    }

    /**
     * Whether `$name` is in this session's offer now (G-493): what a step's
     * park write records for each of its calls.
     *
     * @internal Asked by the thread the session hands out, as it parks a step.
     */
    public function offersNow(Session $session, string $name): bool
    {
        return $this->offeredHere($session, $this->modes->forAgent($session->agent())->resolve($session->mode()), $name);
    }

    /**
     * Offered here at all: a tool the harness itself adds, or one the mode
     * lists (by name or under `*`) that a source actually supplies and the
     * authorizer allows (G-472, E2: a listed tool no source registers is NOT
     * offered, so its call gets its one outcome instead of going out
     * unanswered).
     */
    private function offeredHere(Session $session, AgentMode $mode, string $name): bool
    {
        return $this->harnessMayOffer($session, $mode, $name)
            || ((in_array($name, $mode->tools, true) || in_array('*', $mode->tools, true)) && $this->suppliedHere($session, $mode, $name));
    }

    /**
     * Whether `$name` is in this session's offer now: resolved read-only by
     * the offer's own resolver (precedence, provider scopes, a session-bound
     * factory built) and allowed by the authorizer. No source: not offered
     * (its call is answered "not offered" and never runs). A source that
     * FAILS is never read as "not offered": the failure propagates and the
     * run fails as it would building the offer, writing no answer.
     */
    private function suppliedHere(Session $session, AgentMode $mode, string $name): bool
    {
        $offered = function (Session $view) use ($name): bool {
            $entry = $this->tools->resolveOne($name, $view);

            return $entry !== null && $this->authorizer->allowed($view, [$name => $entry['tool']]) !== [];
        };

        // The session each kind of offer resolves against: a named agent's
        // read-only view ({@see self::ownedOffer()}), else the session itself
        // ({@see self::authorizedTools()}).
        return $session->agent() !== null ? $session->resolveReadOnly($mode->name, $offered) : $offered($session);
    }

    /**
     * Whether a tool the harness itself adds to an offer (a plan tool, a
     * subagent, the skill reader) could be offered under this mode: those
     * are never listed by the mode's tools, so they are never answered "not
     * offered" here; the resolution answers them.
     */
    private function harnessMayOffer(Session $session, AgentMode $mode, string $name): bool
    {
        return isset($mode->subagents[$name])
            || ($name === 'skill_read' && $mode->skills !== [])
            || (in_array($name, PlanMachine::TOOLS, true) && app(Plans::class)->enabledFor($session, $mode->name));
    }

    /** Detach the run's loop hooks, if it has any. */
    private function detachHooks(string $runId): void
    {
        $off = $this->hooksOff[$runId] ?? null;
        if ($off !== null) {
            $off();
        }
    }

    /**
     * This run's blank end_turn state (G-391.3): the mode's limit, lowered
     * (never raised) by what the session asked for, and the mode's text. A
     * run asking for more than its mode allows is refused here, before
     * anything is sent or recorded.
     *
     * @throws \InvalidArgumentException when the session asks for more than the mode allows
     */
    private function blankTurnsFor(Session $session, AgentMode $mode, string $runId, RunContext $run): BlankTurns
    {
        $limit = BlankTurns::limitFor($mode->blankContinuations, $session->blankContinuations());
        $blank = new BlankTurns($limit, $mode->continuationText, function (int $attempt, int $max) use ($session, $runId, $run): void {
            event(new RunContinued($session->key(), $runId, BlankTurns::REASON, $attempt, $max,
                $run->parentRunId, $run->rootRunId(), $session->agent()));
        });
        $this->blankTurns[$runId] = $blank;

        return $blank;
    }

    /**
     * An empty run's response reads `other`, never `stop` (G-391.3): a host
     * testing the legacy finish reason for a clean stop does not take a
     * blank answer for success.
     */
    private static function emptyText(TextResponse $response): TextResponse
    {
        return new TextResponse($response->steps, $response->text, FinishReason::Other, $response->toolCalls,
            $response->toolResults, $response->usage, $response->meta, $response->messages, $response->additionalContent,
            $response->raw);
    }

    /** The error a run ends with, with the calls it started named beside it. */
    private static function startedNamed(Throwable $failure, ?string $runId): Throwable
    {
        StartedToolCalls::note($failure, $runId === null ? null : RunningStep::startedCalls($runId));

        return $failure;
    }

    /** A run is over: what is kept of it by its id is dropped. */
    private function forgetRun(?string $runId): void
    {
        if ($runId === null) {
            return;
        }
        ToolRefusals::forget($runId);
        RunningStep::forget($runId);
        $this->endReading($runId);
    }

    /** The run ended: forget what its reading kept. */
    private function endReading(string $runId): void
    {
        unset($this->startEnds[$runId], $this->failed[$runId], $this->journal[$runId], $this->blankTurns[$runId], $this->asking[$runId], $this->declaredTo[$runId], $this->heldTexts[$runId]);
        app(Plans::class)->endWork($runId);
        $this->detachHooks($runId);
        unset($this->hooksOff[$runId]);
        app(PendingTools::class)->detach($runId);
        PendingTools::forgetRun($runId);
        unset($this->readingRuns[$runId]);
    }

    /**
     * The run's journal rows whose calls `$messages` store, each matched
     * once, by tool and canonical arguments: a call with its result, and one
     * stored without, which its step then says may have run.
     *
     * @param  list<Message>  $messages
     * @return list<array{id: int, key: string}>
     */
    private function journalAnswered(string $runId, array $messages): array
    {
        $open = $this->journal[$runId] ?? [];
        if ($open === []) {
            return [];
        }
        $keys = $answeredIds = [];
        foreach ($messages as $message) {
            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                $keys[] = self::journalKey($result->toolName, $result->args);
                $answeredIds[$result->toolCallId] = true;
            }
        }
        foreach ($messages as $message) {
            foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $call) {
                if (! isset($answeredIds[$call->id])) {
                    $keys[] = self::journalKey($call->name, $call->argumentsForResult());
                }
            }
        }
        $answered = [];
        foreach ($keys as $key) {
            foreach ($open as $i => $entry) {
                if ($entry['key'] === $key) {
                    $answered[] = $entry;
                    unset($open[$i]);

                    break;
                }
            }
        }

        return $answered;
    }

    /** @param array<array-key, mixed> $arguments */
    private static function journalKey(string $tool, array $arguments): string
    {
        return strlen($tool).':'.$tool.'|'.CanonicalJson::digest($arguments);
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
     * @template TGeneration of TextPending|StructuredPending
     *
     * @param  TGeneration  $generation
     * @return TGeneration
     */
    private function rememberingRunningCalls(TextPending|StructuredPending $generation, Session $session, StepSpend $spend, RunContext $run, string $runId): TextPending|StructuredPending
    {
        $earlier = [];
        $generation->withStepAdmission(static function (array $calls, TextRequest|StructuredRequest $request, StepContext $context) use ($generation, $session, $spend, $run, $runId, &$earlier): null {
            // Asked for each step: a fallback can have changed the provider.
            $byName = PairingFormat::byName($generation->providerKey());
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
    private function followingSteps(TextPending $generation, string $runId, string $prompt, array $attachments, ?RunContext $run): void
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
            $this->storeTurn($session, LeftOutContent::sendable($messages, $this->answeringProvider($session, $messages)), $runId, $tools);
        } catch (RunNotPermitted) {
            // A newer step waits on the session: the run keeps what it may
            // write there, and ends with its own error.
        } catch (Throwable $unrecorded) {
            report($unrecorded);
        }
        RunningStep::stored($runId, $messages);
    }

    /**
     * The provider these messages came from: the one a fallback answered
     * with, else the one the run sends to.
     *
     * @param  list<Message>  $messages
     */
    private function answeringProvider(Session $session, array $messages): string
    {
        foreach (array_reverse($messages) as $message) {
            $answered = $message instanceof AssistantMessage ? PortableHistory::answeredBy($message) : null;
            if ($answered !== null) {
                return $answered->provider;
            }
        }

        return Session::sendingTo($session->key()) ?? $session->provider() ?? $this->stringConfig('provider', $session);
    }

    /**
     * @param  iterable<Message>  $messages
     * @param  list<Tool>  $tools
     * @param  list<array{message: UserMessage, meta: array<string, mixed>}>  $person  a person's injected messages among them (G-391.4)
     */
    private function recordTurn(Session $session, iterable $messages, string $runId, array $tools, array $person = []): void
    {
        // Materialised once: the thread and the observers both read it.
        $messages = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        // Stored as returned (G-391.3): a placeholder this run sent for a
        // blank turn is recorded as that blank turn, never as its own row.
        $messages = ($this->blankTurns[$runId] ?? null)?->stored($messages) ?? $messages;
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
        $this->storeTurn($session, $received, $runId, $tools, $person);
    }

    /**
     * What stores the resolution of a streamed turn: each result it is given
     * alone, then what is left of the messages.
     *
     * @param  list<Message>  $history  what the run sent so far
     * @return Closure(list<Message>, ?ToolResultMessage=): void
     */
    private function resolutionOf(Session $session, array &$history, string $runId, ToolOffer $offer, bool &$recorded): Closure
    {
        $stored = [];

        return function (array $messages, ?ToolResultMessage $result = null) use ($session, &$history, $runId, $offer, &$recorded, &$stored): void {
            if ($result instanceof ToolResultMessage) {
                if (ToolResultRuns::withoutUnstored([$result]) !== []) {
                    $this->recordTurn($session, [$result], $runId, $offer->current());
                }
                $stored = [...$stored, ...$result->toolResults];

                return;
            }
            $new = $this->withoutHeldTexts($this->newOfResolution($messages, $history, $stored), $runId);
            if ($new !== []) {
                $this->recordTurn($session, $new, $runId, $offer->current());
                $recorded = true;
            }
            [$history, $stored] = [$messages, []];
        };
    }

    /**
     * What a resolution adds to what is stored. Core puts every result and
     * answer of the step into one message; those stored before are left out.
     *
     * @param  list<Message>  $messages  as core left them
     * @param  list<Message>  $history
     * @param  list<ToolResult>  $stored  results stored since the history was read
     * @return list<Message>
     */
    private function newOfResolution(array $messages, array $history, array $stored = []): array
    {
        return ResolvedApprovals::withoutStored($this->newMessageObjects($messages, $history), $stored, $history, array_map(PortableHistory::original(...), $messages));
    }

    /**
     * `$messages` of a resolution without what it says of a call that it holds
     * because a question about it, or one that cannot be read, is open. That
     * is stored with the next reply (see storeTurn()): when the request fails,
     * the call stays open and runs once the other question is answered. With a
     * new message the conversation goes on, and all of it is stored.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    private function withoutHeldTexts(array $messages, string $runId): array
    {
        if (array_filter($messages, static fn (Message $message): bool => ! $message instanceof ToolResultMessage) !== []) {
            return $messages;
        }
        $rest = $held = [];
        foreach ($messages as $message) {
            $kept = [];
            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                if (in_array($result->result, [UnclearQuestion::TEXT, UnclearQuestion::NAMES_NO_CALL], true) && ! RunningStep::startedCall($runId, $result->toolCallId)) {
                    $held[] = $result;
                } else {
                    $kept[] = $result;
                }
            }
            if ($message instanceof ToolResultMessage && ($kept !== [] || $message->toolApprovalResponses !== [])) {
                $rest[] = $kept === $message->toolResults ? $message : new ToolResultMessage($kept, $message->toolApprovalResponses);
            }
        }
        if ($held === []) {
            return $messages;
        }
        $this->heldTexts[$runId] = [...($this->heldTexts[$runId] ?? []), ...$held];

        return $rest;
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
        StepCallIds::assertReceivable($messages, $this->answeringProvider($session, $messages));
        // So is one reusing the call id of an earlier step's call.
        $session->thread()->refuseReusedCallIds($messages);

        return $messages;
    }

    /**
     * Store the messages of a run as its own rows, and what is known of them:
     * the count of a run that parks, the calls a runner start ended, the
     * journal rows their results replace, and which row is a person's.
     *
     * @param  list<Message>  $messages
     * @param  list<Tool>  $tools
     * @param  list<array{message: UserMessage, meta: array<string, mixed>}>  $person
     */
    private function storeTurn(Session $session, array $messages, string $runId, array $tools, array $person = []): void
    {
        $turn = $messages;
        if (isset($this->heldTexts[$runId]) && array_filter($messages, static fn (Message $message): bool => ! $message instanceof ToolResultMessage) !== []) {
            $messages = [new ToolResultMessage($this->heldTexts[$runId]), ...$messages];
            unset($this->heldTexts[$runId]);
        }
        $starts = $this->startEnds[$runId] ?? null;
        if ($starts !== null) {
            // Behind the task of the start, in the same write.
            $at = 0;
            foreach ($messages as $index => $message) {
                if ($message instanceof UserMessage) {
                    $at = $index + 1;

                    break;
                }
            }
            array_splice($messages, $at, 0, [$starts]);
        }
        // A NESTED PARK (G-387 round 17, item 3): a tool this run ran (an
        // ungated one inside the model step, or an approved one) parked a
        // newer step on the session, or the host did, after the run read it.
        // The run writes NOTHING that would replace that step: no prompt, no
        // step, no answer. Only the results its resolution gave the step it
        // resumed are kept (they answer that step, wherever they land, and
        // change nothing about which step is paused); an ungated call that
        // ran in the withheld step keeps its journal row, so it replays as
        // the call it was, answered interrupted. Then the run stops.
        $halted = RunHooks::halted($runId);
        if ($halted) {
            $kept = [];
            foreach ($messages as $message) {
                if (! $message instanceof ToolResultMessage) {
                    break;
                }
                $kept[] = $message;
            }
            $messages = Session::answering($session->key()) === null ? [] : $kept;
            if ($messages === []) {
                RunningStep::stored($runId, $turn);

                throw RunNotPermitted::parkedElsewhere();
            }
        }
        // A step with a call that went pending (G-391.6 A) is HELD, not
        // written: it is recorded, with its results, once every pending call
        // has settled. What came before it is recorded now.
        $messages = $this->holdPendingStep($session, $runId, $messages, $tools);
        if ($messages === []) {
            RunningStep::stored($runId, $turn);

            return;
        }
        $ended = array_values(array_filter($messages, fn (Message $message): bool => $message instanceof ToolResultMessage && isset($this->endedByStart[$message])));
        // Recorded as the run's own rows (DECISION B). The thread is resolved
        // BEFORE the window: the token is for the one record call below, and
        // nothing else may run inside it first (G-406).
        //
        // Every value the record needs is computed BEFORE the window opens
        // (round 16): a tool's name() and the container callbacks parkFacts()
        // resolves through are host code, and none of it may run while the
        // token is armed. The closure holds nothing but the record call.
        $thread = $session->thread();
        $names = $this->toolNames($tools);
        $facts = app(RunTrees::class)->parkFacts($runId);
        $endedRows = array_map(fn (ToolResultMessage $message): array => ['message' => $message, 'approvals' => $this->endedByStart[$message]], $ended);
        $removed = array_column($this->journalAnswered($runId, $messages), 'id');
        $context = ['answers' => Session::answering($session->key()), 'journal' => $removed, 'person' => $person, 'marks' => $this->blankTurns[$runId] ?? null, 'asking' => $this->asking[$runId] ?? [], 'plans' => app(Plans::class)->worksOn($runId), 'subagents' => $this->declaredTo[$runId] ?? null];
        self::recordInRun($session, $runId, static fn () => $thread->record($messages, $runId, $names, $facts, $endedRows), $context);
        RunningStep::stored($runId, $turn);
        unset($this->startEnds[$runId]);
        // The journal rows this write removed: their results are durable now.
        $this->journal[$runId] = array_values(array_filter($this->journal[$runId] ?? [],
            static fn (array $entry): bool => ! in_array($entry['id'], $removed, true)));
        // A runner start's task row is written: known in memory from here,
        // so nothing that settles the start needs a store read to keep it
        // (round 13), not even after a listener below throws.
        $this->startSettles->markRecorded($runId);
        // The calls a runner start ended are announced as denied only now
        // that the rows ending them are durable (G-387): a store failure on
        // that write announces nothing that was not recorded. One that may
        // have run was not denied.
        foreach ($ended as $message) {
            unset($this->endedByStart[$message]);
            foreach ($message->toolResults as $result) {
                if ($result->result !== Thread::INTERRUPTED_RESULT) {
                    $this->emitToolDecision(ToolDenied::class, $session, $runId, $this->declaredTool($session, $result->toolName),
                        $result->toolName, $result->args, 'policy');
                }
            }
        }
        // AFTER the durable record, so an observer can never lose a turn the
        // thread kept, and its failure (isolated in MemoryHooks) cannot undo one.
        app(MemoryHooks::class)->recorded($session, $runId, $messages);
        if ($halted) {
            throw RunNotPermitted::parkedElsewhere();
        }
    }

    /**
     * Hold the run's last step when a call of it went pending (G-391.6 A):
     * the step, with the results its other calls gave, goes into the
     * session's pending record instead of the thread, and is recorded once
     * every pending call has settled. What came before it is returned, to
     * be recorded now. Every live claim on the session's task list is held
     * for the same deadline.
     *
     * @param  list<Message>  $messages
     * @param  list<Tool>  $tools
     * @return list<Message>
     */
    private function holdPendingStep(Session $session, string $runId, array $messages, array $tools): array
    {
        $record = $session->pendingToolRecord();
        if ($record === null || ($record['run_id'] ?? null) !== $runId) {
            return $messages;
        }
        // The step is found by its MARKED results, never by position (review
        // round 2): a structured turn appends an answer row after them.
        $marked = [];
        $resultsAt = null;
        foreach ($messages as $index => $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }
            foreach ($message->toolResults as $result) {
                $nonce = PendingTools::markOf($result->result, $runId);
                if ($nonce !== null) {
                    $marked[$nonce] = $result->toolCallId;
                    $resultsAt = $index;
                }
            }
        }
        if ($resultsAt === null) {
            return $messages;
        }
        $at = null;
        for ($index = $resultsAt - 1; $index >= 0; $index--) {
            if ($messages[$index] instanceof AssistantMessage) {
                $at = $index;
                break;
            }
        }
        if ($at === null) {
            // A marked result with no call before it: never written as if real.
            throw new \LogicException('A pending tool result has no step to hold.');
        }
        $before = array_slice($messages, 0, $at);
        // A mark is never recorded as a tool's result: only the held step
        // carries one, and settling it replaces each (review round 2). Checked
        // before anything about the step is written or held (review round 3).
        foreach ($before as $message) {
            if ($message instanceof ToolResultMessage && PendingTools::anyMarked($message->toolResults)) {
                throw new \LogicException('A pending tool result outside its held step.');
            }
        }
        $step = array_slice($messages, $at, $resultsAt - $at + 1);
        foreach (array_slice($messages, $resultsAt + 1) as $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls === [] && $message->toolApprovalRequests === []) {
                // A structured turn's answer row: there is no answer yet, so
                // no row and no document (as for a parked step, G-405). The
                // step's text, if any, stays with its calls.
                $call = $step[0];
                if ($call instanceof AssistantMessage && $call->content === '' && $message->content !== '') {
                    $step[0] = new AssistantMessage($message->content, $call->toolCalls, $call->additionalContent, $call->toolApprovalRequests);
                }

                continue;
            }
            $step[] = $message;
        }
        // The journal rows of every call the step ran, the pending ones too:
        // removed when the held step is recorded, so each stays journaled
        // until its result is durable.
        $journal = array_column($this->journalAnswered($runId, $step), 'id');
        $this->journal[$runId] = array_values(array_filter($this->journal[$runId] ?? [],
            static fn (array $entry): bool => ! in_array($entry['id'], $journal, true)));
        $calls = [];
        $first = null;
        $until = null;
        foreach (is_array($record['calls'] ?? null) ? $record['calls'] : [] as $call) {
            if (! is_array($call) || ! is_string($call['id'] ?? null) || ! isset($marked[$call['id']])) {
                // A call that never reached the step started nothing the
                // model will be told about: its capability finds nothing.
                continue;
            }
            $call['tool_call_id'] = $marked[$call['id']];
            $call['status'] = 'pending';
            $calls[] = $call;
            $first ??= $marked[$call['id']];
            $deadline = is_int($call['deadline_at'] ?? null) ? $call['deadline_at'] : 0;
            $until = $until === null ? $deadline : max($until, $deadline);
        }
        $record['calls'] = $calls;
        $record['held'] = array_map(static fn (Message $message): array => [
            'type' => MessageMapper::typeOf($message), 'payload' => MessageMapper::toArray($message),
        ], $step);
        $record['journal'] = $journal;
        $record['tool_names'] = array_map(static fn (Tool $tool): string => $tool->name(), $tools);
        // What the record of this step needs (review F5), computed now, while
        // the run's tree membership and ledger are this run's: written with it.
        $record['parked'] = app(RunTrees::class)->parkFacts($runId);
        $record['asking'] = array_keys($this->asking[$runId] ?? []);
        $record['plans'] = app(Plans::class)->worksOn($runId);
        if ($step[0] instanceof AssistantMessage && $step[0]->toolApprovalRequests !== [] && isset($this->declaredTo[$runId])) {
            $record['asked_subagents'] = AskedSubagents::entries(Thread::requestedToolNames($step[0]), $this->declaredTo[$runId]);
        }
        $ended = [];
        foreach ($step as $index => $message) {
            if ($message instanceof ToolResultMessage && isset($this->endedByStart[$message])) {
                $ended[] = ['index' => $index, 'approvals' => $this->endedByStart[$message]];
            }
        }
        $record['ended'] = $ended;
        // Resumable unless proven otherwise at the run's end (review F1).
        $record['resume'] = null;
        $session->putPendingToolRecord($record);
        // Only claims this run can be held to account for (review F11): the
        // worker the host named as the run's actor. None without one. The
        // hold lasts until the LAST deadline of the step.
        $actor = ($this->readingRuns[$runId] ?? null)?->actor;
        if ($first !== null && $actor !== null && $actor !== '') {
            $session->runTasks()->holdClaimed($runId, $first, (int) $until, $actor);
        }

        return $before;
    }

    /**
     * The cost cap of a turn: the configured one, and for a turn resumed
     * after its pending tools settled, what its run had left of it. The
     * stored remainder only ever narrows the configured cap (review round
     * 2): a record edited in the store cannot lift it.
     *
     * @param  array{tool_names: list<string>, steps_left: int, cost_left: ?float, actor: ?string, plans: list<array{session: string, plan: string, step: string}>}|null  $resume
     */
    private function resumeCost(?array $resume): ?float
    {
        $cap = $this->floatConfig('max_cost_usd');
        $left = $resume['cost_left'] ?? null;
        if ($left === null) {
            return $cap;
        }

        return $cap === null ? $left : min($cap, $left);
    }

    /**
     * The calls run `$runId` waits on (G-391.6 A): never a hash or a capability.
     *
     * @return list<array{toolCallId: string, toolName: string, deadlineAt: int, handle: ?string}>
     */
    private function awaitedBy(Session $session, string $runId): array
    {
        $record = $session->pendingToolRecord();
        if ($record === null || ($record['run_id'] ?? null) !== $runId) {
            return [];
        }
        $awaited = [];
        foreach (PendingTools::view($record) as $call) {
            if ($call['status'] === 'pending' && $call['toolCallId'] !== null) {
                $awaited[] = ['toolCallId' => $call['toolCallId'], 'toolName' => $call['toolName'],
                    'deadlineAt' => $call['deadlineAt'], 'handle' => $call['handle']];
            }
        }

        return $awaited;
    }

    /** @param list<array{toolCallId: string, toolName: string, deadlineAt: int, handle: ?string}> $awaited */
    private function awaitingEvent(Session $session, string $runId, RunContext $run, array $awaited): RunAwaitingTool
    {
        return new RunAwaitingTool($session->key(), $runId, array_column($awaited, 'toolCallId'),
            min(array_column($awaited, 'deadlineAt')), $run->parentRunId, $run->rootRunId(), $session->agent());
    }

    /**
     * Whether, and with what, the turn may resume on its own once its tools
     * settle (review F1). Only a run whose whole context the runtime built
     * itself (a root run with no host context, no tree, no fallback
     * narrowing) is resumed: its tool offer and what its budget has left are
     * persisted, and the resumed run spends from that. Anything else is
     * settled and left for the host to resume with its own context.
     */
    private function noteResume(Session $session, string $runId, RunContext $run): void
    {
        $record = $session->pendingToolRecord();
        if ($record === null || ($record['run_id'] ?? null) !== $runId) {
            return;
        }
        $stored = $session->run();
        // The root of its own tree (or of none), never a member of another's.
        $tree = $stored['tree'] ?? 'none';
        $own = $run->rootRunId() === $runId && $run->parentRunId === null && $run->depth === 0 && $run->fallback === null
            && ($tree === 'none' || (is_array($tree) && ($tree['run'] ?? null) === $runId)) && ($stored['provisional'] ?? null) !== true;
        if ($own) {
            // The run row says so too (review round 3): a resume forged into
            // the record alone resumes nothing.
            $session->markResumable($runId);
        }
        // No actor is kept for the resume (G-489): the resumed turn runs as
        // whoever completed the call, never as the turn that went pending.
        $record['resume'] = $own ? [
            'steps_left' => max(0, $run->budget->maxSteps - $run->ledger->steps()),
            'cost_left' => $run->budget->maxCostUsd === null ? null
                : max(0.0, $run->budget->maxCostUsd - $run->ledger->costUsd() - $run->ledger->reservedCostUsd()),
        ] : null;
        $session->putPendingToolRecord($record);
    }

    /**
     * Under the session lock, before anything is written (G-391.6 A): calls
     * past their deadline settle as expired; a call still pending refuses the
     * request with `awaiting_tool`. A record left by a run that never held a
     * step (it died before) is dropped: no run holds the lock, so none is
     * starting one.
     */
    /**
     * A cancelled waiting run whose calls were settled but whose end was not
     * written (G-501): its settle was refused while another holder had the
     * cancel lock. Whoever next finds its settled, cancelled record (a
     * completion, an expiry, a request) ends it here, under the session lock,
     * and announces its one RunCancelled if it claims it. A run already
     * ended, or never cancelled, is left alone and announced by no one.
     *
     * @param  array<string, mixed>  $record
     */
    private function endCancelledWaiting(Session $session, array $record): void
    {
        $runId = $record['run_id'] ?? null;
        if (($record['cancelled'] ?? false) !== true || ! is_string($runId)) {
            return;
        }
        $claimed = $session->closeCancelledAwaiting($runId);
        if ($claimed === null) {
            return;
        }
        $tags = [];
        try {
            // The tags as the end left them, read before anything after it can fail.
            $run = $session->run();
            $tags = is_array($run) && ($run['id'] ?? null) === $runId ? $run : [];
            $session->afterCancelledAwaiting($runId);
        } finally {
            // The claim is taken: announced whatever the steps after the end throw.
            if ($claimed) {
                $tag = static fn (string $key): ?string => is_string($tags[$key] ?? null) ? $tags[$key] : null;
                event(new RunCancelled($session->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'), $session->agent(), $tag('turn_id')));
            }
        }
    }

    private function settleOrRefuse(Session $session): void
    {
        $record = $session->pendingToolRecord();
        if ($record === null) {
            return;
        }
        if (($record['held'] ?? []) === []) {
            $this->endCancelledWaiting($session, $record);
            $session->putPendingToolRecord(null);

            return;
        }
        [$record] = $this->dueCalls($session, $record);
        if (! self::allSettled($record)) {
            $session->putPendingToolRecord($record);

            throw RunNotPermitted::awaitingTool();
        }
        // Settled here, by the request that found it so: it continues the
        // conversation itself, so nothing resumes on its own.
        $this->settleHeld($session, $record);
    }

    /**
     * The run waiting on tools was cancelled (G-391.6 A, F3): under the
     * session lock, settle every pending call with the cancelled text,
     * record the step, return held tasks. Never resumes.
     *
     * @internal Called by {@see Session::cancel()}.
     */
    public function settleCancelledTools(Session $session, string $runId): void
    {
        $session->fencedLock(function (Session $session) use ($runId): void {
            $record = $session->pendingToolRecord();
            if ($record === null || ($record['run_id'] ?? null) !== $runId || ($record['held'] ?? []) === []) {
                return;
            }
            [$record] = $this->dueCalls($session, $record);
            if (self::allSettled($record)) {
                $this->settleHeld($session, $record);
            }
        }, ttlSeconds: $this->integerConfig('lock_ttl', 300, $session), waitSeconds: $this->integerConfig('lock_wait', 0, $session));
    }

    /**
     * Cancel the held tools of a run that ENDED while its step was held
     * (G-391.6 review round 4). Decided under the session lock, then the
     * cancel lock: a completion or a new turn that came first wins, and
     * nothing is written. Otherwise the calls are settled as cancelled in the
     * same lock, so RunCancelRequested(ended_holding) is always closed by
     * HeldToolsCancelled.
     *
     * @internal Called by {@see Session::cancel()}.
     */
    public function cancelHeldTools(Session $session, string $runId): CancelOutcome
    {
        return $session->fencedLock(function (Session $session) use ($runId): CancelOutcome {
            $tags = $session->cancelEndedHolding($runId);
            if ($tags === null) {
                return CancelOutcome::NotRunning;
            }
            event(new RunCancelRequested($session->key(), $runId, $tags['parent_run_id'], $tags['root_run_id'],
                $session->agent(), $tags['turn_id'], 'ended_holding'));
            $record = $session->pendingToolRecord();
            if ($record !== null && ($record['run_id'] ?? null) === $runId) {
                [$record] = $this->dueCalls($session, $record);
                if (self::allSettled($record)) {
                    $this->settleHeld($session, $record);
                }
            }

            return CancelOutcome::Ok;
        }, ttlSeconds: $this->integerConfig('lock_ttl', 300, $session), waitSeconds: $this->integerConfig('lock_wait', 0, $session));
    }

    /**
     * Complete a pending call with the capability its tool was given
     * (G-391.6 A). See {@see Session::completeTool()}.
     *
     * @internal Called by {@see Session::completeTool()}, which alone decides the actor (G-489).
     */
    public function completeTool(Session $session, #[\SensitiveParameter] string $capability, ToolOutput|string $output, ?string $actor = null): CompleteOutcome
    {
        $actor = self::completer($actor);
        // Shape first, before any read: anything else is unknown.
        if (! PendingTools::wellFormed($capability)) {
            return CompleteOutcome::Unknown;
        }
        $text = $output instanceof ToolOutput ? $output->result : $output;
        $resume = null;
        $outcome = $session->fencedLock(function (Session $session) use ($capability, $text, $actor, &$resume): CompleteOutcome {
            $record = $session->pendingToolRecord();
            if ($record === null) {
                return CompleteOutcome::Unknown;
            }
            if (($record['held'] ?? []) === []) {
                $this->endCancelledWaiting($session, $record);

                // A cancelled run's hashes stay until the next request
                // (review F3): its capabilities read as already used.
                return ($record['cancelled'] ?? false) === true && PendingTools::callFor($record, $capability) !== null
                    ? CompleteOutcome::AlreadyDone : CompleteOutcome::Unknown;
            }
            $index = PendingTools::callFor($record, $capability);
            if ($index === null) {
                return CompleteOutcome::Unknown;
            }
            /** @var array<string, mixed> $call */
            $call = $record['calls'][$index];
            $status = $call['status'] ?? null;
            if (in_array($status, ['done', 'expired', 'cancelled'], true)) {
                return CompleteOutcome::AlreadyDone;
            }
            // A cancelled run's calls end cancelled (G-391.6 A, F3): the
            // output a late completion brings is never recorded.
            [$record, $foundExpired] = $this->dueCalls($session, $record);
            if (($record['calls'][$index]['status'] ?? null) === 'cancelled') {
                $this->settleHeld($session, $record);

                return CompleteOutcome::AlreadyDone;
            }
            if ($status !== 'pending') {
                return CompleteOutcome::Unknown;
            }
            $expired = (is_int($call['deadline_at'] ?? null) ? $call['deadline_at'] : 0) <= app(PendingTools::class)->now();
            $call['status'] = $expired ? 'expired' : 'done';
            $call['output'] = $expired ? PendingTools::EXPIRED_TEXT : $text;
            // G-489: the completing call's actor, set here and only here.
            // A completion after the deadline completed nothing: its output
            // is dropped and the call expired, so it is the host's, and the
            // turn resumes as nobody (second delta review).
            $call['completed_by'] = $expired ? PendingTools::HOST_ACTOR : ($actor ?? PendingTools::HOST_ACTOR);
            $record['calls'][$index] = $call;
            [$record, $alsoExpired] = $this->dueCalls($session, $record);
            if (self::allSettled($record)) {
                // Another call this request found expired may have settled
                // last: then the turn is nobody's (third delta review).
                $resume = $this->settleHeld($session, $record, $expired || $foundExpired + $alsoExpired > 0 ? null : $actor);
            } else {
                $session->putPendingToolRecord($record);
            }

            return $expired ? CompleteOutcome::Expired : CompleteOutcome::Ok;
        }, ttlSeconds: $this->integerConfig('lock_ttl', 300, $session), waitSeconds: $this->integerConfig('lock_wait', 0, $session));
        if ($resume !== null) {
            $this->resumeAfterTools($session, $resume);
        }

        return $outcome;
    }

    /**
     * Settle every pending call past its deadline as expired (G-391.6 A).
     * The number settled; the turn resumes when that settles the last one.
     *
     * @internal Called by {@see Session::expirePendingTools()}, which alone decides the actor (G-489).
     */
    public function expirePendingTools(Session $session, ?string $actor = null): int
    {
        $actor = self::completer($actor);
        $resume = null;
        $count = $session->fencedLock(function (Session $session) use ($actor, &$resume): int {
            $record = $session->pendingToolRecord();
            if ($record === null) {
                return 0;
            }
            if (($record['held'] ?? []) === []) {
                $this->endCancelledWaiting($session, $record);

                return 0;
            }
            [$record, $expired] = $this->dueCalls($session, $record, $actor ?? PendingTools::HOST_ACTOR);
            if ($expired === 0) {
                return 0;
            }
            if (self::allSettled($record)) {
                $resume = $this->settleHeld($session, $record, $actor);
            } else {
                $session->putPendingToolRecord($record);
            }

            return $expired;
        }, ttlSeconds: $this->integerConfig('lock_ttl', 300, $session), waitSeconds: $this->integerConfig('lock_wait', 0, $session));
        if ($resume !== null) {
            $this->resumeAfterTools($session, $resume);
        }

        return $count;
    }

    /**
     * Settle what is due: every pending call of a cancelled run as
     * cancelled, otherwise every pending call past its deadline as expired.
     * The record, and how many it settled. Each call it settles is
     * attributed (G-489) to `$expirer` when it expires on an explicit expiry
     * call, and otherwise (a cancel, expiry found by a request) to the host.
     *
     * @param  array<string, mixed>  $record
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function dueCalls(Session $session, array $record, string $expirer = PendingTools::HOST_ACTOR): array
    {
        $now = app(PendingTools::class)->now();
        $runId = is_string($record['run_id'] ?? null) ? $record['run_id'] : '';
        // The run, or only its held tools (an ended run's, G-391.6), was cancelled.
        $cancelled = $runId !== '' && ($session->cancelRequestedFor($runId) || $session->heldCancelRequestedFor($runId));
        $expired = 0;
        $calls = is_array($record['calls'] ?? null) ? $record['calls'] : [];
        foreach ($calls as $index => $call) {
            if (! is_array($call) || ($call['status'] ?? null) !== 'pending') {
                continue;
            }
            if ($cancelled) {
                $call['status'] = 'cancelled';
                $call['output'] = PendingTools::CANCELLED_TEXT;
                $call['completed_by'] = PendingTools::HOST_ACTOR;
            } elseif ((is_int($call['deadline_at'] ?? null) ? $call['deadline_at'] : 0) <= $now) {
                $call['status'] = 'expired';
                $call['output'] = PendingTools::EXPIRED_TEXT;
                $call['completed_by'] = $expirer;
            } else {
                continue;
            }
            $calls[$index] = $call;
            $expired++;
        }
        $record['calls'] = $calls;

        return [$record, $expired];
    }

    /**
     * The actor a completing call named (G-489): a non-empty string, or none.
     * The reserved host value names nobody: it is what "none" is recorded as.
     */
    private static function completer(?string $actor): ?string
    {
        return $actor !== null && $actor !== '' && $actor !== PendingTools::HOST_ACTOR ? $actor : null;
    }

    /** @param array<string, mixed> $record */
    private static function allSettled(array $record): bool
    {
        foreach (is_array($record['calls'] ?? null) ? $record['calls'] : [] as $call) {
            if (! is_array($call) || ! in_array($call['status'] ?? null, ['done', 'expired', 'cancelled'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Record the held step with each pending call's settled result,
     * attributed to the run that went pending; return the held tasks to
     * their workers; remove the record. Whether the turn should resume on
     * its own: not when the step also asked for approval (the session now
     * waits on that, as usual), nor when the run was cancelled, nor for a
     * child run (its parent decides). It resumes as `$completer`, the actor
     * of the call that settled the last one (G-489), or as none.
     *
     * Fires {@see PendingToolSettled} once per held call, naming who completed
     * it: the attribution the harness stamped when the call settled, and the
     * host for anything else.
     *
     * @param  array<string, mixed>  $record
     * @return array{tool_names: list<string>, steps_left: int, cost_left: ?float, actor: ?string, plans: list<array{session: string, plan: string, step: string}>}|null what the turn resumes with; null: it does not
     */
    private function settleHeld(Session $session, array $record, ?string $completer = null): ?array
    {
        $runId = is_string($record['run_id'] ?? null) ? $record['run_id'] : '';
        $outputs = [];
        foreach (is_array($record['calls'] ?? null) ? $record['calls'] : [] as $call) {
            if (is_array($call) && is_string($call['id'] ?? null)) {
                $outputs[PendingTools::MARKER.$call['id']] = is_string($call['output'] ?? null) ? $call['output'] : PendingTools::EXPIRED_TEXT;
            }
        }
        $messages = [];
        $approvals = false;
        foreach (is_array($record['held'] ?? null) ? $record['held'] : [] as $row) {
            if (! is_array($row) || ! is_string($row['type'] ?? null) || ! is_array($row['payload'] ?? null)) {
                continue;
            }
            /** @var array<string, mixed> $payload */
            $payload = $row['payload'];
            $message = MessageMapper::fromArray($row['type'], $payload);
            if ($message instanceof AssistantMessage && $message->toolApprovalRequests !== []) {
                $approvals = true;
            }
            if ($message instanceof ToolResultMessage) {
                $message = new ToolResultMessage(array_map(static fn (ToolResult $result): ToolResult => is_string($result->result) && isset($outputs[$result->result])
                    ? new ToolResult($result->toolCallId, $result->toolName, $result->args, $outputs[$result->result], $result->toolCallResultId)
                    : $result, $message->toolResults), $message->toolApprovalResponses);
            }
            $messages[] = $message;
        }
        $names = array_values(array_filter(is_array($record['tool_names'] ?? null) ? $record['tool_names'] : [], 'is_string'));
        $journal = array_values(array_filter(is_array($record['journal'] ?? null) ? $record['journal'] : [], 'is_int'));
        $parked = is_array($record['parked'] ?? null) && is_int($record['parked']['harness_steps_used'] ?? null) && is_int($record['parked']['harness_steps_left'] ?? null)
            ? ['harness_steps_used' => $record['parked']['harness_steps_used'], 'harness_steps_left' => $record['parked']['harness_steps_left']] : null;
        $endedRows = [];
        foreach (is_array($record['ended'] ?? null) ? $record['ended'] : [] as $row) {
            $at = is_array($row) && is_int($row['index'] ?? null) ? $row['index'] : null;
            if ($at !== null && isset($messages[$at]) && is_array($row['approvals'] ?? null)) {
                $endedRows[] = ['message' => $messages[$at], 'approvals' => array_values(array_filter($row['approvals'], 'is_string'))];
            }
        }
        $thread = $session->thread();
        if ($messages !== []) {
            self::recordInRun($session, $runId, static fn () => $thread->record($messages, $runId, $names, $parked, $endedRows),
                ['answers' => null, 'journal' => $journal, 'asking' => array_fill_keys(array_filter(is_array($record['asking'] ?? null) ? $record['asking'] : [], 'is_string'), true), 'plans' => $record['plans'] ?? null,
                    ...(array_key_exists('asked_subagents', $record) ? ['asked_subagents' => $record['asked_subagents']] : [])]);
        }
        $session->runTasks()->releaseHeld($runId);
        $heldCancelled = $session->heldCancelRequestedFor($runId);
        $cancelled = $session->cancelRequestedFor($runId) || $heldCancelled;
        // Cancelled: only the hashes stay, so a late completion reads
        // already_done; the next request drops them (review F3).
        $session->putPendingToolRecord($cancelled ? ['run_id' => $runId, 'held' => [], 'cancelled' => true,
            'calls' => array_values(array_map(static fn (mixed $call): array => ['id' => is_array($call) ? ($call['id'] ?? null) : null,
                'hash' => is_array($call) ? ($call['hash'] ?? null) : null, 'status' => 'cancelled'],
                is_array($record['calls'] ?? null) ? $record['calls'] : []))] : null);
        $resume = is_array($record['resume'] ?? null) ? $record['resume'] : null;
        app(MemoryHooks::class)->recorded($session, $runId, $messages);
        $run = $session->run();
        $tag = static fn (string $key): ?string => is_string($run[$key] ?? null) ? $run[$key] : null;
        $settled = [];
        foreach (is_array($record['calls'] ?? null) ? $record['calls'] : [] as $call) {
            if (! is_array($call) || ! in_array($call['status'] ?? null, ['done', 'expired', 'cancelled'], true)) {
                continue;
            }
            $by = $call['completed_by'] ?? null;
            $settled[] = new PendingToolSettled($session->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'), $session->agent(), $tag('turn_id'),
                is_string($call['tool_call_id'] ?? null) ? $call['tool_call_id'] : null,
                is_string($call['tool_name'] ?? null) ? $call['tool_name'] : '',
                $call['status'], is_string($by) && $by !== '' ? $by : PendingTools::HOST_ACTOR);
        }
        // Announced once every durable decision is made (second delta
        // review): a listener that throws can no longer leave a cancelled run
        // waiting. It still costs the turn its own resume; the host resumes.
        $announce = static function () use ($settled): void {
            foreach ($settled as $event) {
                event($event);
            }
        };
        if ($heldCancelled) {
            // The pair RunCancelRequested(ended_holding) opened closes here,
            // once the calls are settled; the run's own end was announced.
            // Closed whatever the settled listeners do: HeldToolsCancelled fires in the finally.
            try {
                $announce();
            } finally {
                event(new HeldToolsCancelled($session->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'), $session->agent(), $tag('turn_id'),
                    array_values(array_filter(array_map(static fn (mixed $call): mixed => is_array($call) && ($call['status'] ?? null) === 'cancelled' ? ($call['tool_call_id'] ?? null) : null,
                        is_array($record['calls'] ?? null) ? $record['calls'] : []), 'is_string'))));
            }

            return null;
        }
        // The STORED status: run() already reports a requested cancel as
        // cancelled, so it never reads awaiting_tool here (G-489 review).
        if ($session->runStatus($runId) === 'awaiting_tool' && $session->cancelRequestedFor($runId)) {
            // A run cancelled while it waited ends cancelled, and never
            // resumes. A cancel of its run tree announced nothing for it, so
            // its end is announced here, once (G-501): the claim is taken
            // with the status change, under the cancel lock.
            // The calls are settled and recorded whatever happens to the end:
            // their events fire even when the end is refused (another holder
            // has the cancel lock; the next settle ends and announces it), and
            // RunCancelled fires, last, whenever this settle took the claim.
            $claimed = null;
            try {
                $claimed = $session->closeCancelledAwaiting($runId);
                if ($claimed !== null) {
                    $session->afterCancelledAwaiting($runId);
                }
            } finally {
                try {
                    $announce();
                } finally {
                    if ($claimed === true) {
                        event(new RunCancelled($session->key(), $runId, $tag('parent_run_id'), $tag('root_run_id'), $session->agent(), $tag('turn_id')));
                    }
                }
            }

            return null;
        }
        $announce();
        if ($approvals || $resume === null || ($run['id'] ?? null) !== $runId || ($run['status'] ?? null) !== 'awaiting_tool'
            || ($run['parent_run_id'] ?? null) !== null || ($run['resumable'] ?? null) !== true) {
            return null;
        }
        $steps = is_int($resume['steps_left'] ?? null) ? $resume['steps_left'] : 0;
        $cost = $resume['cost_left'] ?? null;
        $cost = is_int($cost) || is_float($cost) ? (float) $cost : null;
        // Nothing left to spend: settled, and left for the host.
        if ($steps < 1 || ($cost !== null && $cost <= 0.0)) {
            return null;
        }

        return ['tool_names' => $names, 'steps_left' => $steps, 'cost_left' => $cost, 'actor' => $completer, 'plans' => Thread::planSteps($record['plans'] ?? null)];
    }

    /**
     * The turn continues as a new run, outside the completion's lock, with
     * the run's own tool offer and what its budget had left (review F1).
     *
     * @param  array{tool_names: list<string>, steps_left: int, cost_left: ?float, actor: ?string, plans: list<array{session: string, plan: string, step: string}>}  $resume
     */
    private function resumeAfterTools(Session $session, array $resume): void
    {
        $runId = null;
        $continued = app(Plans::class)->continuing($session, $resume['plans']);
        try {
            $this->sendLocked($session, '', $resume['tool_names'], null, [], $runId, resumeBudget: $resume, actor: $resume['actor']);
        } catch (Throwable $failure) {
            // The completion is durable either way; the run's own events
            // say how the resume ended. Only the class is reported.
            report(new RuntimeException('A turn could not resume after its tools completed: '.ClassLabel::of($failure).'.'));
        } finally {
            $continued();
            $this->forgetRun($runId);
        }
    }

    /**
     * Whether a step this turn parked on is still the session's paused step
     * (decision 8 as amended, round-17 review TS F1): a decision recorded
     * while the turn stopped leaves it paused, its call waiting for the next
     * resume, so the turn is not "replaced".
     */
    private static function stillPaused(Session $session, string $runId, TextResponse $response): bool
    {
        if ($session->thread()->pausedStepRunId() !== $runId) {
            return false;
        }
        $asked = [];
        foreach ($response->steps as $step) {
            foreach ($step->toolApprovalRequests as $request) {
                $asked[] = $request->approvalId;
            }
        }

        return array_intersect($asked, $session->thread()->pausedApprovalIds()) !== [];
    }

    /**
     * The approval ids still pending for a parked turn, read after its end
     * events: only while the paused step is the one this run wrote (round
     * 18, A6). A later step that reuses an approval id is not the turn's
     * step, so the turn lists nothing of it.
     *
     * @return list<string>
     */
    private static function stillPendingOwn(Session $session, string $runId): array
    {
        $thread = $session->thread();

        return $thread->pausedStepRunId() === $runId ? $thread->pendingApprovalIds() : [];
    }

    /**
     * Why a parked turn no longer waits on what it asked for (G-387 round
     * 17, decision 8): another step waits, or nothing does. "replaced" only
     * when NOTHING is left for a resume (round 18, F2 / A15): no approval
     * pending, and no paused step whose approvals were decided but not yet
     * acted on (an approved call awaiting its run, a denial awaiting its
     * record). A newer step decided meanwhile is still a step a resume acts
     * on, so the turn is parked elsewhere.
     *
     * @param  list<string>  $stillPending  the session's pending approval ids now
     */
    private static function stoppedBecause(Session $session, array $stillPending): string
    {
        $thread = $session->thread();

        return $stillPending === [] && $thread->pausedApprovalIds() === [] && $thread->approvedIdsAwaitingRun() === []
            ? 'replaced' : 'parked_elsewhere';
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
            $ceiling = $this->stepCeilingConfig($session);

            return $ceiling === null ? $requested : min($requested, $ceiling);
        }
        $requested = $session->maxSteps();

        if ($requested === null) {
            return $mode->maxSteps;
        }

        $ceiling = $this->stepCeilingConfig(null);

        return $ceiling === null ? $requested : min($requested, $ceiling);
    }

    /**
     * `max_steps_ceiling` as a count: unset is no ceiling. One that is no
     * usable number is refused, as every other limit is.
     */
    private function stepCeilingConfig(?Session $session): ?int
    {
        $steps = RunBudget::steps($session === null ? ($this->config['max_steps_ceiling'] ?? null) : $this->agentValue($session, 'max_steps_ceiling'));

        // Not past what every reader of a stored count takes as a number.
        return $steps === null ? null : min($steps, 9007199254740991);
    }

    /**
     * Reads every configured limit this turn is held to, before there is a
     * run: one that is no usable number is refused with nothing begun.
     */
    private function assertUsableLimits(Session $session, AgentMode $mode, ?RunContext $context): void
    {
        if ($context === null) {
            $this->ceilingFor($session, $mode);
            $this->floatConfig('max_cost_usd');
            $this->nullableIntConfig('max_seconds');
        }
        if ($context === null || $session->agent() !== null) {
            $this->nullableIntConfig('max_output_tokens_per_call', $session);
        }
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
            $tools[$subagent->name] = $runner->tool($subagent, $session, $run, $runId, $mode);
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
     * @param  bool  $delivered  whether this run stored the turn so far behind a person's message
     * @return list<Message>
     */
    private function newMessages(TextResponse $response, array $history, bool $delivered): array
    {
        $new = $this->newMessageObjects($response->messages->values()->all(), $history);
        // A person's message stores the turn so far. When the turn then ends
        // with an error, the step before that message comes back in new
        // objects: it is stored already. In any other turn a reply that
        // equals the one before it is a reply of its own.
        $steps = $delivered ? array_filter($history, static fn (Message $message): bool => $message instanceof AssistantMessage) : [];
        $last = $steps === [] ? null : $steps[array_key_last($steps)];
        if ($last !== null && $new !== [] && $new[0] instanceof AssistantMessage
            && StoredStepCheck::canonical(MessageMapper::toArray($new[0])) === StoredStepCheck::canonical(MessageMapper::toArray($last)) && ! $response->messages->contains(static fn (Message $message): bool => PortableHistory::original($message) === $last)) {
            array_shift($new);
            if ($new !== [] && $new[0] instanceof ToolResultMessage) {
                array_shift($new);
            }
        }

        return $new;
    }

    /** @param list<Message> $messages
     * @param  list<Message>  $history
     * @return list<Message>
     */
    private function newMessageObjects(array $messages, array $history): array
    {
        // A copy made for the provider a step was sent to stands for its own
        // stored message (see PortableHistory).
        $messages = array_map(PortableHistory::original(...), $messages);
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
                if ($message instanceof AssistantMessage && count($step->toolCalls) === count($message->toolCalls)
                    && $message == $step->withToolCalls(array_map(static fn (ToolCall $call, ToolCall $now): ToolCall => $call == $now ? $call : $call->withoutMalformedArguments(), $step->toolCalls, $message->toolCalls))) {
                    // One copy for each step: a second one came from the provider.
                    unset($copied[$at]);

                    return true;
                }
            }

            return false;
        };

        // Where a format pairs a result by its place, core sends the results
        // of a step in the order of its calls, in a message of its own. The
        // results and answers in it are still those of the history.
        $held = [];
        foreach ($history as $message) {
            foreach ($message instanceof ToolResultMessage ? [...$message->toolResults, ...$message->toolApprovalResponses] : [] as $entry) {
                $held[spl_object_id($entry)] = true;
            }
        }
        $isReordered = static fn (Message $message): bool => $message instanceof ToolResultMessage && $message->toolResults !== []
            && array_filter([...$message->toolResults, ...$message->toolApprovalResponses], static fn (ToolResult|ToolApprovalResponse $entry): bool => ! isset($held[spl_object_id($entry)])) === [];

        return array_values(array_filter(
            $messages,
            static fn (Message $message): bool => ! isset($sent[spl_object_id($message)]) && ! $isCopy($message) && ! $isReordered($message),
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

    /**
     * A cost limit from config (G-387): absent or null is no limit; present,
     * it is a finite non-negative number, or the configuration is refused.
     */
    private function floatConfig(string $key): ?float
    {
        return RunBudget::usd($this->config[$key] ?? null);
    }

    /**
     * A count limit from config (G-387): absent or null is no limit; present,
     * it is a whole non-negative number, or the configuration is refused.
     */
    private function nullableIntConfig(string $key, ?Session $session = null): ?int
    {
        $value = $session === null ? ($this->config[$key] ?? null) : $this->agentValue($session, $key);

        return $key === 'max_seconds' ? RunBudget::seconds($value) : RunBudget::outputTokens($value);
    }

    private function stringConfig(string $key, ?Session $session = null): string
    {
        $value = $session === null ? ($this->config[$key] ?? null) : $this->agentValue($session, $key);
        if (! is_string($value) || $value === '') {
            throw new RuntimeException(sprintf('Harness runtime [%s] is not configured.', $key));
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
     * The facts a run's own allowance is computed from (G-387), before its
     * tree and plan grants, and whether the turn resumes a parked run. Read
     * once, when the run begins; see {@see RunBudgets::allowance()}.
     *
     *  - `used`: what the parked run this turn resumes wrote it had used, on
     *    the row it parked on, children included, for ANY turn that resumes
     *    one except a runner start (no context, metadata or host); 0 for a
     *    new message, which starts a new run. Never less than the run's own transcript rows show it took: a row
     *    forged lower gains nothing. A value this runtime could not have
     *    written fails closed, with nothing left, and so does a count absent
     *    beside a saved ceiling (the two are written together). A row with
     *    neither, from an earlier release, is counted from the transcript.
     *  - `saved_ceiling`: the ceiling the runner saved with a child, for any
     *    turn the runner did not start.
     *  - `context_left`: what the runner's or the host's context has left.
     *  - `steps_ceiling`: `max_steps_ceiling` for a named agent's session, and
     *    for a workflow node the session's own ceiling too: on the run's whole
     *    count, so a node resumed after an approval continues it.
     *
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private function ownFacts(Session $session, AgentMode $mode, ?RunContext $context, string $prompt): array
    {
        $kind = app(RunTrees::class)->contextKind($context);
        $cap = $session->agent() === null ? null : $this->stepCeilingConfig($session);
        if ($context !== null && $context->workflowNode) {
            $own = $this->ceilingFor($session, $mode);
            $cap = $cap === null ? $own : min($cap, $own);
        }
        $state = 'none';
        $used = 0;
        $savedCeiling = $kind === 'runner' ? null : $session->childStepCeiling();
        // A linked child with no saved ceiling (an earlier release's, or one
        // whose ceiling is gone) fails CLOSED: it acts on its decisions with
        // no model step. Only a session that never was a child uses its mode.
        if ($kind !== 'runner' && $savedCeiling === null && $session->isLinkedChild()) {
            $savedCeiling = 0;
        }
        // Only a turn that resumes a parked run continues its count. A new
        // message starts a new run, held to the saved ceiling afresh; what a
        // child spends across runs is bounded by its run tree's record.
        if ($kind !== 'runner' && $prompt === '') {
            [$state, $written] = $session->thread()->pausedStepsUsed();
            // Written together with the saved ceiling: absent beside one, the
            // row is not this runtime's, and it fails closed.
            if ($state === 'absent' && $savedCeiling !== null) {
                $state = 'invalid';
            }
            // Nothing waits on an approval: a turn that goes on without a
            // message still counts the steps of the turn it continues.
            $recount = $state === 'none' ? ($context === null ? $session->thread()->turnSteps() : 0) : ($session->thread()->approvalRunSteps() ?? 0);
            $used = match ($state) {
                'valid' => max((int) $written, $recount),
                'absent', 'none' => $recount,
                default => 0,
            };
        }
        $facts = [
            'context' => $kind,
            'mode_steps' => $this->ceilingFor($session, $mode),
            'saved_ceiling' => $savedCeiling,
            'context_left' => $context === null ? null : max(0, $context->budget->maxSteps - $context->ledger->steps()),
            'steps_ceiling' => $cap,
            'used' => $used,
            'tree_left' => null,
            'plan_left' => null,
            'took' => 0,
        ];
        if ($state === 'invalid') {
            // FAIL CLOSED: the run has used its whole ceiling.
            $ceiling = $this->allowanceOf($facts)['ceiling'];
            $facts['saved_ceiling'] = $ceiling;
            $facts['used'] = $ceiling;
        }

        return [$facts, $prompt === '' && $state !== 'none'];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{ceiling: int, used: int, own_left: int, tree_left: ?int, plan_left: ?int, allowance: int, acts_without_step: bool, used_at_park: int, left_at_park: int}
     */
    private function allowanceOf(array $facts): array
    {
        $result = RunBudgets::allowance($facts);
        if (! isset($result['allowance'])) {
            throw new \LogicException('A run began with no step allowance.');
        }

        return $result['allowance'];
    }

    /**
     * The run, narrowed to what a shared plan budget holds for it when the
     * turn is one of the plan's own (G-366); unchanged otherwise. Any failure
     * after the run began closes the run first: a refusal as every other
     * budget refusal does, and a store or lock error as a failed run.
     *
     * Then the run's step allowance (G-387), computed ONCE from its own facts
     * and the tree's and the plan's grants, each asked for no more than the
     * run itself has left in one locked write, recorded beside the run's
     * membership, and the run narrowed to it: every consumer reads that.
     *
     * @param  array{tree: array{session: string, run: string}|'host'|'none', spends: ?string, depth: int, route: string}  $membership
     * @param  array<string, mixed>  $facts
     * @param  ?int  $readBase  a runner start's ledger count as the start gate read it (G-387)
     * @param  ?string  $started  the delegation a runner start's commit opened (G-387)
     */
    private function planRun(Session $session, string $runId, RunContext $run, ?RunContext $context, string $prompt, array $membership, bool $begun, array $facts, ?int $readBase = null, ?string $started = null): RunContext
    {
        try {
            $trees = app(RunTrees::class);
            $plans = app(Plans::class);
            $plans->beginWork($session, $runId, $prompt, $run->parentRunId, $started !== null);
            // A child's ceiling is its delegation's lifetime budget: the steps
            // it used since the runner last started it, live holds of other
            // runs included, are claimed from in ONE locked write, and this
            // run holds what it may take until it ends.
            $durable = $trees->claimDelegation($session, $runId, $run->ledger, function (int $durable) use ($facts): int {
                return $this->allowanceOf([...$facts, 'used' => max((int) $facts['used'], $durable)])['own_left'];
            }, $started);
            if ($durable === -1) {
                // The count is gone or is not this delegation's: FAIL CLOSED.
                $facts['saved_ceiling'] = $facts['used'] = $this->allowanceOf($facts)['ceiling'];
            } elseif ($durable !== null) {
                $facts['used'] = max((int) $facts['used'], $durable);
            }
            $own = $this->allowanceOf($facts)['own_left'];
            // A root run opens a tree; any turn on a child session the runner
            // did not start continues the run tree it was started in, a host
            // context narrowed to what that tree has left. Read from the
            // membership the run began with.
            $run = $trees->rootRun($session, $runId, $run, $membership, $own);
            $facts['tree_left'] = $trees->treeGrant($runId);
            $run = $plans->planTurn($session, $runId, $run, $context, $prompt, min($own, $facts['tree_left'] ?? $own));
            $facts['plan_left'] = $plans->planGrant($runId);

            $allowance = $this->allowanceOf($facts);
            // A runner start is narrowed from the count the gate read, so a
            // step the context took since counts against it (G-387).
            $base = $readBase ?? $run->ledger->steps();
            $budget = $run->budget;
            // The same context when the allowance is already its limit: a
            // host's own context stays the object it handed in.
            $run = $budget->maxSteps === $base + $allowance['allowance'] ? $run : $run->withBudget(new RunBudget(
                maxSteps: $base + $allowance['allowance'],
                maxCostUsd: $budget->maxCostUsd,
                maxSeconds: $budget->maxSeconds,
                maxOutputTokensPerCall: $budget->maxOutputTokensPerCall,
                maxToolCalls: $budget->maxToolCalls,
            ));
            $trees->recordAllowance($runId, $run, $allowance, $base);

            return $run;
        } catch (Throwable $failure) {
            if ($failure instanceof SessionLockLost && $failure->isWriteRejected()) {
                // The lease is lost: the session is another worker's, so this
                // run settles nothing. What it holds of the run tree is
                // charged in full once it expires.
                app(RunTrees::class)->lost($session, $runId);

                throw $failure;
            }
            if (! $begun) {
                // No run state to close, so nothing else settles what the
                // run tree holds for this run: return it now rather than let
                // it be charged in full when it expires.
                app(RunTrees::class)->finished($session, $runId);

                throw $failure;
            }
            $refused = $failure instanceof RunNotPermitted || $failure instanceof PlanRefused;
            $this->settleStart($runId);
            if ($failure instanceof RunNotPermitted && $failure->code() === 'run_cancelled') {
                // A turn that would continue a cancelled run tree (G-285):
                // begun, so it is recorded, and closed cancelled with its
                // RunCancelled, as every cancelled run is.
                $this->endRun($session, $runId, $run, 'cancelled');

                throw $failure;
            }
            // Before any step of this run: a step deadline refusal here is another run's.
            $session->failRun($runId, $refused && StepDeadline::builtFor($failure, null) === null ? 'budget' : ClassLabel::of($failure), self::deadlineFailure($failure, null));
            if (! $refused) {
                event(new RunFailed(
                    sessionKey: $session->key(),
                    runId: $runId,
                    exception: ClassLabel::of($failure),
                    parentRunId: $run->parentRunId,
                    rootRunId: $run->rootRunId(),
                    harnessAgent: $session->agent(),
                ));
            }

            throw $failure;
        }
    }

    /**
     * A root with no context opens a ledger of its own: it starts at what the
     * parked run it resumes had used, so the run's count (and the reason it
     * stops on) continues that run's. A resume with no context also records
     * that a person did not approve any call nobody answered, as for a
     * denial: the resume refuses it.
     *
     * @param  array<string, mixed>  $facts
     */
    private function continuePausedSteps(Session $session, string $prompt, ?RunContext $context, RunContext $run, string $runId, array $facts, bool $paused): void
    {
        if ($context !== null) {
            return;
        }
        $run->ledger->recordSteps((int) $facts['used']);
        if ($paused) {
            foreach ($session->thread()->unansweredApprovals() as $call) {
                $this->emitToolDecision(ToolDenied::class, $session, $runId, $this->declaredTool($session, $call['name']), $call['name'], $call['arguments'], 'person');
            }
        }
    }

    /**
     * The host tool policy in force (G-326).
     *
     * The policy set with {@see self::setToolPolicy()} for the current request
     * or queued job; otherwise the deployment's, configured by
     * `prism-harness.agent.tool_policy` (the shared JSON shape);
     * `ToolPolicy::none()` when neither is set. Validated against the
     * registered tools when first read.
     */
    public function toolPolicy(): ToolPolicy
    {
        $slot = $this->policySlot();

        return $slot->policy ??= $this->admitPolicy(isset($this->config['tool_policy'])
            ? ToolPolicy::fromArray($this->config['tool_policy'])
            : ToolPolicy::none());
    }

    /**
     * Replace the host tool policy for THIS request or queued job (G-326).
     * Never reachable from a tool.
     *
     * The runtime is a singleton, so the policy is NOT kept on it: it lives in
     * a scoped container slot, which Laravel empties when Octane starts the
     * next request and when a queue worker starts the next job. A policy set
     * for one tenant's request therefore never applies to a session a later
     * request or job serves; that one gets the deployment's policy from config
     * until its own host code sets another. Within one request or job it
     * applies to every session the request runs, so a request or job that
     * serves several tenants sets the policy before each one's runs.
     *
     * Applies from the next tool call. A call already waiting on a person
     * keeps waiting: a policy that would now allow it does not run it. A call
     * the old policy allowed that has not started yet is refused, not run,
     * when the new policy no longer allows it, so a revoke takes effect at
     * once. A policy naming a registered tool that declares `destructive`
     * throws ToolPolicyRefused and the old policy stays.
     */
    public function setToolPolicy(ToolPolicy $policy): void
    {
        $this->policySlot()->policy = $this->admitPolicy($policy);
    }

    /**
     * The scoped slot of the current request or job, when the application
     * bound one (the service provider does); the runtime's own otherwise.
     */
    private function policySlot(): ToolPolicySlot
    {
        $container = Container::getInstance();

        return $container->bound(ToolPolicySlot::class) ? $container->make(ToolPolicySlot::class) : $this->policySlot;
    }

    private function admitPolicy(ToolPolicy $policy): ToolPolicy
    {
        return ToolPolicy::fromArray($policy->toArray(), $this->tools->declarations());
    }

    /**
     * A clone of an approval-gated tool whose approval is decided PER CALL by
     * the host policy, through core's own approval mechanism: no second one.
     *
     * Core asks the closure when it meets the call. Allowed: the call is
     * marked, and runs without a request. Otherwise: it asks a person, as
     * before. At the moment a marked call would run the policy is read again,
     * so a revoke since the step began refuses it rather than letting it run.
     *
     * The list lifts the MODE's gate only. A tool's own approval setting is
     * still consulted, so a listed tool the application says needs a person
     * for these arguments still asks.
     *
     * A call that is neither marked nor approved in the thread does not run:
     * `$gates` gets what is asked right before each call, by tool name. It is
     * not part of the clone, which keeps the tool's own class and handler, so
     * the application's policies are asked about the tool itself.
     *
     * @param  array<string, Closure(array<array-key, mixed>): ?string>  $gates
     */
    private function gated(Session $session, Tool $tool, string $runId, array &$gates, bool $person = false): Tool
    {
        /** @var list<string> $marked */
        $marked = [];
        // What the policy decides on: the server as the REGISTRY knows it, so
        // a provider's tool is scoped to its provider whatever it claims.
        $declared = $this->tools->declarationOf($tool);
        $gates[$tool->name()] = function (array $args) use ($session, $tool, $declared, $runId, &$marked): ?string {
            $digest = CanonicalJson::digest($args);
            $index = array_search($digest, $marked, true);
            // Taken by the first question, whatever the answer is.
            $started = ApprovedTools::takePass($runId, $tool->name());
            if ($index === false) {
                // Not marked by the policy, so it runs only as the very call
                // whose start this run has just stored, on a person's
                // recorded approval of that call. What other calls with the
                // same arguments wait for or returned says nothing here.
                if ($started === null || ! $session->thread()->approvedCallAwaitsResult($started, $digest, $runId)) {
                    $this->emitToolDecision(ToolDenied::class, $session, $runId, $tool, $tool->name(), $args, 'policy');

                    return 'Not run: this call needs approval, and none is recorded.';
                }

                return null;
            }
            unset($marked[$index]);
            $marked = array_values($marked);
            if (! $this->toolPolicy()->allows($declared)) {
                $this->emitToolDecision(ToolDenied::class, $session, $runId, $tool, $tool->name(), $args, 'policy');

                return 'Not run: this call needs approval, and the tool policy no longer allows it.';
            }
            $this->emitToolDecision(ToolAutoAllowed::class, $session, $runId, $tool, $tool->name(), $args, 'policy');

            return null;
        };

        return (clone $tool)->requiresApproval(function (array $arguments) use ($session, $tool, $declared, $runId, &$marked, $person): bool {
            // `$person`: no policy waives the person (round 18, A2).
            if (! $person && $this->toolPolicy()->allows($declared) && ! $tool->needsApproval($arguments)) {
                $marked[] = CanonicalJson::digest($arguments);

                return false;
            }
            $this->emitToolDecision(ToolApprovalAsked::class, $session, $runId, $tool, $tool->name(), $arguments, 'person');

            return true;
        });
    }

    /**
     * The audit event of each decision a person made (G-326), read before
     * the decisions are written and announced only once they are: the
     * returned closure emits them, and the session calls it after its write
     * succeeds (G-472), with the decisions it wrote, as it wrote them. One
     * that is refused (a resumer whose lease lapsed), or that is stored
     * already, is never announced.
     *
     * @internal Called by Session when decisions are recorded.
     *
     * @param  list<ToolApprovalResponse>  $decisions
     * @return Closure(list<ToolApprovalResponse>): void
     */
    public function recordToolDecisions(Session $session, array $decisions): Closure
    {
        $read = function (string $approvalId) use ($session): ?array {
            $call = $session->thread()->approvalCall($approvalId);

            return $call === null ? null : [$call, $this->declaredTool($session, $call['name'])];
        };
        $known = [];
        $runId = (string) ($session->run()['id'] ?? '');
        foreach (HostValues::decisions($decisions) as $decision) {
            $known[$decision->approvalId] = $read($decision->approvalId);
        }

        return function (array $recorded) use ($session, $runId, $known, $read): void {
            foreach ($recorded as $decision) {
                $asked = $known[$decision->approvalId] ?? $read($decision->approvalId);
                if ($asked !== null) {
                    $this->emitToolDecision($decision->approved ? ToolApproved::class : ToolDenied::class, $session, $runId,
                        $asked[1], $asked[0]['name'], $asked[0]['arguments'], 'person');
                }
            }
        };
    }

    /** The registered tool a stored call names, for what it declares; null when it no longer resolves. */
    private function declaredTool(Session $session, string $name): ?Tool
    {
        try {
            return $this->tools->resolveDetailed([$name], $session)[$name]['tool'] ?? null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param class-string<ToolDecision> $event */
    private function emitToolDecision(string $event, Session $session, string $runId, ?Tool $tool, string $name, mixed $arguments, string $decidedBy, ?string $reason = null): void
    {
        $fields = [
            'sessionKey' => $session->key(),
            'runId' => $runId,
            'policyRevision' => $this->toolPolicy()->revision,
            'server' => $tool === null ? null : $this->tools->declarationOf($tool)['server'],
            'tool' => $name,
            'argsDigest' => CanonicalJson::digest(is_string($arguments) ? (json_decode($arguments, true) ?? []) : $arguments),
            'decidedBy' => $decidedBy,
            'harnessAgent' => $session->agent(),
        ];
        if ($event === ToolDenied::class) {
            $fields['reason'] = $reason;
        }

        event(new $event(...$fields));
    }

    /**
     * A workflow agent node's run: the smaller of this session's own step
     * ceiling and what the workflow has left, on the workflow's ledger
     * (G-348). Any other run is returned unchanged.
     */
    private function workflowNodeRun(Session $session, AgentMode $mode, RunContext $run): RunContext
    {
        if (! $run->workflowNode) {
            return $run;
        }

        return $run->forWorkflowNode(false)->withBudget((new RunBudget(
            maxSteps: $this->ceilingFor($session, $mode),
            maxOutputTokensPerCall: $this->nullableIntConfig('max_output_tokens_per_call', $session),
        ))->nestedWithin($run->budget, $run->ledger));
    }

    /**
     * A workflow model call's run on the workflow's ledger (G-348): labelled
     * with the session's named agent and held to its `spend_ceiling` and
     * output limit, with the host's cost observer attached. The same rules an
     * ordinary turn gets, so a workflow is not a way around them.
     *
     * @internal Called by {@see PrismLlmClient}.
     */
    public function flowRun(?Session $session, RunContext $run): RunContext
    {
        return $this->observedRun($session === null ? $run : $this->boundedAgentRun($session, $run, steps: true));
    }

    /**
     * The trusted price of one workflow model call, from the one price list.
     *
     * @internal Called by {@see PrismLlmClient}.
     */
    public function flowCallBudget(RunContext $run, string $provider, string $model): CallBudget
    {
        return CallBudget::forRun($run, $provider, $model, $this->pricing);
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
        $again = $session->thread()->pausedStepCarriesACallAgain();
        if (! $again) {
            $this->endSettledCallsOfPausedStep($session, $runId);
        }
        // A stored step whose calls share an id is no longer sent: it is
        // marked recovered, and the conversation continues without it.
        $recovered = $session->thread()->recoverRepeatedIdStepsInRun($approved);
        foreach ($recovered as $step) {
            event(new StepMarkedUnreplayable($session->key(), $step['position'], $step['call_ids']));
        }
        $this->tellNotCarriedOut($session, $runId, $approved);
        if ($recovered !== [] || $again) {
            // The step now paused may be an earlier one: settle its calls too.
            Session::rememberAnswering($session->key(), $session->thread()->pausedStepPosition());
            $this->endSettledCallsOfPausedStep($session, $runId);
        }
    }

    private function endSettledCallsOfPausedStep(Session $session, string $runId): void
    {
        $this->tellNotCarriedOut($session, $runId, $session->thread()->endRepeatedIdStep(Session::REPEATED_CALL_ID_REASON, $runId));
        $thread = $session->thread();
        $thread->endCancelledCalls(static fn (string $id): ?string => $session->approvalStop($id, $thread), $runId);
        foreach ($thread->endCopiedCalls($runId) as $call) {
            event(new ApprovalNotCarriedOut($session->key(), $runId, $call['approval_id'], $call['tool_call_id'], $call['result']));
        }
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
        $session->thread()->endCallsNotSupplied($runId);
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
     * `$closed` holds those. Without `$closes` no call is given a result here.
     * `$prompt` is the message of the turn: only a turn without one goes on
     * with nothing left to spend, to carry out a stored answer.
     *
     * @param  list<Tool>  $tools
     * @param  list<ToolResult>|null  $closed
     *
     * @param-out list<ToolResult>  $closed
     *
     * @return list<Tool>
     */
    private function settled(Session $session, array $tools, AgentMode $mode, string $runId, ?array &$closed = null, ?RunContext $run = null, bool $closes = true, string $prompt = ''): array
    {
        // Before any question is closed: a run refused here leaves each one
        // open. One that only has a stored answer to carry out goes on.
        if ($run !== null && ! $this->actsOnDecisionsFirst($session, $run, $run->budget, $prompt)) {
            $run->ledger->assertCallAvailable($run->budget);
        }
        $offered = [];
        foreach ($tools as $tool) {
            $offered[$tool->name()] = $tool->hasApprovalConfigured();
        }
        $declared = AskedSubagents::of($mode, $session->agent());
        $this->declaredTo[$runId] = $declared;
        // A runner start ends the open calls itself ({@see self::endForStart()}).
        $closed = ! $closes ? [] : $session->thread()->endUnansweredCalls(static fn (string $name): bool => $offered[$name] ?? false,
            fn (string $name): ?string => isset($offered[$name]) && $this->askedForTheSame($session, $mode, $declared[$name] ?? null, $name) ? null : Thread::NOT_OFFERED_RESULT, $runId);

        // Asked again before each call: the mode can be switched during the run.
        return CurrentModeTool::all($tools, $session->key(), $session->agent(), $mode, $runId);
    }

    /**
     * Whether the paused step asked about what this turn's mode has under the
     * name: the same subagent, declared the same way, or a tool that was no
     * subagent then and is none now. The mode can have been switched between
     * the question and this turn, and an approval is not for whatever has the
     * name since.
     *
     * A step stored without the declaration does not say what it asked about.
     * It counts where no mode of the agent declares a subagent of the name, or where the
     * run that asked is still the last one before this and began in the same
     * mode. A step the application recorded itself always counts.
     *
     * @param  array<string, string|int|float|bool|null>|false|null  $declared  the subagent of this name the mode offers
     */
    private function askedForTheSame(Session $session, AgentMode $mode, array|false|null $declared, string $name): bool
    {
        $asked = $session->thread()->pausedStepSubagents();
        if ($asked === null || $asked['host']) {
            return true;
        }
        if ($asked['known']) {
            return AskedSubagents::same($asked['asked'], $name, $declared);
        }

        return ($declared === null && ! $this->modes->forAgent($session->agent())->declaresSubagent($name))
            || $session->modeOfRunBefore($asked['run']) === $mode->name;
    }

    /**
     * The outcome a requested, open call of the paused step gets before the
     * run reads the conversation, by tool name, or null to leave it to the
     * resolution:
     *  - not offered: a tool the mode does not list (under a `*` mode, any
     *    name), or a listed one the registry does not resolve;
     *  - offered but taking no approval: neither the mode nor the tool asks
     *    for it.
     * The skill builtin, subagents and plan tools are left to the resolution. A static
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
            if ($this->harnessMayOffer($session, $mode, $name)) {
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
     * @return Closure(ToolCall, (Closure(): bool)=): (ApprovalNotCarriedOut|string|null)
     */
    private function starter(Session $session, string $runId, ?RunContext $run): Closure
    {
        return static function (ToolCall $call, ?Closure $starts = null) use ($session, $runId, $run): ApprovalNotCarriedOut|string|null {
            // A call boundary: the run still holds its session, or the call does not run.
            $session->renewRunLease();
            // An approved call before this one may have cancelled the run, or taken its time.
            $stop = $run?->stopped();
            if ($run !== null && $stop !== null) {
                throw $run->ledger->refusal($stop);
            }
            $position = Session::answering($session->key());

            $starting = true;
            $started = $position === null ? false : $session->thread()->recordStarted($runId, $position, $call, Session::readUpTo($session->key()),
                static function () use ($starts, &$starting): bool {
                    return $starting = $starts === null || $starts();
                }, $session->runLease(),
                // A Stop that lands after the turn began, too: this run's own
                // flag, that of what the approval was asked for, or its plan
                // cancelled or replaced. Asked again
                // with a locking read as the last thing before the start is
                // stored: the transaction can have an older snapshot.
                static function (string $id) use ($session, $runId): ?string {
                    foreach ([false, true] as $now) {
                        $stop = $session->cancelRequestedFor($runId, $now) ? Thread::CANCELLED_RESULT : $session->approvalStop($id, now: $now);
                        if ($stop !== null) {
                            return $stop;
                        }
                    }

                    return null;
                });
            if ($started instanceof ApprovalNotCarriedOut) {
                event($started);

                return $started;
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
                ApprovedTools::givePass($runId, $call);
                $run?->ledger->startCalls();
            }

            return null;
        };
    }

    private function requestSteps(Session $session, RunContext $run): int
    {
        return max(0, $run->budget->maxSteps - $run->ledger->steps());
    }

    /**
     * The run labelled with the session's named agent and held to its output
     * limit. A harness run's steps are its allowance ({@see self::planRun()}),
     * which applies `max_steps_ceiling` to the run's whole count; only a
     * workflow model call (`$steps`), which has no allowance of its own, is
     * held to it here, from the workflow ledger's count.
     */
    private function boundedAgentRun(Session $session, RunContext $run, bool $steps = false): RunContext
    {
        // The label comes from the SESSION, so every run — a delegated child
        // included — charges the agent it actually runs as.
        if ($session->agent() === null) {
            return $run->agent === null && $run->agentCeilingUsd === null ? $run : $run->forAgent(null, null);
        }
        $stepCeiling = $steps ? $this->stepCeilingConfig($session) : null;
        $output = $this->nullableIntConfig('max_output_tokens_per_call', $session);
        $budget = $run->budget;

        return $run->withBudget(new RunBudget(
            maxSteps: $stepCeiling === null ? $budget->maxSteps : min($budget->maxSteps, $run->ledger->steps() + $stepCeiling),
            maxCostUsd: $budget->maxCostUsd,
            maxSeconds: $budget->maxSeconds,
            maxOutputTokensPerCall: $output === null ? $budget->maxOutputTokensPerCall : min($budget->maxOutputTokensPerCall ?? $output, $output),
        ))->forAgent($session->agent(), $this->agentCeiling($session));
    }

    /** A named agent's `spend_ceiling`, validated at construction; null for the legacy namespace. */
    private function agentCeiling(Session $session): ?float
    {
        $agent = $session->agent();
        $ceiling = $agent === null ? null : (is_array($this->agents[$agent] ?? null) ? ($this->agents[$agent]['spend_ceiling'] ?? null) : null);

        return is_int($ceiling) || is_float($ceiling) ? (float) $ceiling : null;
    }

    /**
     * Whether a stream must take the priced path before its run context exists.
     *
     * @see RunContext::capped()
     */
    private function takesPricedPath(Session $session, ?RunContext $context, string $prompt = ''): bool
    {
        return ($context === null ? $this->floatConfig('max_cost_usd') : $context->budget->maxCostUsd) !== null
            || $this->agentCeiling($session) !== null
            // A shared plan budget with a cost cap prices every call (G-366).
            || (app(Plans::class)->servingSharedPlan($session, $prompt, $context)['max_cost_micros'] ?? null) !== null;
    }

    /**
     * The run at the depth its membership gives it (G-381): the runner's
     * child one level below the run it was started from; a turn the runner
     * did not start at least as deep as the session was started, a host
     * context putting it deeper but never shallower.
     *
     * @param  array{depth: int}  $membership
     */
    private function atMemberDepth(array $membership, RunContext $run): RunContext
    {
        return $run->depth === $membership['depth'] ? $run : $run->atDepth($membership['depth']);
    }

    /**
     * The provider and model this run requests, per field (G-321 E), for a
     * turn that is not a runner start: a runner start begins only through
     * {@see self::startChild()}, after the start gate.
     *
     * @param  array{tree: array{session: string, run: string}|'host'|'none', spends: ?string, depth: int, route: string}  $membership
     * @param  array<string, mixed>  $facts  the run's own step facts (G-387)
     * @return array{string, string}
     */
    private function bindingFor(Session $session, AgentMode $mode, ?RunContext $context, array $membership, array $facts): array
    {
        [$provider, $model, , $save] = $this->resolveBinding($session, $mode, $context);
        if ($save) {
            throw new \LogicException('A runner start begins only through the start gate.');
        }

        return [$provider, $model];
    }

    /**
     * The provider and model this run requests, per field (G-321 E), the
     * child binding it runs on and whether that binding is saved. Reads only.
     *
     * A root run: session override, then the mode, then the agent default,
     * then the global default. A subagent's child: see {@see ChildBinding} —
     * the child session's own override slot is not read.
     *
     * A child's binding is SAVED with its session, inside the lock, so a run
     * on that session the runner did not start (the host answering an
     * approval the child stopped on, say) keeps the provider and model the
     * runner gave it, and still never reads the child's own override slot.
     *
     * Saved in the session's DURABLE half, with the child's depth: a person
     * may answer the approval after the ephemeral half has expired. A
     * session whose thread is linked beneath a parent but has no saved
     * binding is refused rather than run on the root rules, which would
     * send the child's conversation to a provider nobody chose for it.
     *
     * Which binding, and whether it is saved: {@see ChildBinding::route()},
     * the rule every language shares. Only the runner's own context saves a
     * binding, and only once the start gate let it start
     * ({@see self::commitRunnerStart()}). A binding on a context the host
     * built never replaces a saved one (it may narrow what the tree has left,
     * never move the child to another provider or model, reset its depth, or
     * erase the run tree and plan budget it continues), cannot stand in for
     * one a linked child lost, and on a session that was never a child is
     * used for that turn only.
     *
     * A session is a linked child when the runner linked its thread beneath
     * a parent, or saved run tree references with it. The ports keep no
     * thread link and identify one by those references; here they are saved
     * in the same record as the binding, so in practice it is the thread
     * link that marks a child whose binding is gone. A runner start does not
     * read it (its binding is the runner's), so it never creates the thread.
     *
     * @return array{string, string, ?ChildBinding, bool}
     */
    private function resolveBinding(Session $session, AgentMode $mode, ?RunContext $context): array
    {
        $saved = $session->childBinding();
        $kind = app(RunTrees::class)->bindingContextKind($context);
        $runner = $kind === 'runner' && $context?->binding !== null;
        $route = ChildBinding::route(
            $kind,
            $context?->binding !== null,
            $saved !== null,
            ! $runner && ($session->thread()->parent_thread_id !== null || $session->childTree() !== null || $session->childPlanLedger() !== null),
        );
        $child = match ($route['binding']) {
            'runner', 'host' => $context?->binding,
            'saved' => $saved,
            'refused' => throw RunNotPermitted::unboundChild(),
            'root' => null,
        };

        return [
            ($child === null ? $session->provider() : $child->provider)
                ?? $mode->provider ?? $child->parentModeProvider ?? $this->stringConfig('provider', $session),
            ($child === null ? $session->model() : $child->model)
                ?? $mode->model ?? $child->parentModeModel ?? $this->stringConfig('model', $session),
            $child,
            $route['save'] && $context !== null && $child !== null,
        ];
    }

    /**
     * Commit steps (a) and (b) of a runner start the start gate let through
     * (G-387): (a) the run tree hold the gate read, in one conditional locked
     * write (refused when a race shrank it, with nothing else written); (b)
     * the child's records (a new delegation count under the new ceiling, the
     * binding, depth, refs, ceiling and delegation id, and the session's
     * mode) in ONE locked write that checks again that no turn holds the
     * child and that it has no approval a person can answer, refused on a
     * race. When (b) fails or refuses, the hold from (a) is released.
     *
     * Returns the undo, for a start that fails before its task row is
     * recorded: (b) put back in one locked write (each record only while it
     * is still what (b) wrote), then (a) released. Called at most once.
     *
     * @param  array{tree: array{session: string, run: string}|'host'|'none', spends: ?string, depth: int, route: string}  $membership
     * @param  array<string, mixed>  $facts
     *                                       The records (b) writes are PROVISIONAL (G-387): they carry this
     *                                       start's run id, and every reader treats them as absent until its task
     *                                       row exists. The undo is housekeeping: it may fail, and nothing depends
     *                                       on it. Returned with the delegation id, which the start's own run
     *                                       claims its steps from before its task row exists.
     * @param  array{mode: string, parent: Session, root: string, tree_left: ?int, base: int, context_left: int}  $start
     *                                                                                                                    The third value says whether the start carries out stored answers.
     * @param  list<array{session: string, plan: string, step: string}>  $planSteps  the plan steps the run that starts the child works on
     * @return array{0: Closure(): void, 1: string, 2: bool}
     */
    private function commitRunnerStart(Session $session, array $membership, array $facts, ChildBinding $child, array $start, string $runId, array $planSteps): array
    {
        $trees = app(RunTrees::class);
        $release = $trees->holdForStart($session, $membership, $start['tree_left'], $runId);
        try {
            // The step ceiling the runner gives it: the ceiling of this
            // runner start's allowance, re-applied on every turn the runner
            // does not start. A runner start overwrites it.
            $ceiling = $this->allowanceOf($facts)['ceiling'];
            $delegation = 'dlg_'.bin2hex(random_bytes(12));
            // The run tree the child is in, with the shared plan budget of
            // the run it spends from (G-366), so a child resumed outside the
            // runner continues both; under a tree the host built, what it
            // saved before unless a person cancelled that tree. All from the
            // membership the run began with (G-381).
            $savedTree = $session->childTree();
            $refs = RunTrees::keptRefs(
                $membership,
                $membership['spends'] === null ? null : app(Plans::class)->ledgerOf($membership['spends']),
                $savedTree,
                $session->childPlanLedger(),
                $trees->treeCancelled($session, $savedTree),
            );
            $mode = $start['mode'];
            $answers = false;
            $undo = $trees->commitChild($session, $delegation, $ceiling,
                static function () use ($session, $child, $membership, $refs, $ceiling, $delegation, $mode, $runId, $planSteps): Closure {
                    // What (b) replaces, read inside its lock.
                    $priorChild = $session->childRecord();
                    $priorMode = $session->modeSlot();
                    // The refs the child reads as now: its last CONFIRMED
                    // tree and plan ledger, kept beside the provisional
                    // record until its task row exists.
                    $confirmed = ['tree' => $session->childTree(), 'plan_ledger' => $session->childPlanLedger(), 'plan_steps' => $session->childPlanSteps()];
                    $restore = static function () use ($session, $priorChild, $priorMode, $mode, $runId): void {
                        $session->restoreChildRecord($priorChild);
                        // Only while the slot is still this start's, checked in the write.
                        $session->restoreModeSlot($priorMode, $mode, $runId);
                    };
                    try {
                        $session->rememberChildBinding($child, $membership['depth'], $refs['plan_ledger'], $refs['tree'], $ceiling, $delegation,
                            provisional: $runId, confirmedRefs: $confirmed, planSteps: $planSteps);
                        // Provisional too (G-387): the mode before it until the task row exists.
                        $session->usingProvisionalMode($mode, $runId);
                    } catch (Throwable $failure) {
                        try {
                            $restore();
                        } catch (Throwable $undoFailure) {
                            report(new RuntimeException('A subagent start could not be undone: '.ClassLabel::of($undoFailure).'.'));
                        }

                        throw $failure;
                    }

                    return $restore;
                },
                // A host turn may have parked an approval a person can answer
                // since the gate read the child: never dismissed by a start.
                function () use ($session, &$answers): void {
                    if ($this->childPending($session) === 'answerable') {
                        throw RunNotPermitted::childWaiting();
                    }
                    // Read before this start's own records replace the child's:
                    // what the child was started under says whether an answer
                    // to it still counts.
                    $answers = $this->holdsAnswers($session);
                });
            if ($undo === null) {
                throw RunNotPermitted::childBusy();
            }
        } catch (Throwable $failure) {
            $release();

            throw $failure;
        }

        return [static function () use ($undo, $release): void {
            try {
                $undo();
            } finally {
                $release();
            }
        }, $delegation, $answers];
    }

    /**
     * Commit step (c) of a runner start begins with the thread link: the
     * child's thread linked beneath the parent's, under the tree's root run.
     * Returns the start's undo, extended to put the link back as it was
     * (only while it is still the link written here).
     *
     * @param  array{mode: string, parent: Session, root: string, tree_left: ?int, base: int, context_left: int}  $start
     * @param  Closure(): void  $undo
     * @return Closure(): void
     */
    private function linkStart(Session $session, array $start, Closure $undo): Closure
    {
        $existing = Thread::existingAt($session->address());
        $prior = $existing === null ? null : [
            'parent_thread_id' => $existing->getRawOriginal('parent_thread_id'),
            'root_run_id' => $existing->getRawOriginal('root_run_id'),
            'updated_at' => $existing->getRawOriginal('updated_at'),
        ];
        $parent = $start['parent']->thread();
        $link = $session->key().':thread-link';
        app(DurableFence::class)->write($session->runLease(), $link, static fn () => $session->thread()->linkBeneath($parent, $start['root']));
        $parentId = $parent->getKey();
        $done = false;

        return static function () use ($session, $link, $prior, $parentId, $start, $undo, &$done): void {
            if (! $done) {
                $done = true;
                try {
                    $thread = Thread::existingAt($session->address());
                    if ($thread !== null && (string) $thread->parent_thread_id === (string) $parentId && $thread->root_run_id === $start['root']) {
                        $thread->timestamps = false;
                        $thread->setRawAttributes([...$thread->getAttributes(), ...($prior ?? ['parent_thread_id' => null, 'root_run_id' => null])]);
                        app(DurableFence::class)->write($session->runLease(), $link, static fn () => $thread->save());
                    }
                } catch (Throwable $failure) {
                    report(new RuntimeException('A subagent thread link could not be undone: '.ClassLabel::of($failure).'.'));
                }
            }
            $undo();
        };
    }

    /**
     * Whether the child has an approval a person could still answer
     * (`answerable`: one whose run was not cancelled, on a child whose
     * decision would be accepted, its binding saved and its run tree not
     * cancelled), one nobody can answer (`unanswerable`, which does not hold
     * the child for ever), or none. An answer already stored does not hold
     * the child: a start carries it out ({@see self::holdsAnswers()}). Reads
     * only.
     *
     * Only the refusals that MEAN nobody can answer (no saved binding, a
     * cancelled run tree) read as `unanswerable`. Any other failure of the
     * read is thrown (G-387): read as "nobody can answer", it would let a
     * start dismiss an approval a person could still answer. The runner
     * reports it as a failed start, with nothing written.
     *
     * @internal Read by the subagent runner for the start gate, and again
     * under the child's lock before a start commits its records.
     *
     * @return 'none'|'answerable'|'unanswerable'
     */
    public function childPending(Session $child): string
    {
        $thread = Thread::existingAt($child->address());
        $pending = $thread === null ? [] : array_filter($thread->pendingApprovalIds(),
            static fn (string $id): bool => $child->approvalStatus($id) === 'pending');
        if ($pending === []) {
            return 'none';
        }

        return $this->answersCount($child) ? 'answerable' : 'unanswerable';
    }

    /**
     * Whether a person has answered every question the child waits on and
     * nothing has carried the answers out yet. A start does so first, as any
     * turn with a message does: the approved calls run, the denied ones read
     * the denial, and then the child reads its task. Not for an answer whose
     * run was cancelled, nor on a child whose answers would be refused.
     */
    private function holdsAnswers(Session $child): bool
    {
        $thread = Thread::existingAt($child->address());
        $decided = $thread === null ? [] : array_filter($thread->decidedApprovalIdsAwaitingResult(),
            static fn (string $id): bool => $child->approvalStop($id, $thread) === null);

        return $decided !== [] && $this->answersCount($child);
    }

    /** Whether an answer to a question of the child would be accepted. */
    private function answersCount(Session $child): bool
    {
        try {
            // The checks a decision on it would be refused by.
            $this->assertDecisionsActionable($child, null);
            app(RunTrees::class)->assertDecisionsFunded($child, null);
        } catch (RunNotPermitted $refused) {
            if (in_array($refused->code(), ['child_binding_missing', 'run_cancelled'], true)) {
                return false;
            }

            throw $refused;
        }

        return true;
    }

    /**
     * Every fact a runner start depends on, READ without a write (G-387):
     * the start gate's inputs ({@see RunStarts::gate()}) that this runtime
     * holds. The subagent runner adds the child's busy and pending state.
     *
     *  - steps_left is what this start's own allowance would give
     *    ({@see RunBudgets::allowance()} for a runner start: the context's
     *    remainder, capped by max_steps_ceiling);
     *  - cancelled and time are read on the context the child would run
     *    under AND on the context the subagent tool was wired with;
     *  - cost is `spent` when any cost limit that would stop the child is
     *    spent (the context's cap, the agent's spend ceiling), and
     *    `unenforceable` when one cannot be metered (a run that reported no
     *    cost, or a capped child whose provider and model have no price);
     *  - tool_calls_spent is PHP's own limit, which the ports do not have;
     *  - tree_left and plan_left are what the tree's and the plan's records
     *    would grant now, null when none applies.
     *
     * Any read that throws fails the start CLOSED: the runner frames it as
     * `failed`, with nothing written.
     *
     * @internal Called by the subagent runner.
     *
     * @return array<string, mixed>
     */
    public function runnerStartFacts(Session $child, RunContext $childContext, RunContext $wired, mixed $task, string $modeName): array
    {
        $mode = $this->modes->forAgent($child->agent())->resolve($modeName);
        $trees = app(RunTrees::class);
        $text = is_string($task) && ! RunStarts::blank($task);
        $membership = $trees->begin($child, 'run_start_gate', $childContext, $text ? $task : 'task');
        $ledger = $childContext->ledger;
        // The count read ONCE: the start is narrowed from it (G-387).
        $base = $ledger->steps();
        [$facts] = $this->ownFacts($child, $mode, $childContext, $text ? $task : 'task');
        $facts['context_left'] = max(0, $childContext->budget->maxSteps - $base);
        // Read the durable cancel flags the ledgers watch, then the result.
        $ledger->cancelRequested();
        $wired->ledger->cancelRequested();
        $spentTime = static fn (RunContext $context): bool => $context->budget->maxSeconds !== null
            && $context->ledger->elapsedSeconds() >= $context->budget->maxSeconds;
        $spentCalls = static fn (RunContext $context): bool => $context->budget->maxToolCalls !== null
            && $context->ledger->toolCalls() >= $context->budget->maxToolCalls;
        $run = $this->boundedAgentRun($child, $childContext);

        return [
            'task' => $task,
            'too_deep' => $childContext->tooDeep(),
            'cancelled' => $ledger->cancelled() || $wired->ledger->cancelled(),
            'time_spent' => $spentTime($childContext) || $spentTime($wired),
            'steps_left' => $this->allowanceOf($facts)['own_left'],
            'cost' => $this->startCost($child, $mode, $childContext, $run, $wired),
            'tool_calls_spent' => $spentCalls($childContext) || $spentCalls($wired),
            'tree_left' => $trees->startGrant($child, $membership),
            'plan_left' => $text ? app(Plans::class)->startGrant($child, $task, $childContext) : null,
            // Not a gate fact: what the commit narrows the start from.
            'read' => ['base' => $base, 'context_left' => (int) $facts['context_left']],
        ];
    }

    /**
     * Whether a cost limit would stop a runner start's child (G-387).
     *
     * @return 'ok'|'spent'|'unenforceable'
     */
    private function startCost(Session $child, AgentMode $mode, RunContext $childContext, RunContext $run, RunContext $wired): string
    {
        $spent = false;
        $unmetered = false;
        foreach ([$run, $wired] as $context) {
            $cap = $context->budget->maxCostUsd;
            if ($cap !== null) {
                $unmetered = $unmetered || $context->ledger->unmeteredRuns() > 0;
                $spent = $spent || ! is_finite($cap) || $context->ledger->costUsd() >= $cap;
            }
        }
        $ceiling = $run->agentCeilingUsd;
        if ($ceiling !== null && ($run->agent === null || ! is_finite($ceiling) || $ceiling <= 0
            || $run->ledger->agentCostUsd($run->agent) >= $ceiling)) {
            $spent = true;
        }
        if ($spent) {
            return 'spent';
        }
        if ($unmetered) {
            return 'unenforceable';
        }
        if ($run->capped()) {
            // A capped child is priced on every call: with no trusted price
            // for its provider and model, every call would be refused.
            [$provider, $model] = $this->resolveBinding($child, $mode, $childContext);
            try {
                CallBudget::forRun($run, $provider, $model, $this->pricing);
            } catch (RunNotPermitted) {
                return 'unenforceable';
            }
        }

        return 'ok';
    }

    /**
     * Start a subagent child the start gate let through (G-387): commit in
     * ONE order, under the child's session lock. (a) the run tree hold, a
     * conditional locked write, refused when a race shrank it; (b) the
     * child's records in one locked write that checks again that no turn
     * holds it, the hold released when it refuses or fails; (c) only then
     * the session's mode, the thread link, the run and its task row. Once
     * committed, a later stop only stops model steps.
     *
     * @internal Called by the subagent runner after the start gate.
     *
     * @param  array{base: int, context_left: int}  $read  the ledger count and the context's remainder the gate read
     */
    public function startChild(Session $child, string $task, RunContext $childContext, string $mode, Session $parent, string $rootRunId, ?int $treeLeft, array $read): AgentResponse
    {
        $runId = null;

        try {
            return $this->sendLocked($child, $task, null, $childContext, [], $runId,
                ['mode' => $mode, 'parent' => $parent, 'root' => $rootRunId, 'tree_left' => $treeLeft,
                    'base' => $read['base'], 'context_left' => $read['context_left']]);
        } catch (Throwable $failure) {
            throw self::startedNamed($failure, $runId);
        } finally {
            $this->forgetRun($runId);
        }
    }
}
