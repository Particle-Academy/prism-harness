<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\AgentMode;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRefusals;
use Prism\Prism\Tool;
use Throwable;

/**
 * Turns a declared {@see Subagent} into a tool the parent run can call.
 *
 * The parent is mid-run and holding its own session lock when this executes.
 * Everything here is arranged so that fact stays harmless:
 *
 *  - the child resolves its OWN session address, so it takes a different lock;
 *  - the child's authority comes from its declared mode, never the parent's;
 *  - the child's budget is drawn from the tree's remaining allowance;
 *  - every way the child can end returns a framed result rather than throwing,
 *    because the parent is a legitimate audience for "that did not work" and
 *    tearing down the parent run would discard work it had already done.
 */
final readonly class SubagentRunner
{
    private const FAILED = 'The [%s] subagent failed. Calls it made may have run.';

    private const FAILED_BEFORE_A_CALL = 'The [%s] subagent failed before it made a call.';

    private const NO_TASK = 'The [%s] subagent did not start: its task has to be text.';

    public function __construct(
        private PrismHarness $harness,
        private AgentRuntime $runtime,
    ) {}

    public function tool(Subagent $subagent, Session $parent, ?RunContext $context, string $parentRunId, ?AgentMode $parentMode = null): Tool
    {
        return (new Tool)
            ->as($subagent->name)
            ->for($subagent->description)
            ->withStringParameter('task', 'What the subagent should do, stated as a complete instruction. It does not see this conversation.')
            // `mixed`: a model may send any JSON value. A task that is not a
            // string is the runner's to refuse, framed, never a raw error.
            ->using(function (mixed $task) use ($subagent, $parent, $context, $parentRunId, $parentMode): string {
                if ($context === null) {
                    throw new \LogicException('Tool inspection cannot invoke a subagent.');
                }

                // The task is all a subagent is told, so without words in it none starts.
                if (! is_string($task) || self::blank($task)) {
                    return sprintf(self::NO_TASK, $subagent->name);
                }

                $result = $this->run($subagent, $parent, $context, $parentRunId, $task, $parentMode);

                // The tree refusing to let a child run is a gate, not the
                // child's failure: recorded so a run step reports it as one.
                return in_array($result->outcome, [SubagentOutcome::Exhausted, SubagentOutcome::Cancelled, SubagentOutcome::Denied], true)
                    ? ToolRefusals::record($parentRunId, $subagent->name, $result->toToolResult())
                    : $result->toToolResult();
            });
    }

    public function run(
        Subagent $subagent,
        Session $parent,
        RunContext $context,
        string $parentRunId,
        mixed $task,
        ?AgentMode $parentMode = null,
    ): SubagentResult {
        $childRunId = 'run_'.bin2hex(random_bytes(12));

        // EVERYTHING below runs inside the framing: any failure, in a read
        // before the child starts as much as in the child, comes back as a
        // framed `failed` result that names nothing of the error. A read
        // that fails therefore fails CLOSED: nothing has been written yet.
        $before = $context->ledger->callsStarted();

        try {
            return $this->delegate($subagent, $parent, $context, $parentRunId, $task, $parentMode, $childRunId);
        } catch (Throwable $e) {
            // NOTHING OF THE ERROR TRAVELS. A provider, store or database
            // exception's message can carry a URL, a host, SQL, headers or a
            // key, and whatever goes in `reason` is read by a model and may be
            // shown to a user. The error itself is reported, and a host
            // exception that throws while it is reported (its context(), say)
            // costs only the log entry.
            //
            // What the parent has to know is whether a call of the child may
            // have run: core and ApprovedTools hand every call over before it
            // runs, and the tree's ledger counts them.
            try {
                report($e);
            } catch (Throwable) {
                // Nothing of it reaches the parent.
            }

            $called = $context->ledger->callsStarted() > $before;

            return SubagentResult::failed(
                $subagent->name,
                $childRunId,
                $parentRunId,
                sprintf($called ? self::FAILED : self::FAILED_BEFORE_A_CALL, $subagent->name),
                retryable: ! $called,
            );
        }
    }

    /**
     * Whether a task holds only blank codepoints (G-387); see
     * {@see RunStarts::blank()}, the one set every language spells the same.
     */
    public static function blank(string $task): bool
    {
        return RunStarts::blank($task);
    }

    /**
     * The text the parent model is given for each refusal of the start gate:
     * harness-written, never a host's or a store's words.
     */
    private const REASONS = [
        'task_invalid' => 'the task is empty',
        'task_blank' => 'the task is empty',
        'too_deep' => 'subagent nesting reached the maximum depth of %d',
        'cancelled' => 'the run was cancelled',
        'time' => 'time budget exhausted',
        'steps' => 'step budget exhausted: no steps remain in the run tree for this subagent',
        'cost' => 'cost budget exhausted',
        'cost_unenforceable' => 'cost budget cannot be enforced for this subagent',
        'tool_calls' => 'tool call budget exhausted',
        'child_busy' => 'the subagent is already running',
        'child_waiting' => 'the subagent is waiting on a person\'s approval',
        'tree' => 'the run tree has nothing left for this subagent',
        'plan' => 'the plan budget has nothing left for this subagent',
        // Fixed reasons for a stop after the gate (G-387).
        'stopped' => 'the subagent stopped: its run budget is spent',
        'spend_ceiling' => 'the next model call would exceed this agent\'s spend ceiling',
    ];

    /**
     * One runner start (G-387 round 7): every fact the start depends on is
     * READ first, with nothing written (no session mode, no thread link, no
     * thread row, no count, binding, hold or run state); the start gate
     * ({@see RunStarts::gate()}) decides once; a refusal returns framed
     * having written nothing. Only a start the gate lets through commits,
     * in one order ({@see AgentRuntime::startChild()}), and once committed
     * a later stop only stops model steps.
     */
    private function delegate(
        Subagent $subagent,
        Session $parent,
        RunContext $context,
        string $parentRunId,
        mixed $task,
        ?AgentMode $parentMode,
        string $childRunId,
    ): SubagentResult {
        // The child runs in the agent the declaration names, or the parent's.
        // ModeRegistry already refused an agent the parent mode does not list.
        $childAgent = $subagent->agent ?? $parent->agent();
        // Marked as the runner's own, with the run it was started from: only
        // this context saves the child's binding, and the child is in that
        // run's tree only while it is live on this parent session and the
        // context is its own (G-381). The parent's thread is READ, never
        // created, by a start that may yet be refused.
        $childContext = app(RunTrees::class)->startingChild($context->forChild($subagent, $parentRunId, Thread::existingAt($parent->address())?->getKey())
            ->withBinding(ChildBinding::for(
                $subagent,
                $parent->provider(),
                $parent->model(),
                $parentMode ?? $this->modeOf($parent),
                sameAgent: $childAgent === $parent->agent(),
            )), $parentRunId, $parent->key());
        $child = $this->harness->forAgent($childAgent)->session(
            $parent->participant(), $subagent->scopeUnder($parent->scope()), $parent->actor(),
        );

        $facts = [
            ...$this->runtime->runnerStartFacts($child, $childContext, $context, $task, $subagent->mode),
            // A turn on the child is running and holds its count: starting it
            // again would reset that count under the running turn.
            'child_busy' => app(RunTrees::class)->delegationBusy($child),
            // A child waiting on a person's approval is the person's to
            // answer: a delegation into it would dismiss that approval.
            'child_pending' => $this->runtime->childPending($child),
        ];
        $verdict = RunStarts::gate($facts);
        $refused = $verdict['gate']['refused'] ?? (isset($verdict['gate']['start']) ? null : 'task_invalid');
        if ($refused !== null || ! is_string($task)) {
            $refused ??= 'task_invalid';

            return SubagentResult::refused($subagent->name, $childRunId, $parentRunId,
                SubagentOutcome::from(RunStarts::OUTCOMES[$refused] ?? 'denied'),
                $refused === 'cancelled' ? $this->cancelledBecause($context)
                    : sprintf(self::REASONS[$refused] ?? 'the subagent may not start', RunContext::MAX_DEPTH));
        }

        try {
            $response = $this->runtime->startChild($child, $task, $childContext, $subagent->mode, $parent, $context->rootRunId(), $facts['tree_left'], $facts['read']);

            return new SubagentResult(
                subagent: $subagent->name,
                runId: $response->runId,
                parentRunId: $parentRunId,
                outcome: SubagentOutcome::Completed,
                content: $response->text(),
                usage: [
                    'steps' => $context->ledger->steps(),
                    'cost_usd' => $context->ledger->costUsd(),
                ],
            );
        } catch (RunNotPermitted $e) {
            // Not a failure of the child's work: a commit step lost a race
            // with the gate's read, or a stop landed after the start
            // committed. Reported as its own outcome so the parent does not
            // retry. NEVER the exception's text (G-387): a refusal can carry
            // a host's words (a cancel reason, say), and what goes here is
            // read by the parent model and stored in its thread. The outcome
            // and the reason are chosen by code, from the refusal's code,
            // read once; anything not in the fixed set is a failure.
            $refusal = $this->refusalOf($e->code(), $e->reason(), $context->ledger->cancelled());
            if ($refusal === null) {
                // Not one of the fixed refusals: a failure, told by run().
                throw $e;
            }

            return SubagentResult::refused($subagent->name, $childRunId, $parentRunId, $refusal[0],
                $refusal[0] === SubagentOutcome::Cancelled ? $this->cancelledBecause($context) : $refusal[1]);
        }
        // Any other exception is caught by run(), deliberately: here it would
        // abort the PARENT's run, losing everything it had done before
        // calling out, and the parent can decide what to do about a child
        // that broke.
    }

    /**
     * Why the run was cancelled, for the application: its own reason where it
     * gave one. The model never reads it, see {@see SubagentResult::toArray()}.
     */
    private function cancelledBecause(RunContext $context): string
    {
        return $context->ledger->cancelReason() ?? self::REASONS['cancelled'];
    }

    /**
     * The outcome and the harness-written reason for a refusal that ended a
     * start after the gate, chosen from its code; null for a code outside
     * the fixed set, which the runner reports as a failure.
     *
     * @return array{0: SubagentOutcome, 1: string}|null
     */
    private function refusalOf(string $code, ?string $reason, bool $cancelled): ?array
    {
        if ($code === 'child_busy' || $code === 'child_waiting') {
            return [SubagentOutcome::Denied, self::REASONS[$code]];
        }
        if ($code === 'run_cancelled' || ($cancelled && $code === 'run_not_permitted')) {
            return [SubagentOutcome::Cancelled, self::REASONS['cancelled']];
        }

        return match ($code) {
            // The tree hold refused a race with the gate's read: its limit name.
            'run_not_permitted' => [SubagentOutcome::Exhausted, in_array($reason, ['steps', 'cost', 'cost_unmetered'], true)
                ? self::REASONS['tree'] : self::REASONS['stopped']],
            'plan_budget_exhausted' => [SubagentOutcome::Exhausted, self::REASONS['plan']],
            'workflow_budget_exhausted' => [SubagentOutcome::Exhausted, self::REASONS['stopped']],
            'call_budget_exceeded' => [SubagentOutcome::Exhausted, self::REASONS['cost']],
            'agent_spend_ceiling_exceeded' => [SubagentOutcome::Exhausted, self::REASONS['spend_ceiling']],
            'budget_unpriced', 'budget_unbounded_output', 'budget_input_unbounded', 'budget_compaction_unmetered',
            'budget_observer_uncapped' => [SubagentOutcome::Exhausted, self::REASONS['cost_unenforceable']],
            default => null,
        };
    }

    /**
     * The parent's mode, for a caller that did not hand it over.
     *
     * Only an UNCONFIGURED mode is tolerated, as "no parent-mode tier": a
     * direct caller may run a subagent beneath a session whose mode was never
     * configured. A configured but malformed mode still throws.
     */
    private function modeOf(Session $parent): ?AgentMode
    {
        $modes = app(ModeRegistry::class)->forAgent($parent->agent());
        $name = $parent->mode() ?? $modes->default();

        return in_array($name, $modes->names(), true) ? $modes->resolve($name) : null;
    }
}
