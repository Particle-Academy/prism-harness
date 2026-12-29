<?php

declare(strict_types=1);

namespace Prism\Harness\Fallback;

use Closure;
use Illuminate\Support\Collection;
use Prism\Harness\Events\HarnessEvent;
use Prism\Harness\Events\RunFallbackSkipped;
use Prism\Harness\Events\RunFellBack;
use Prism\Harness\Subagents\CallBudget;
use Prism\Harness\Tools\CancelGuardedTool;
use Prism\Harness\Tools\DelegatingTool;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\Step;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ProviderRateLimit;
use Throwable;

/**
 * One run's sequential provider fallback (G-391.6).
 *
 * Built at run start from the mode's explicit list, narrowed by the run.
 * Every binding is priced BEFORE the first call, so an unpriced one refuses
 * the run (`budget_unpriced`) at start, never at failover.
 *
 * SEQUENTIAL ONLY: one attempt at a time. A step's attempts (its first call,
 * and every retry or fallback after it) share one cap with G-391.5's retries
 * (`agent.step_retries`, default 2), and every attempt is a model step to
 * the run's ledger: it is admitted, counted and charged like any other, so a
 * fallback never resets a step or cost budget.
 *
 * A step falls back only when ALL hold:
 *  - the failure is an availability failure ({@see AvailabilityFailure});
 *  - no tool started during the failed attempt (a call that ran is never
 *    replayed by asking another model the same step);
 *  - the run was not cancelled;
 *  - nothing of the attempt reached the host (streams);
 *  - a listed binding remains that has not been tried this step, is
 *    portable for this conversation, and is not known to be out of limit.
 *
 * Once a step falls back, the run STAYS on the binding that answered: the
 * next step starts there. A later run starts on the primary again.
 */
final class FallbackPlan
{
    /** The longest wait between attempts, in milliseconds: it is taken holding the session lock. */
    public const MAX_BACKOFF_MS = 5000;

    private FallbackBinding $current;

