<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Prism\ValueObjects\Media\Text;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/**
 * The rules a person's injected message is held to (G-391.4), spelled once
 * and identically in every port.
 *
 * An injected message is CONTENT, never control: plain text, size-capped,
 * delivered as the person's words and nothing else. It carries no trust the
 * harness grants its own rows, no attachments, no provider options and no
 * cache hints, so it cannot change what a request asks of the provider
 * beyond adding the person's text.
 *
 * @internal
 */
final class InjectedInput
{
    /** Default and hard maximum of undelivered messages a session's inbox holds. */
    public const DEFAULT_MAX_PENDING = 5;

    public const HARD_MAX_PENDING = 20;

    /** Default and hard maximum size of one message, in UTF-8 bytes. */
    public const DEFAULT_MAX_BYTES = 16384;

    public const HARD_MAX_BYTES = 65536;

    /** `next_turn` (default): what the turn did not deliver opens the next turn. `continue`: the run takes one more step for it. */
    public const ON_TURN_END = ['next_turn', 'continue'];

    /**
     * The codepoints a message may not consist of alone: ASCII whitespace,
     * NBSP, the zero-width space/joiners, word joiner and BOM. An explicit
     * set, never a language's own trim() (the G-36 lesson).
     */
    public const BLANK_CODEPOINTS = [0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x20, 0xA0, 0x200B, 0x200C, 0x200D, 0x2060, 0xFEFF];

    /** The durable payload key on an injected row, beside what MessageMapper stores. */
    public const ROW_KEY = 'injected';

    /**
     * The text of `$message`, or null when it is not a message a person may
     * inject: anything beyond one text part, attributes, provider options or
     * a cache hint; invalid UTF-8; blank; over the byte cap.
     */
    public static function textOf(UserMessage|string $message, int $maxBytes): ?string
    {
        if ($message instanceof UserMessage) {
            if (count($message->additionalContent) !== 1 || ! $message->additionalContent[0] instanceof Text
                || $message->additionalAttributes !== [] || $message->providerOptions() !== []
                || $message->cacheStability() !== null) {
                return null;
            }
            $text = $message->content;
        } else {
            $text = $message;
        }
        if ($text === '' || strlen($text) > $maxBytes || ! mb_check_encoding($text, 'UTF-8') || self::isBlank($text)) {
            return null;
        }

        return $text;
    }

    /** Whether `$text` holds nothing but {@see self::BLANK_CODEPOINTS}. */
    public static function isBlank(string $text): bool
    {
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            if (! in_array(mb_ord($char, 'UTF-8'), self::BLANK_CODEPOINTS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Of the inbox `$entries`, the ids a delivery ALREADY recorded in the
     * thread (effectively-once delivery): a worker that died between
     * recording them and clearing the inbox must not deliver them again.
     *
     * A row counts only when it is a `user` row with a run id, its
     * `injected.id` is the entry's id AND its `content` is the entry's text.
     * The id is random and never published, and a row with other words never
     * matches, so a row a host wrote cannot suppress a different message.
     * Pure, so the cross-language corpus drives it.
     *
     * @param  list<array{id: string, run_id: string, text: string, injected_at: string}>  $entries
     * @param  iterable<array{type: mixed, run_id: mixed, payload: mixed}>  $rows
     * @return list<string> in inbox order
     */
    public static function alreadyRecorded(array $entries, iterable $rows): array
    {
        $seen = [];
        foreach ($rows as $row) {
            $payload = $row['payload'];
            $injected = is_array($payload) ? ($payload[self::ROW_KEY] ?? null) : null;
            if ($row['type'] !== 'user' || ! is_string($row['run_id']) || ! is_array($injected)
                || ! is_string($injected['id'] ?? null) || ! is_string($payload['content'] ?? null)) {
                continue;
            }
            $seen[$injected['id']][] = $payload['content'];
        }
        $recorded = [];
        foreach ($entries as $entry) {
            if (in_array($entry['text'], $seen[$entry['id']] ?? [], true)) {
                $recorded[] = $entry['id'];
            }
        }

        return $recorded;
    }

    public static function maxPending(): int
    {
        return self::bounded(config('prism-harness.injection.max_pending'), self::DEFAULT_MAX_PENDING, self::HARD_MAX_PENDING);
    }

    public static function maxBytes(): int
    {
        return self::bounded(config('prism-harness.injection.max_bytes'), self::DEFAULT_MAX_BYTES, self::HARD_MAX_BYTES);
    }

    /** `continue` only when configured exactly so; anything else is the default. */
    public static function continuesOnTurnEnd(): bool
    {
        return config('prism-harness.injection.on_turn_end') === 'continue';
    }

    private static function bounded(mixed $value, int $default, int $hard): int
    {
        if (! is_int($value) || $value < 1) {
            return $default;
        }

        return min($value, $hard);
    }
}
