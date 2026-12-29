<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Illuminate\Http\Client\RequestException;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\Usage;
use Throwable;

/**
 * What the model calls of one uncapped run cost, recorded once when it ends.
 *
 * The total is unknown as soon as one call's cost is: the ledger may be used
 * again under a cap, and must not count that call as free. A call that was
 * sent and ended in an error, or whose stream was not read to its end, has no
 * known cost, unless the provider refused it before the model worked.
 *
 * @internal
 */
final class StepSpend
{
    private const REFUSED_STATUS = [400, 401, 403, 404];

    private const REFUSED_TYPE = ['invalid_request_error', 'authentication_error', 'permission_error', 'not_found_error'];

    private ?float $total = 0.0;

    private bool $asked = false;

    /** A call is sent and its cost is not known yet. */
    private bool $open = false;

    /** The model began to answer the open call: an error from here on is no refusal. */
    private bool $replied = false;

    /** The run ended with an error after the last call it asked for. */
    private bool $failed = false;

    public function __construct(private readonly RunLedger $ledger) {}

    public function asked(): void
    {
        if ($this->open) {
            // The call before this one failed and may have cost something.
            $this->total = null;
        }
        $this->asked = $this->open = true;
        $this->replied = $this->failed = false;
    }

    public function replied(): void
    {
        $this->replied = true;
    }

    /** @param  iterable<object{usage: Usage}>  $steps */
    public function answered(?float $cost, iterable $steps): void
    {
        $this->open = false;
        $known = $unknown = 0;
        foreach ($steps as $step) {
            $step->usage->cost === null ? $unknown++ : $known++;
            // One that is no usable number makes the sum none either.
            if ($step->usage->cost !== null && RunLedger::usable($step->usage->cost) === null) {
                $cost = null;
            }
        }
        // Core's total leaves out a step that reported none.
        $cost = $known > 0 && $unknown > 0 ? null : RunLedger::usable($cost);
        $this->total = $cost === null || $this->total === null ? null : $this->total + $cost;
    }

    public function failed(Throwable $failure): void
    {
        $this->failed = true;
        if ($this->open && ! $this->replied && self::refusedFree($failure)) {
            $this->open = false;
        }
    }

    public function hasFailed(): bool
    {
        return $this->failed;
    }

    public function record(): void
    {
        if ($this->asked) {
            $this->ledger->recordCost($this->open ? null : $this->total);
        }
    }

    /** Whether the provider refused the request before any model work it charges for. */
    private static function refusedFree(Throwable $failure): bool
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            // Some providers keep only the status and the body of the reply.
            [$status, $type] = match (true) {
                $cause instanceof RequestException => [$cause->response->status(), $cause->response->json('error.type')],
                $cause instanceof PrismException => [$cause->httpStatus, data_get(json_decode($cause->responseBody ?? '', true), 'error.type')],
                default => [null, null],
            };
            if ($status !== null) {
                return in_array($status, self::REFUSED_STATUS, true) && in_array($type, self::REFUSED_TYPE, true);
            }
        }

        return false;
    }
}
