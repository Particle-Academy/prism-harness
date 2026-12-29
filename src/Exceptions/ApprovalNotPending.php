<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * A decision named an approval that no step of the thread is waiting on, or
 * came after its call could still be decided. No approval of the batch is
 * recorded, nothing is sent and nothing runs. A denial given in time is
 * recorded all the same. A denial the session is given that names no question
 * is recorded too while a call waits, and stops every call that does.
 */
final class ApprovalNotPending extends RuntimeException implements HasErrorCode
{
    /**
     * Why each decision was not recorded, by approval id: `not_waiting`,
     * `step_recovered`, `step_replaced`, `conversation_went_on`,
     * `several_questions`, `call_started`, `call_answered`, `run_cancelled`, or
     * `batch_refused` for an approval refused only because of another
     * decision of the batch. An approval recorded before is not named: it
     * stands.
     *
     * @var array<string, string>
     */
    public array $notRecorded = [];

    /** @var list<string> the approval ids whose denials are recorded */
    public array $denied = [];

    /**
     * @param  array<string, string>  $notRecorded
     * @param  list<string>  $denied
     */
    public static function refused(array $notRecorded, array $denied): self
    {
        $failure = match (true) {
            $denied !== [] => new self('A decision could not be recorded, so no approval given with it was recorded. The denials given in time were recorded.'),
            in_array('step_recovered', $notRecorded, true) => self::stepRecovered(),
            in_array('not_waiting', $notRecorded, true) => self::inBatch(),
            in_array('run_cancelled', $notRecorded, true) => self::cancelled(),
            default => new self('A decision came too late for its call, so no decision was recorded.'),
        };
        $failure->notRecorded = $notRecorded;
        $failure->denied = $denied;

        return $failure;
    }

    public static function inBatch(): self
    {
        return new self('A decision named an approval no step of this conversation is waiting on, so no decision was recorded.');
    }

    public static function stepRecovered(): self
    {
        return new self('A decision named an approval whose step was recovered and can no longer run, so no decision was recorded.');
    }

    public static function cancelled(): self
    {
        return new self('A decision named an approval of a run that was cancelled and does not resume, so no decision was recorded.');
    }

    #[\Override]
    public function code(): string
    {
        return 'approval_not_pending';
    }
}
