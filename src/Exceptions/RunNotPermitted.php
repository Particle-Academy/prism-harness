<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Subagents\SubagentResult;
use RuntimeException;
use Throwable;

/**
 * Thrown when a run may not proceed — budget spent, tree cancelled, or a cost
 * cap that cannot be enforced.
 *
 * Thrown rather than returned, at the runtime boundary, for the reason
 * {@see ToolNotAvailable} gives: a model handed "you are out of budget" as a
 * tool RESULT reads it as information and tries again, spending the remainder
 * of a budget it has just been told is gone.
 *
 * A SUBAGENT call is the exception, and the difference is deliberate. There the
 * parent is a legitimate audience for the refusal — it can choose a cheaper
 * path or stop — so the subagent tool catches this and reports it as a framed
 * {@see SubagentResult} with an explicit outcome,
 * rather than letting it tear down the parent's run.
 */
final class RunNotPermitted extends RuntimeException implements HasErrorCode
{
    private string $errorCode = 'run_not_permitted';

    /**
     * Shared with {@see LeaseNotExtendable::budgetExhausted()}, which refuses a
     * lease extension for exactly this reason and carries exactly this code.
     * Two exception TYPES because the callers differ; one code, because the
     * fact does not. See decision 0004.
     */
    #[\Override]
    public function code(): string
    {
        return $this->errorCode;
    }

    /** Which limit stopped the run, for a refusal made by {@see self::exhausted()} or {@see self::workflowBudget()}. */
    private ?string $reason = null;

    public function reason(): ?string
    {
        return $this->reason;
    }

    /**
     * The text a streamed model step had already delivered when its run ran
     * out of time or was cancelled mid-step (G-430); null when there was none.
     *
     * It is NOT in the thread: the step never finished, so nothing of it is
     * recorded or replayed as an answer. It is here so a caller can use it,
     * for example in a closing no-tools call made with time it held back.
     * It is model output: treat it as untrusted data.
     */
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

    /** @internal Set by the step loop on the refusal it throws mid-stream. */
    public function withPartialText(?string $text): self
    {
        $this->partialText = $text === '' ? null : $text;

        return $this;
    }

    public static function exhausted(string $reason): self
    {
        $failure = new self("This run may not proceed: {$reason}.");
        $failure->reason = $reason;

        return $failure;
    }

    /**
     * A workflow run's shared budget is spent (G-348). The reason names the
     * limit: steps, tool calls, cost, time, or a cost cap that cannot be
     * enforced. The code is in the message as well, because a workflow
     * engine reports a node's failure as text.
     */
    public static function workflowBudget(string $reason): self
    {
        $failure = new self("This workflow run may not proceed (workflow_budget_exhausted): {$reason}.");
        $failure->errorCode = 'workflow_budget_exhausted';
        $failure->reason = $reason;

        return $failure;
    }

    /**
     * A plan's shared budget is spent (G-366). `$limit` names which:
     * `steps`, `cost` or `cost_unmetered`.
     */
    public static function planBudget(string $limit): self
    {
        $failure = new self("This plan step may not proceed (plan_budget_exhausted): the plan's shared {$limit} budget is spent.");
        $failure->errorCode = 'plan_budget_exhausted';
        $failure->reason = $limit;

        return $failure;
    }

    /**
     * A person cancelled this run, or the run tree it belongs to (G-285).
     * Its own code, `run_cancelled`: a stop someone asked for is not a spent
     * budget, and a caller must never report it as one.
     */
    public static function cancelled(): self
    {
        $failure = new self('This run may not proceed (run_cancelled): it was cancelled.');
        $failure->errorCode = 'run_cancelled';
        $failure->reason = 'run cancelled';

        return $failure;
    }

    /**
     * A newer step on this run's session waits on approval: another run (a
     * tool's own nested send) or the host parked the session after this run
     * read it (G-387 round 16). This run takes no further model step, so it
     * never replaces the step a caller was just told is waiting; what it ran
     * before stopping is recorded. Its own code, `parked_elsewhere`, the same
     * in every language.
     */
    public static function parkedElsewhere(): self
    {
        $failure = new self('This run may not take another model step (parked_elsewhere): a newer step on its session is waiting on approval.');
        $failure->errorCode = 'parked_elsewhere';
        $failure->reason = 'parked_elsewhere';

        return $failure;
    }

    /**
     * The database has not run the migration that adds the trust column
     * (G-387 round 17, item 2; `harness_thread_messages.harness_written`).
     * Without it no row can be told to be the runtime's own, and the marks a
     * run relies on (a started call, a replaced step) could be neither
     * trusted nor safely ignored, so NO run starts until it has run: fail
     * closed, never a fallback to the run id. Its own code,
     * `schema_not_migrated`.
     */
    /**
     * The session's turn is waiting on a tool that outlasts it (G-391.6 A):
     * no new message, decision or turn until each pending call completes or
     * reaches its deadline. Its own code, `awaiting_tool`. Refused before any
     * run exists.
     */
    public static function awaitingTool(): self
    {
        $failure = new self('This session may not start a turn (awaiting_tool): its last turn is waiting on a tool that has not completed.');
        $failure->errorCode = 'awaiting_tool';
        $failure->reason = 'awaiting_tool';

        return $failure;
    }

