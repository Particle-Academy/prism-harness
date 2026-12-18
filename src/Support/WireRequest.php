<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Closure;
use Generator;
use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Exceptions\UnreplayableStoredContent;
use Prism\Harness\Subagents\BudgetedCalls;
use Prism\Harness\Subagents\StepCalls;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\Thread as ThreadContract;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\Step as TextStep;
use SplObjectStorage;

/**
 * Each provider request of a run sent with every call under its wire id
 * ({@see WireIds}), and everything the run keeps under the ids it holds.
 *
 * The one seam every model step of a run passes ({@see StepCalls},
 * {@see BudgetedCalls}), so a run's history and the
 * messages of its own earlier steps are renamed by one rule over one list:
 * a call has the same wire id in the run that made it and in the next run's
 * history. The generation holds the renamed messages only while core builds
 * and sends the request; afterwards it holds the run's own again, and the
 * response's steps carry the run's own messages in place of the renamed
 * ones, so nothing a run records, pairs or resumes ever holds a wire id.
 *
 * @internal
 */
final class WireRequest
{
    /**
     * @param  Closure(): TextResponse  $send  core's call on `$generation`
     *
     * @throws DuplicateToolCallId
     * @throws UnreplayableStoredContent
     */
    public static function text(TextPending $generation, Closure $send): TextResponse
    {
        $response = self::sentText($generation, $send);
        foreach ($response->steps as $step) {
            UnusableCalls::keepStep(array_values($step->toolCalls), $step->messages);
        }
        UnusableCalls::keepStep(array_values($response->toolCalls), $response->messages->all());

        return $response;
    }

    /**
     * @param  Closure(): StructuredResponse  $send  core's call on `$generation`
     *
     * @throws DuplicateToolCallId
     * @throws UnreplayableStoredContent
     */
    public static function structured(StructuredPending $generation, Closure $send): StructuredResponse
    {
        $response = self::sentStructured($generation, $send);
        foreach ($response->steps as $step) {
            UnusableCalls::keepStep(array_values($step->toolCalls), $step->messages);
        }

        return $response;
    }

    /**
     * @param  Closure(): TextResponse  $send
     *
     * @throws DuplicateToolCallId
     * @throws UnreplayableStoredContent
     */
    private static function sentText(TextPending $generation, Closure $send): TextResponse
    {
        $swap = self::swap(UnusableCalls::messages($generation->toRequest()), $generation->toRequest()->prompt());
        if ($swap === null) {
            return $send();
        }
        [$original, $wire, $back, $required] = $swap;
        try {
            if (! self::hold($generation, $original, $wire, $required)) {
                return $send();
            }
            $response = $send();
        } finally {
            $generation->withMessages($original);
        }

        return new TextResponse(
            $response->steps->map(static fn (TextStep $step): TextStep => new TextStep($step->text, $step->finishReason, $step->toolCalls,
                $step->toolResults, $step->providerToolCalls, $step->usage, $step->meta, self::restored($step->messages, $back),
                $step->systemPrompts, $step->additionalContent, $step->raw, $step->toolApprovalRequests)),
            $response->text, $response->finishReason, $response->toolCalls, $response->toolResults, $response->usage, $response->meta,
            collect(self::restored($response->messages->all(), $back)), $response->additionalContent, $response->raw,
        );
    }

    /**
     * @param  Closure(): StructuredResponse  $send
     *
     * @throws DuplicateToolCallId
     * @throws UnreplayableStoredContent
     */
    private static function sentStructured(StructuredPending $generation, Closure $send): StructuredResponse
    {
        $swap = self::swap(UnusableCalls::messages($generation->toRequest()), $generation->toRequest()->prompt());
        if ($swap === null) {
            return $send();
        }
        [$original, $wire, $back, $required] = $swap;
        try {
            if (! self::hold($generation, $original, $wire, $required)) {
                return $send();
            }
            $response = $send();
        } finally {
            $generation->withMessages($original);
        }

        return new StructuredResponse(
            $response->steps->map(static fn (StructuredStep $step): StructuredStep => new StructuredStep($step->text, $step->finishReason,
                $step->usage, $step->meta, self::restored($step->messages, $back), $step->systemPrompts, $step->additionalContent,
                $step->structured, $step->toolCalls, $step->providerToolCalls, $step->toolResults, $step->raw, $step->toolApprovalRequests)),
            $response->text, $response->structured, $response->finishReason, $response->usage, $response->meta, $response->toolCalls,
            $response->providerToolCalls, $response->toolResults, $response->additionalContent, $response->raw,
        );
    }

