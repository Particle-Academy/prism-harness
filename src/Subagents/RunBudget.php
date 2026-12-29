<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use InvalidArgumentException;

/**
 * What a run is allowed to spend.
 *
 * `maxSteps` alone was never a budget. It bounds ITERATIONS, and twenty steps
 * each calling an expensive tool sits comfortably inside it — so a run could
 * respect its declared limit and still cost more than anyone intended. Cost and
 * wall-clock are the two that a person actually cares about when they say
 * "bounded".
 *
 * The vocabulary is deliberately the one prism-labs already uses for benchmark
 * budgets (cost / turn / time) rather than a second one invented here. Two
 * spellings of the same idea across one ecosystem is how a limit gets set in the
 * place that isn't enforced.
 */
final readonly class RunBudget
{
    /** The largest number of steps that is exact when it is not given as an integer. */
    private const EXACT = 9007199254740991;

    public function __construct(
        public int $maxSteps,
        public ?float $maxCostUsd = null,
        public ?int $maxSeconds = null,
        public ?int $maxOutputTokensPerCall = null,
        /**
         * Tool handlers a workflow run may execute, counted apart from model
         * steps. Null for every session run: a turn's tools are already bounded
         * by its steps.
         */
        public ?int $maxToolCalls = null,
    ) {
        self::steps($maxSteps);
        self::usd($maxCostUsd);
        self::seconds($maxSeconds);
        self::outputTokens($maxOutputTokensPerCall);
        self::toolCalls($maxToolCalls);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config, int $defaultSteps = 8): self
    {
        return new self(
            maxSteps: self::steps($config['max_steps'] ?? null) ?? $defaultSteps,
            maxCostUsd: self::usd($config['max_cost_usd'] ?? null),
            maxSeconds: self::seconds($config['max_seconds'] ?? null),
            maxOutputTokensPerCall: self::outputTokens($config['max_output_tokens_per_call'] ?? null),
        );
    }

    /**
     * A step limit as configured. A limit that is no usable number is refused
     * here: read as "no limit", it would never stop anything. Null and an
     * empty text (an environment variable without a value) set none.
     *
     * @internal
     */
    public static function steps(mixed $value): ?int
    {
        $refusal = 'A step budget must be a whole, non-negative number of steps.';
        $steps = self::number($value, $refusal);
        if (! is_int($value) && $steps > self::EXACT) {
            throw new InvalidArgumentException($refusal);
        }

        return self::whole($value, 0, $refusal);
    }

    /** @internal See steps(). */
    public static function usd(mixed $value): ?float
    {
        return self::number($value, 'A cost budget must be a finite, non-negative number of USD or null.');
    }

    /**
     * A part of a second is cut off.
     *
     * @internal See steps().
     */
    public static function seconds(mixed $value): ?int
    {
        $seconds = self::number($value, 'A time budget must be a finite, non-negative number of seconds or null.');

        return $seconds === null ? null : ($seconds >= PHP_INT_MAX ? PHP_INT_MAX : (int) $seconds);
    }

    /** @internal See steps(). */
    public static function outputTokens(mixed $value): ?int
    {
        return self::whole($value, 1, 'Output ceilings must be positive integers or null.');
    }

    /** @internal See steps(). */
    public static function toolCalls(mixed $value): ?int
    {
        return self::whole($value, 0, 'A tool call budget must be a whole, non-negative number of calls or null.');
    }

    private static function whole(mixed $value, int $least, string $refusal): ?int
    {
        $number = self::number($value, $refusal);
        if ($number !== null && ($number < $least || floor($number) !== $number)) {
            throw new InvalidArgumentException($refusal);
        }

        return $number === null ? null : ($number >= PHP_INT_MAX ? PHP_INT_MAX : (int) $number);
    }

    private static function number(mixed $value, string $refusal): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
            throw new InvalidArgumentException($refusal);
        }

        return (float) $value;
    }

    /**
     * The budget a CHILD actually gets.
     *
     * BUDGETS NEST; THEY DO NOT RESET. This was the open question in the README
     * and it only has one defensible answer: a resetting budget is not a budget.
     * A parent limited to 8 steps that may spawn subagents each entitled to a
     * fresh 8 has no bound at all — it has a bound per node in a tree it also
     * controls the width of, which is unbounded spend wearing a limit's
     * clothing.
     *
     * So a child gets the SMALLER of what it declares and what the tree has
     * left. A child may ask for less than it is offered; it may never ask for
     * more than remains.
     */
    public function nestedWithin(self $parent, RunLedger $ledger): self
    {
        // A TREE-ABSOLUTE ceiling, not a remainder. The ledger is shared by the
        // whole tree and counts CUMULATIVELY, and `RunLedger::exhaustion()`
        // compares its running totals against whatever budget it is handed --
        // so a budget expressed as "what is left" is in the wrong unit and the
        // comparison is nonsense the moment the parent has spent anything.
        //
        // It used to be a remainder, and the arithmetic went like this: a parent
        // allowed 8 steps that had taken 7, spawning a child asking for 2, got
        // `min(2, 8 - 7) = 1` -- and then `exhaustion()` asked `7 >= 1` and
        // refused the child outright. One step remained and the child received
        // none, worsening with depth. Reported as prism-harness#10.
        //
        // Expressed as a ceiling instead, both halves are in the ledger's own
        // unit: the child may run until the tree total reaches whichever comes
        // first, its own allowance added to what has already been spent, or the
        // parent's hard limit.
        $seconds = self::lesser(
            $parent->maxSeconds === null ? null : (float) $parent->maxSeconds,
            $this->maxSeconds === null ? null : $ledger->elapsedSeconds() + (float) $this->maxSeconds,
        );

        return new self(
            maxSteps: min($parent->maxSteps, $ledger->steps() + $this->maxSteps),
            maxCostUsd: self::lesser(
                $parent->maxCostUsd,
                $this->maxCostUsd === null ? null : $ledger->costUsd() + $this->maxCostUsd,
            ),
            maxSeconds: self::seconds($seconds === null ? null : ceil($seconds)),
            maxOutputTokensPerCall: $parent->maxOutputTokensPerCall === null ? $this->maxOutputTokensPerCall
                : ($this->maxOutputTokensPerCall === null ? $parent->maxOutputTokensPerCall
                    : min($parent->maxOutputTokensPerCall, $this->maxOutputTokensPerCall)),
            // A tree total like steps: a child never widens it.
            maxToolCalls: self::lesserCount(
                $parent->maxToolCalls,
                $this->maxToolCalls === null ? null : $ledger->toolCalls() + $this->maxToolCalls,
            ),
        );
    }

    private static function lesserCount(?int $a, ?int $b): ?int
    {
        return $a === null ? $b : ($b === null ? $a : min($a, $b));
    }

    private static function lesser(?float $a, ?float $b): ?float
    {
        if ($a === null) {
            return $b;
        }

        if ($b === null) {
            return $a;
        }

        return min($a, $b);
    }
}
