<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

use Prism\Harness\PrismHarness;

/**
 * An approval no longer runs its call: a message was stored after its step
 * before the call could run, or the approval was recorded by an earlier
 * version, or stored with record() for a step stored the same way, and was not
 * given again before this turn started, or a step was marked unreplayable
 * ({@see StepMarkedUnreplayable}) while the call had no result. The turn, or
 * the recovery, then closes the call; when the turn is refused at its start,
 * an approval that can be given again still can. Once the call is closed, a
 * decision is refused with ApprovalNotPending, and the model has to ask again.
 * `result` is the text stored for the call. Where it says that the call may
 * have run, the harness does not know whether it ran. The model reads it,
 * except for a step marked unreplayable, which is not sent. `sessionKey` is
 * null for a thread no session owns, and `runId` is null when
 * {@see PrismHarness::recoverRepeatedIdSteps()} closed the call.
 */
final readonly class ApprovalNotCarriedOut
{
    public function __construct(
        public ?string $sessionKey,
        public ?string $runId,
        public string $approvalId,
        public string $toolCallId,
        public string $result,
    ) {}
}
