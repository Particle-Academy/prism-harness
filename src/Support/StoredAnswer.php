<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

/**
 * The questions and the answers of a stored row, read in one place.
 *
 * A yes is true, 1 or "1", and nothing else. An id is a text, and a
 * number stored as an approval id is read as its text. Anything else is read
 * as an empty id. So is the approval id of an answer that holds only
 * invisible characters. An entry that cannot be
 * read is kept, so a call it could be about does not run: a question names no
 * call, and a no names no question and counts for every question of its step
 * (see Thread::recordedDecisions()). A yes that names no question approves
 * nothing and is left out.
 *
 * @internal
 */
final class StoredAnswer
{
    /** What an answer that is neither a clear yes nor a clear no gives as its reason. */
    public const UNCLEAR = 'Not approved: the stored answer was not a clear yes.';

    public static function isYes(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }

    /** @return list<array{approval_id: string, approved: bool, reason: ?string}> */
    public static function answers(mixed $stored): array
    {
        $answers = [];
        foreach (self::entries($stored) as $entry) {
            $value = $entry['approved'] ?? null;
            $id = self::approvalId($entry['approval_id'] ?? null) ?? '';
            $id = EmptyCallId::is($id) ? '' : $id;
            if (self::isYes($value) && $id === '') {
                continue;
            }
            $clear = self::isYes($value) || in_array($value, [false, 0, '0'], true);
            $answers[] = [
                'approval_id' => $id,
                'approved' => self::isYes($value),
                'reason' => match (true) {
                    ! $clear => self::UNCLEAR,
                    is_scalar($entry['reason'] ?? null) && (string) $entry['reason'] !== '' => (string) $entry['reason'],
                    default => null,
                },
            ];
        }

        return $answers;
    }

    /**
     * The answers a stored row holds. A no that stands beside the list, or in
     * a row of another kind, counts too: the call it names does not run.
     *
     * @return list<array{approval_id: string, approved: bool, reason: ?string}>
     */
    public static function ofRow(string $type, mixed $payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        if (! isset($payload['tool_approval_responses']) && ! array_key_exists('approval_id', $payload)) {
            return [];
        }
        $answers = self::answers($payload['tool_approval_responses'] ?? null);
        $beside = array_key_exists('approval_id', $payload) && array_key_exists('approved', $payload) ? self::answers([$payload]) : [];
        $no = static fn (array $answer): bool => ! $answer['approved'];

        return [...($type === MessageMapper::TYPE_TOOL_RESULT ? $answers : array_values(array_filter($answers, $no))), ...array_values(array_filter($beside, $no))];
    }

    /** @return list<array<array-key, mixed>> each with a text under `approval_id` and `tool_call_id` */
    public static function questions(mixed $stored): array
    {
        return array_map(static fn (array $entry): array => [
            ...$entry,
            'approval_id' => self::approvalId($entry['approval_id'] ?? null) ?? '',
            'tool_call_id' => self::id($entry['tool_call_id'] ?? null),
        ], self::entries($stored));
    }

    /** An approval id as it was stored: a text, or a number as its text, as core reads it. Null for anything else. */
    public static function approvalId(mixed $stored): ?string
    {
        return is_int($stored) || is_float($stored) ? (string) $stored : (is_string($stored) ? $stored : null);
    }

    private static function id(mixed $id): string
    {
        return is_string($id) ? $id : '';
    }

    /** @return list<array<array-key, mixed>> an entry that is no object is an empty one */
    private static function entries(mixed $stored): array
    {
        if ($stored === null) {
            return [];
        }

        return array_map(static fn (mixed $entry): array => is_array($entry) ? $entry : [], is_array($stored) ? array_values($stored) : [null]);
    }
}
