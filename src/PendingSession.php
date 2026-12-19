<?php

declare(strict_types=1);

namespace Prism\Harness;

use Illuminate\Database\Eloquent\Model;
use Prism\Harness\Context\CachePolicy;
use Prism\Harness\Participants\ParticipantRef;
use Prism\Harness\Sessions\Session;

/**
 * The `for($user)` half of `PrismHarness::for($user)->session('support')`.
 *
 * Exists so the participant and the scope are named at separate steps: the
 * participant is usually the authenticated user and comes from context, while
 * the scope is a decision the call site makes. Splitting them keeps the common
 * case readable without collapsing two different questions into one argument.
 */
class PendingSession
{
    public function __construct(
        protected readonly PrismHarness $harness,
        protected readonly Model|ParticipantRef $participant,
        protected readonly ?object $actor = null,
        protected readonly ?CachePolicy $cache = null,
    ) {}

    /**
     * Narrow the cache policy of the sessions this opens (G-391.2). Never
     * wider than the mode's: a wider policy is refused when a run starts.
     */
    public function cache(CachePolicy $policy): self
    {
        return new self($this->harness, $this->participant, $this->actor, $policy);
    }

    public function asActor(object $actor): self
    {
        if ($this->participant instanceof ParticipantRef) {
            throw new \LogicException('Typed participants require a registered actor adapter.');
        }

        return new self($this->harness, $this->participant, $actor, $this->cache);
    }

    public function session(?string $scope = null): Session
    {
        $session = $this->harness->session($this->participant, $scope, $this->actor);

        return $this->cache === null ? $session : $session->usingCache($this->cache);
    }
}
