<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Sessions\Session;
use Prism\Prism\Streaming\Events\ArtifactEvent;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StepStartEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;

/**
 * The call ids a streamed turn may not give a new call: those of the steps
 * the conversation holds and of the steps of this turn before the one in
 * progress. On a format that pairs results by call id, a call id names one
 * call of the conversation, so a step reusing one is refused, and none of its
 * calls runs: core yields every call of a streamed step before it runs any of
 * them, and the step's gate (see StepGate) is closed at the call that reuses
 * one. The refusal waits for the step's other calls, since a step that also
 * repeats an id within itself is refused as that (see StepCallIds). Without a
 * gate it does not wait.
 *
 * While a step is in progress its calls are remembered as running, so a host
 * step recorded from inside one of them cannot take its id (see
 * Thread::record()).
 *
 * @internal
 */
final class TurnCallIds
{
    /** @var array<string, true> the keys of this turn's finished steps */
    private array $earlier = [];

    /** @var array<string, true> the keys of the step in progress */
    private array $step = [];

    /** @var array<string, true>|null the keys of the stored steps, read at a step's first call */
    private ?array $stored = null;

    /** Whether the step in progress reuses an id and is refused once its calls are all read. */
    private bool $refusing = false;

    public function __construct(private readonly Session $session) {}

    /**
     * Called for each event after StepCallIds::observe(). Returns whether the
     * step is being refused: the event is then not handed on.
     *
     * @throws DuplicateToolCallId
     */
    public function observe(StreamEvent $event, bool $byName, ?StepGate $gate): bool
    {
        if ($this->refusing) {
            if ($event instanceof ToolResultEvent || $event instanceof ArtifactEvent || $event instanceof ToolApprovalRequestEvent
                || $event instanceof StepStartEvent || $event instanceof StepFinishEvent || $event instanceof StreamEndEvent || $event instanceof ErrorEvent) {
                $this->finish();
            }

            return true;
        }
        if ($event instanceof StepStartEvent || $event instanceof StepFinishEvent) {
            $this->earlier += $this->step;
            $this->step = [];
            $this->stored = null;
            Session::rememberRunningCalls($this->session->key(), []);

            return false;
        }
        if ($byName || ! $event instanceof ToolCallEvent) {
            return false;
        }
        $thread = $this->session->thread();
        // Read for each step: a call of the step before may have recorded one.
        $this->stored ??= $thread->sentCallKeys();
        $key = $thread->pairingKey($event->toolCall);
        if (isset($this->earlier[$key]) || isset($this->stored[$key])) {
            $this->refusing = true;
            if (! $gate instanceof StepGate) {
                $this->finish();
            }
            $gate->refused = true;

            return true;
        }
        $this->step[$key] = true;
        Session::rememberRunningCalls($this->session->key(), $this->step);

        return false;
    }

    /**
     * Raise the refusal of the step in progress, if any. Called when the
     * stream ends.
     *
     * @throws DuplicateToolCallId
     */
    public function finish(): void
    {
        if ($this->refusing) {
            throw DuplicateToolCallId::reusedByProviderStep();
        }
    }
}
