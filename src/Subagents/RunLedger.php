<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Exceptions\RunNotPermitted;

/**
 * What a run TREE has actually spent, and whether it has been cancelled.
 *
 * Shared by reference from a parent to every descendant, which is the whole
 * point: {@see RunBudget} says budgets nest, and nesting is only real if the
 * child's spend lands in the same account the parent is measured against.
 * A per-run ledger would let each node report itself within budget while the
 * tree went far past it.
 *
 * Mutable on purpose, and the only mutable thing in this namespace. Spend is a
 * running total; modelling it immutably would mean threading a new instance
 * back up through every return, and the one place that must not be missed is
 * the failure path.
 */
final class RunLedger
{
    private int $steps = 0;

    private float $costUsd = 0.0;

    private int $unmeteredRuns = 0;

    private bool $cancelled = false;

    /** What a model reads about a cancelled run, in place of the application's reason. */
    public const CANCELLED = 'its run was cancelled';

    private ?string $cancelReason = null;

    /** @var array<int, float> */
    private array $reservations = [];

    private int $reservationSequence = 0;

    private int $callsStarted = 0;

    private ?CallCostObserver $observer = null;

    public function __construct(
        public readonly string $rootRunId,
        private readonly float $startedAt = 0.0,
    ) {}

    public static function start(string $rootRunId): self
    {
        return new self($rootRunId, microtime(true));
    }

    public function steps(): int
    {
        return $this->steps;
    }

    public function costUsd(): float
    {
        return $this->costUsd;
    }

    public function reservedCostUsd(): float
    {
        return array_sum($this->reservations);
    }

    /** Once selected, the tree's observer cannot be dropped or replaced by a child context. */
    public function inheritCostObserver(?CallCostObserver $observer): ?CallCostObserver
    {
        if ($this->observer !== null && $observer !== null && $observer !== $this->observer) {
            throw new \LogicException('A run tree cannot replace its cost observer.');
        }
        $this->observer ??= $observer;

        return $this->observer;
    }

    /** Admission and reservation happen together, before a provider or nested tool can spend. */
    public function reserveCost(RunBudget $budget, float $worstCase): int
    {
        if (! is_finite($worstCase) || $worstCase < 0 || $budget->maxCostUsd === null
            || ! is_finite($budget->maxCostUsd) || $budget->maxCostUsd < 0
            || $this->costUsd + $this->reservedCostUsd() + $worstCase > $budget->maxCostUsd) {
            throw RunNotPermitted::callBudget('call_budget_exceeded');
        }

        $this->assertCallAvailable($budget);

        $id = ++$this->reservationSequence;
        $this->reservations[$id] = $worstCase;

        return $id;
    }

    /** Check cancellation/steps/time before resolving an approved side effect, then again before spending. */
    public function assertCallAvailable(RunBudget $budget): void
    {
        // Cost admission uses >, allowing an exact fit (including a genuinely
        // free call). Preserve the legacy >= exhaustion API for its callers.
        $stop = $this->unmeteredRuns > 0 ? $this->exhaustion($budget)
            : $this->exhaustion(new RunBudget($budget->maxSteps, maxSeconds: $budget->maxSeconds));
        if ($stop !== null) {
            throw RunNotPermitted::exhausted($stop);
        }
    }

    /** Missing usage charges the proven upper bound, preserving only the unspent allowance. */
    public function settleCost(int $reservation, ?float $cost): void
    {
        $this->chargeReservation($reservation, $cost);
    }

    /** Settle and return this call's charge, independently of other calls sharing the ledger. */
    public function chargeReservation(int $reservation, ?float $cost): float
    {
        if (! array_key_exists($reservation, $this->reservations)) {
            throw new \LogicException('The call reservation has already been settled.');
        }
        $cost = self::usable($cost) ?? $this->reservations[$reservation];
        unset($this->reservations[$reservation]);
        $this->recordCost($cost);

        return $cost;
    }

    /** A host veto happened before any provider request, so nothing was spent. */
    public function releaseCost(int $reservation): void
    {
        if (! array_key_exists($reservation, $this->reservations)) {
            throw new \LogicException('The call reservation has already been settled.');
        }
        unset($this->reservations[$reservation]);
    }

    public function elapsedSeconds(): float
    {
        return microtime(true) - $this->startedAt;
    }