    /**
     * Whether a failed attempt may have dispatched a tool this package does
     * not count (G-391.6 review F4): one core runs without passing through
     * {@see CancelGuardedTool} (a subclass it cannot wrap) or in a child
     * process (a concurrent tool), offered at all. Any failure may then be
     * that tool's own, so the attempt is never retried elsewhere. Core
     * 0.157's pre-dispatch hook counts every dispatch in the parent, and
     * lifts this.
     *
     * @param  array<array-key, mixed>  $tools
     */
    public static function uncountedDispatch(array $tools, Throwable $failure): bool
    {
        // ANY failure (review round 3): a provider-mapped one too, because
        // such a tool may raise one itself. Lifted when core's
        // beforeToolDispatch hook (0.157, G-455) counts every dispatch.
        foreach ($tools as $tool) {
            // Asked of that layer: the ones in front of it note what they are asked.
            if (DelegatingTool::layer($tool, CancelGuardedTool::class)?->isConcurrent() !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<FallbackBinding>  $chain  the bindings after the primary, in the order listed
     * @param  array<string, mixed>  $primaryOptions  the mode's provider_options, sent only to the primary's provider
     * @param  array<string, CallBudget>  $prices  by {@see self::key()}, for a capped run
     * @param  Closure(HarnessEvent): void  $announce
     */
    public function __construct(
        public readonly FallbackBinding $primary,
        public readonly array $chain,
        private readonly array $primaryOptions,
        private readonly int $retries,
        private readonly int $backoffMs,
        private readonly array $prices,
        private readonly Closure $announce,
        private readonly LimitWindows $windows,
        private readonly FallbackTimer $timer,
        private readonly string $sessionKey,
        private readonly string $runId,
        private readonly ?string $parentRunId,
        private readonly ?string $rootRunId,
        private readonly ?string $harnessAgent,
    ) {
        $this->current = $primary;
    }

    public function active(): bool
    {
        return $this->chain !== [];
    }

    public function current(): FallbackBinding
    {
        return $this->current;
    }

    public static function key(FallbackBinding $binding): string
    {
        return $binding->provider."\n".$binding->model."\n".($binding->account ?? '');
    }

    /** The price of a capped run's binding; null when the run is not capped. */
    public function priceFor(FallbackBinding $binding): ?CallBudget
    {
        return $this->prices[self::key($binding)] ?? null;
    }

    /**
     * Point a step's generation at the binding the run is on, with the
     * conversation as that binding may receive it. A plan with no chain
     * changes nothing at all.
     */
    public function bind(TextPending|StructuredPending $generation): void
    {
        if (! $this->active()) {
            return;
        }
        $this->rebind($generation, $this->current);
    }

    /**
     * After a step's attempt failed: the binding to try next, with the
     * generation already pointed at it; null when the step must fail with
     * the original failure.
     *
     * @param  list<FallbackBinding>  $attempted  this step's attempts so far, the failed one included
     * @param  bool  $unsafe  a tool started, the run was cancelled, or the attempt reached the host
     */
    public function next(Throwable $failure, TextPending|StructuredPending $generation, array $attempted, bool $unsafe): ?FallbackBinding
    {
        $reason = AvailabilityFailure::classify($failure);
        $failed = $attempted[array_key_last($attempted)] ?? $this->current;
        if ($reason === AvailabilityFailure::RATE_LIMITED) {
            $limits = [];
            for ($at = $failure; $at !== null; $at = $at->getPrevious()) {
                if ($at instanceof PrismRateLimitedException) {
                    $limits = array_values($at->rateLimits);

                    break;
                }
            }
            $this->windows->observe($failed, $limits, limited: true, retryAfter: AvailabilityFailure::retryAfter($failure));
        }
        if (! $this->active() || $reason === null || $unsafe || count($attempted) > $this->retries) {
            return null;
        }
        $messages = $generation->toRequest()->messages();
        $files = PortableHistory::carriesProviderFiles($messages);
        foreach ([$this->primary, ...$this->chain] as $candidate) {
            $tried = false;
            foreach ($attempted as $done) {
                $tried = $tried || $done->equals($candidate);
            }
            if ($tried) {
                continue;
            }
            if ($files && ($candidate->provider !== $this->primary->provider || $candidate->account !== $this->primary->account)) {
                $this->emit(new RunFallbackSkipped($this->sessionKey, $this->runId, $candidate->toArray(), RunFallbackSkipped::NON_PORTABLE,
                    $this->parentRunId, $this->rootRunId, $this->harnessAgent));

                continue;
            }
            if ($this->windows->state($candidate) === LimitWindows::EXHAUSTED) {
                $this->emit(new RunFallbackSkipped($this->sessionKey, $this->runId, $candidate->toArray(), RunFallbackSkipped::LIMIT_EXHAUSTED,
                    $this->parentRunId, $this->rootRunId, $this->harnessAgent));

                continue;
            }
            $this->emit(new RunFellBack($this->sessionKey, $this->runId, $failed->toArray(), $candidate->toArray(), $reason,
                primaryMayStillBill: $reason === AvailabilityFailure::STALLED, cacheLost: true,
                parentRunId: $this->parentRunId, rootRunId: $this->rootRunId, harnessAgent: $this->harnessAgent));
            if ($this->backoffMs > 0) {
                $this->timer->wait($this->backoffMs);
            }
            $this->current = $candidate;
            $this->rebind($generation, $candidate);

            return $candidate;
        }

        return null;
    }

    /**
     * A step was answered by `$binding`: what it said about its limits is
     * read, and the run stays on it.
     *
     * @param  array<array-key, mixed>  $rateLimits
     */
    public function answered(FallbackBinding $binding, array $rateLimits): void
    {
        $this->windows->observe($binding, array_values(array_filter($rateLimits, static fn (mixed $limit): bool => $limit instanceof ProviderRateLimit)));
        $this->current = $binding;
    }

    /** A text response with each step marked as answered by `$binding`. */
    public function tagText(TextResponse $response, FallbackBinding $binding): TextResponse
    {
        if (! $this->active()) {
            return $response;
        }
        $mark = [PortableHistory::ANSWERED_BY => $binding->toArray()];
        $steps = $response->steps->map(static fn (Step $step): Step => new Step($step->text, $step->finishReason, $step->toolCalls,
            $step->toolResults, $step->providerToolCalls, $step->usage, $step->meta, $step->messages, $step->systemPrompts,
            [...$step->additionalContent, ...$mark], $step->raw, $step->toolApprovalRequests));

        return new TextResponse($steps, $response->text, $response->finishReason, $response->toolCalls, $response->toolResults,
            $response->usage, $response->meta, $response->messages, [...$response->additionalContent, ...$mark], $response->raw);
    }

    /** A structured response with each step marked as answered by `$binding`. */
    public function tagStructured(StructuredResponse $response, FallbackBinding $binding): StructuredResponse
    {
        if (! $this->active()) {
            return $response;
        }
        $mark = [PortableHistory::ANSWERED_BY => $binding->toArray()];
        $steps = $response->steps->map(static fn (StructuredStep $step): StructuredStep => new StructuredStep(text: $step->text,
            finishReason: $step->finishReason, usage: $step->usage, meta: $step->meta, messages: $step->messages,
            systemPrompts: $step->systemPrompts, additionalContent: [...$step->additionalContent, ...$mark], structured: $step->structured,
            toolCalls: $step->toolCalls, providerToolCalls: $step->providerToolCalls, toolResults: $step->toolResults, raw: $step->raw,
            toolApprovalRequests: $step->toolApprovalRequests));

        return new StructuredResponse($steps, $response->text, $response->structured, $response->finishReason, $response->usage,
            $response->meta, $response->toolCalls, $response->providerToolCalls, $response->toolResults,
            [...$response->additionalContent, ...$mark], $response->raw);
    }

    /**
     * A streamed step's own messages with its assistant turns marked.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public function tagMessages(array $messages, FallbackBinding $binding): array
    {
        if (! $this->active()) {
            return $messages;
        }
        $mark = [PortableHistory::ANSWERED_BY => $binding->toArray()];

        return array_map(static function (Message $message) use ($mark): Message {
            if (! $message instanceof AssistantMessage || PortableHistory::original($message) !== $message) {
                return $message;
            }
            $tagged = new AssistantMessage($message->content, $message->toolCalls, [...$message->additionalContent, ...$mark],
                $message->toolApprovalRequests);
            /** @var array<string, mixed> $options */
            $options = $message->providerOptions();
            $tagged->withProviderOptions($options);
            if (($stability = $message->cacheStability()) !== null) {
                $tagged->withCacheHint($stability, $message->cacheTtl());
            }

            return $tagged;
        }, $messages);
    }

    /** @return Collection<int, FallbackBinding> */
    public function bindings(): Collection
    {
        return collect([$this->primary, ...$this->chain]);
    }

    private function rebind(TextPending|StructuredPending $generation, FallbackBinding $binding): void
    {
        $messages = $generation->toRequest()->messages();
        $generation->using($binding->provider, $binding->model);
        // A provider's options go only to that provider: Anthropic's
        // `thinking` is not OpenAI's, and the harness does not translate.
        $generation->withProviderOptions($binding->provider === $this->primary->provider ? $this->primaryOptions : []);
        $generation->withMessages(PortableHistory::forBinding(array_values($messages), $binding, $this->primary));
    }

    private function emit(HarnessEvent $event): void
    {
        ($this->announce)($event);
    }
}
