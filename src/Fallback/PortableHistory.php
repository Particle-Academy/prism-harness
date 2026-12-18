<?php

declare(strict_types=1);

namespace Prism\Harness\Fallback;

use Closure;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Media\Media;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use WeakMap;

/**
 * The conversation as one binding may receive it (G-391.6, under the G-415
 * own-content rule).
 *
 * A provider's OWN content (replay items, thinking and its signature,
 * server-tool blocks, reasoning ids) goes back only to the binding that
 * produced it. An assistant step answered by another binding is mapped from
 * its own content instead: its text, its calls (without reasoning ids) and
 * its approval requests. Dropping is always safe under G-415; carrying it
 * across is not. Parked approvals are never dropped.
 *
 * Which binding answered a step is `additionalContent[ANSWERED_BY]`, written
 * by the run that took it. A step with no such mark predates fallback, or
 * was not the harness's: it is treated as the run's PRIMARY's, so it goes
 * back unchanged only to the primary, as it always did.
 *
 * Copies are made for the request only. Each copy maps back to the stored
 * message it was made from ({@see self::original()}), so a run never records
 * a stripped copy as if it were a new row.
 */
final class PortableHistory
{
    /** Where a step records the binding that answered it. Read by no provider map. */
    public const ANSWERED_BY = 'harness_answered_by';

    /** Keys of an assistant step's additionalContent that are the harness's own, kept on every copy. */
    private const OWN_KEYS = [self::ANSWERED_BY, 'structured'];

    /** @var WeakMap<Message, Message>|null */
    private static ?WeakMap $originals = null;

    /**
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public static function forBinding(array $messages, FallbackBinding $target, FallbackBinding $primary): array
    {
        return self::portable($messages, fn (AssistantMessage $message): bool => self::belongsTo($message, $target, $primary));
    }

    /**
     * The history as the binding a run with NO fallback plan is on may
     * receive it (review F6): a step another binding answered (a turn that
     * fell back earlier) is stripped of that binding's own content, plan or
     * no plan. Unmarked steps are this binding's.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public static function forCurrent(array $messages, string $provider, string $model): array
    {
        return self::portable($messages, static function (AssistantMessage $message) use ($provider, $model): bool {
            $answered = self::answeredBy($message);

            return $answered === null || ($answered->provider === $provider && $answered->model === $model && $answered->account === null);
        });
    }

    /**
     * @param  list<Message>  $messages
     * @param  Closure(AssistantMessage): bool  $belongs
     * @return list<Message>
     */
    private static function portable(array $messages, Closure $belongs): array
    {
        $portable = [];
        foreach ($messages as $message) {
            $original = self::original($message);
            $portable[] = $original instanceof AssistantMessage && ! $belongs($original) ? self::stripped($original) : $original;
        }

        return $portable;
    }

    /** The stored message a request copy was made from; the message itself otherwise. */
    public static function original(Message $message): Message
    {
        return self::$originals[$message] ?? $message;
    }

    /** The binding a step names as its answerer, when it names a well-formed one. */
    public static function answeredBy(AssistantMessage $message): ?FallbackBinding
    {
        return FallbackBinding::fromArray($message->additionalContent[self::ANSWERED_BY] ?? null);
    }

    /**
     * Whether the conversation carries a provider file id: content that is
     * not portable without re-uploading it (no re-upload in 0.28).
     *
     * @param  list<Message>  $messages
     */
    public static function carriesProviderFiles(array $messages): bool
    {
        foreach ($messages as $message) {
            $parts = match (true) {
                $message instanceof UserMessage => $message->additionalContent,
                default => [],
            };
            if ($message instanceof ToolResultMessage) {
                foreach ($message->toolResults as $result) {
                    foreach ($result->artifacts as $artifact) {
                        $parts[] = $artifact;
                    }
                }
            }
            foreach ($parts as $part) {
                if ($part instanceof Media && $part->isFileId()) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function belongsTo(AssistantMessage $message, FallbackBinding $target, FallbackBinding $primary): bool
    {
        $answered = self::answeredBy($message);

        return $answered === null ? $target->equals($primary) : $target->equals($answered);
    }

    private static function stripped(AssistantMessage $message): AssistantMessage
    {
        // The result id STAYS: core pairs a call with its result by it (an
        // OpenAI call_id). Dropped, the next request carries a call whose
        // output names no call, and is refused (review F7, not applied).
        $calls = array_map(static fn (ToolCall $call): ToolCall => new ToolCall(
            $call->id, $call->name, $call->arguments, $call->resultId), $message->toolCalls);
        $own = array_intersect_key($message->additionalContent, array_flip(self::OWN_KEYS));
        $copy = new AssistantMessage($message->content, $calls, $own, $message->toolApprovalRequests);
        if (($stability = $message->cacheStability()) !== null) {
            $copy->withCacheHint($stability, $message->cacheTtl());
        }
        self::$originals ??= new WeakMap;
        self::$originals[$copy] = $message;

        return $copy;
    }
}