    public function recordSteps(int $steps): void
    {
        $this->steps += max(0, $steps);
    }

    /**
     * Charge a run's cost to the tree.
     *
     * NULL IS NOT ZERO. `Usage::$cost` is nullable because not every provider
     * reports one, and folding that into `+= 0.0` would leave a cost budget
     * that can never trip — enforced in the documentation, absent at runtime,
     * and indistinguishable from a tree that genuinely spent nothing. Counted
     * separately so {@see self::exhaustion()} can say the cap is unenforceable
     * instead of quietly failing open.
     *
     * A cost that is no finite number of zero or more says as little, and is
     * counted the same way.
     */
    public function recordCost(?float $usd): void
    {
        $usd = self::usable($usd);
        if ($usd === null) {
            $this->unmeteredRuns++;

            return;
        }

        $this->costUsd += $usd;
    }

    /**
     * The cost, or null when it is unknown or no finite number of zero or more.
     *
     * @internal
     */
    public static function usable(?float $usd): ?float
    {
        return $usd !== null && is_finite($usd) && $usd >= 0 ? $usd : null;
    }

    /**
     * Tool calls of the tree are about to run.
     *
     * @internal
     */
    public function startCalls(int $calls = 1): void
    {
        $this->callsStarted += $calls;
    }

    /**
     * How many tool calls of the tree were handed over to run. One of them may
     * still have been refused; a call that is not counted has not started.
     *
     * @internal
     */
    public function callsStarted(): int
    {
        return $this->callsStarted;
    }

    public function unmeteredRuns(): int
    {
        return $this->unmeteredRuns;
    }

    /**
     * Stop the tree.
     *
     * Cooperative rather than pre-emptive: PHP cannot interrupt a tool that is
     * already executing, and pretending otherwise would be the more dangerous
     * lie. A half-executed tool is precisely the state the durability layer
     * exists to protect, so the in-flight call is allowed to finish and the
     * NEXT step is refused.
     */
    public function cancel(string $reason = 'cancelled'): void
    {
        $this->cancelled = true;
        $this->cancelReason = $reason;
    }

    public function cancelled(): bool
    {
        return $this->cancelled;
    }

    public function cancelReason(): ?string
    {
        return $this->cancelReason;
    }

    public function remainingCost(RunBudget $budget): ?float
    {
        return $budget->maxCostUsd === null ? null : max(0.0, $budget->maxCostUsd - $this->costUsd - $this->reservedCostUsd());
    }

    public function remainingSeconds(RunBudget $budget): ?int
    {
        return $budget->maxSeconds === null
            ? null
            : (int) max(0, $budget->maxSeconds - (int) $this->elapsedSeconds());
    }

    /**
     * Why the tree may not spend again — or null when it may.
     *
     * Returns a REASON rather than a bool. The states are genuinely different
     * (cancelled / out of steps / out of money / out of time) and a caller that
     * cannot tell them apart writes one message for four causes, which is the
     * collapse this ecosystem keeps finding. See decision 0020.
     */
    public function exhaustion(RunBudget $budget): ?string
    {
        if ($this->cancelled) {
            return $this->cancelReason ?? 'cancelled';
        }

        if ($this->steps >= $budget->maxSteps) {
            return sprintf('step budget exhausted (%d of %d used)', $this->steps, $budget->maxSteps);
        }

        if ($budget->maxCostUsd !== null && $this->unmeteredRuns > 0) {
            // Failing CLOSED. A cost cap the provider gives us no numbers to
            // enforce is not a cap, and continuing would spend without limit
            // under a budget the operator believes is holding.
            return sprintf(
                'cost budget cannot be enforced: %d run(s) reported no cost, so spend against the %.4f USD cap is unknown',
                $this->unmeteredRuns,
                $budget->maxCostUsd,
            );
        }

        if ($budget->maxCostUsd !== null && $this->costUsd >= $budget->maxCostUsd) {
            return sprintf('cost budget exhausted (%.4f of %.4f USD used)', $this->costUsd, $budget->maxCostUsd);
        }

        if ($budget->maxSeconds !== null && $this->elapsedSeconds() >= $budget->maxSeconds) {
            return sprintf('time budget exhausted (%ds of %ds used)', (int) $this->elapsedSeconds(), $budget->maxSeconds);
        }

        return null;
    }
}