    public static function notMigrated(): self
    {
        $failure = new self('This run may not start (schema_not_migrated): the harness_thread_messages.harness_written column is missing. Run the prism-harness migrations.');
        $failure->errorCode = 'schema_not_migrated';
        $failure->reason = 'schema_not_migrated';

        return $failure;
    }

    /**
     * A run may not begin under an id a step the runtime wrote already names:
     * that run has been, and its record is not to be begun again. Its own
     * code, `run_id_taken`.
     */
    public static function runIdTaken(): self
    {
        $failure = new self('This run may not start (run_id_taken): a stored step already names this run id.');
        $failure->errorCode = 'run_id_taken';
        $failure->reason = 'run_id_taken';

        return $failure;
    }

    /** The fixed text of {@see self::priorRunUnconfirmed()}, the same in every port. */
    public const PRIOR_RUN_UNCONFIRMED = 'This run may not start (prior_run_unconfirmed): the end of the run it would replace could not be confirmed, so none of that run\'s calls may run.';

    /**
     * A run may not replace the run the session's slot holds while that
     * run's end cannot be confirmed in its durable record. Its own code,
     * `prior_run_unconfirmed`. Nothing is begun or recorded.
     */
    public static function priorRunUnconfirmed(?Throwable $previous = null): self
    {
        $failure = new self(self::PRIOR_RUN_UNCONFIRMED, 0, $previous);
        $failure->errorCode = 'prior_run_unconfirmed';
        $failure->reason = 'prior_run_unconfirmed';

        return $failure;
    }

    /** The fixed text of {@see self::offerProbeRequired()}, the same in every port. */
    public const OFFER_PROBE_REQUIRED = 'This run may not resume (offer_probe_required): the step it resumes has no offer record the harness can verify, so none of its calls may run.';

    /**
     * A resume acts on a step whose offer record (the tools its run offered,
     * and which of its calls no source supplied) is missing, or no longer
     * matches the digest the parking run recorded. The resuming runtime's
     * own offer never stands in for it. Its own code, `offer_probe_required`.
     */
    public static function offerProbeRequired(): self
    {
        $failure = new self(self::OFFER_PROBE_REQUIRED);
        $failure->errorCode = 'offer_probe_required';
        $failure->reason = 'offer_probe_required';

        return $failure;
    }

    /** No run starts while the run-lease table is missing (G-472): its writes could not be fenced. */
    public static function leasesNotMigrated(): self
    {
        $failure = new self('This run may not start (schema_not_migrated): the harness_run_leases table is missing. Run the prism-harness migrations.');
        $failure->errorCode = 'schema_not_migrated';
        $failure->reason = 'schema_not_migrated';

        return $failure;
    }

    public static function callBudget(string $code): self
    {
        $failure = new self(match ($code) {
            'budget_unpriced' => 'The capped provider/model needs finite, non-negative input and output prices.',
            'budget_unbounded_output' => 'The capped call needs a positive maxOutputTokensPerCall.',
            'budget_input_unbounded' => 'The capped call contains input without a configured token bound.',
            'media_unsupported' => 'The capped call contains media this provider does not accept.',
            'budget_overrun' => 'An earlier call in this run spent more than it reserved; no further call is admitted.',
            'budget_compaction_unmetered' => 'Model-based compaction is not metered; disable it before using a hard cost cap.',
            'budget_observer_uncapped' => 'A call cost observer requires a hard cost cap.',
            'agent_spend_ceiling_exceeded' => "The next model call would exceed this agent's spend ceiling.",
            default => 'The next model call would exceed the remaining cost budget.',
        });
        $failure->errorCode = $code;

        return $failure;
    }

    /**
     * A subagent's child session, linked beneath its parent, has no saved
     * provider and model binding. Running it on the root rules would send the
     * child's conversation to a provider its declaration did not choose, so
     * it is refused instead.
     */
    /**
     * The subagent runner may not start a child again while a turn on it
     * holds its delegation count (G-387): the reset would wipe that turn's
     * hold.
     */
    public static function childBusy(): self
    {
        $failure = new self('This subagent child is already running, so it may not be started again until that turn ends.');
        $failure->errorCode = 'child_busy';
        $failure->reason = 'child_busy';

        return $failure;
    }

    /**
     * The subagent runner may not start a child that is waiting on an
     * approval a person can still answer (G-387): the start would dismiss
     * it. Re-checked under the child's lock, after the start gate read it.
     */
    public static function childWaiting(): self
    {
        $failure = new self('This subagent child is waiting on a person\'s approval, so it may not be started again until that is answered.');
        $failure->errorCode = 'child_waiting';
        $failure->reason = 'child_waiting';

        return $failure;
    }

    public static function unboundChild(): self
    {
        $failure = new self('This subagent child session has no saved provider and model binding, so it may not run outside the subagent runner.');
        $failure->errorCode = 'child_binding_missing';
        $failure->reason = 'child_binding_missing';

        return $failure;
    }

    public static function refusedByHost(Throwable $previous): self
    {
        $failure = new self('The host refused this model call.', 0, $previous);
        $failure->errorCode = $previous instanceof CallRefused ? $previous->code() : 'call_refused_by_host';

        return $failure;
    }
}