    /**
     * A stream's events, the request built and sent under wire ids. A stream
     * reports only the messages of its own step, never the request's.
     *
     * @template TKey
     * @template TEvent
     *
     * @param  Closure(): Generator<TKey, TEvent>  $open  core's stream on `$generation`
     * @return Generator<TKey, TEvent>
     *
     * @throws DuplicateToolCallId
     * @throws UnreplayableStoredContent
     */
    public static function stream(TextPending $generation, Closure $open): Generator
    {
        $swap = self::swap(UnusableCalls::messages($generation->toRequest()), $generation->toRequest()->prompt());
        if ($swap === null) {
            return yield from $open();
        }
        [$original, $wire, , $required] = $swap;
        try {
            self::hold($generation, $original, $wire, $required);

            return yield from $open();
        } finally {
            $generation->withMessages($original);
        }
    }

    /**
     * `$thread` as a request reads it: its messages under wire ids. For a
     * request whose response the harness does not record (a workflow's model
     * call), so nothing keeps the renamed messages.
     */
    public static function thread(ThreadContract $thread): ThreadContract
    {
        return new class($thread) implements ThreadContract
        {
            public function __construct(private readonly ThreadContract $thread) {}

            /**
             * @return list<Message>
             *
             * @throws DuplicateToolCallId
             * @throws UnreplayableStoredContent
             */
            #[\Override]
            public function messages(): array
            {
                $messages = $this->thread->messages();

                return WireIds::sent(is_array($messages) ? array_values($messages) : iterator_to_array($messages, false));
            }
        };
    }

    /**
     * The request's messages, the same under wire ids with every call id
     * filled ({@see WireIds::sent()}), and each changed message's original
     * by the changed object; null when nothing changes, or when a request
     * that cannot be replaced only lacks call ids.
     *
     * Only a generation whose request is exactly its own messages can be
     * sent under wire ids: a prompt, or a thread ({@see self::hold()}),
     * beside them is part of the request and cannot be replaced. Such a
     * generation is refused rather than sent under the ids it holds.
     *
     * @param  array<int, Message>  $messages
     * @return array{0: list<Message>, 1: list<Message>, 2: SplObjectStorage<Message, Message>, 3: bool}|null the last: whether the request would otherwise send an id twice
     *
     * @throws DuplicateToolCallId
     * @throws UnreplayableStoredContent
     */
    private static function swap(array $messages, ?string $prompt): ?array
    {
        $original = array_values($messages);
        $renamed = WireIds::messages($original);
        $wire = WireIds::withCallIds($renamed);
        if ($wire === $original) {
            return null;
        }
        if ($prompt !== null && $prompt !== '') {
            // Only a request that would send an id twice must be refused;
            // one that only lacks call ids is sent as it was given.
            if ($renamed !== $original) {
                throw DuplicateToolCallId::unsendable();
            }

            return null;
        }
        /** @var SplObjectStorage<Message, Message> $back */
        $back = new SplObjectStorage;
        foreach ($wire as $at => $message) {
            if ($message !== $original[$at]) {
                $back[$message] = $original[$at];
            }
        }

        return [$original, $wire, $back, $renamed !== $original];
    }

    /**
     * `$generation` holding `$wire` as its messages, and its request exactly
     * those. Otherwise (a thread beside them) a request that would send an
     * id twice is refused before anything is sent, and any other holds
     * `$original` again and is sent as it was given (false).
     *
     * @param  list<Message>  $original
     * @param  list<Message>  $wire
     *
     * @throws DuplicateToolCallId
     */
    private static function hold(TextPending|StructuredPending $generation, array $original, array $wire, bool $required): bool
    {
        $generation->withMessages($wire);
        if (array_values($generation->toRequest()->messages()) === $wire) {
            return true;
        }
        if ($required) {
            throw DuplicateToolCallId::unsendable();
        }
        $generation->withMessages($original);

        return false;
    }

    /**
     * @param  array<array-key, Message>  $messages
     * @param  SplObjectStorage<Message, Message>  $back
     * @return array<array-key, Message>
     */
    private static function restored(array $messages, SplObjectStorage $back): array
    {
        return array_map(static fn (Message $message): Message => $back->contains($message) ? $back[$message] : $message, $messages);
    }
}
