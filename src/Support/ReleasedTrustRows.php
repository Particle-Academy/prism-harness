<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Illuminate\Database\ConnectionInterface;

/**
 * The rows a released version wrote as the harness's own, by EXACT shape
 * (G-387 round 18, security review): read by the trust-column migrations
 * only, never by a reader.
 *
 * A released version (v0.26.x) wrote two marks on tool_result rows, before
 * the trust column existed:
 *
 *  - the write-ahead STARTED row (v0.26.10, v0.26.11), exactly
 *    `{"tool_results": [], "tool_approval_responses": [], "harness_started":
 *    {"tool_call_id", "tool_name", "approval_id"}, "harness_answers_step":
 *    {"position"}}` under the run's id;
 *  - the REPLACED row, its denials with `harness_replaced: {"approval_ids"}`
 *    and at most `harness_new_outcomes: true` and `harness_answers_step`.
 *
 * A row is one of them only when it has that shape and nothing else: a
 * row carrying any other key (another mark a host forged, say) is not, so
 * trusting it can never carry a mark no released version wrote there.
 *
 * @internal
 */
final class ReleasedTrustRows
{
    public const STARTED = 'harness_started';

    public const REPLACED = 'harness_replaced';

    /**
     * The ids of the `tool_result` rows of `$table` whose payload has one of
     * `$marks` as a top-level key AND is exactly a released row of that mark.
     *
     * @param  list<self::STARTED|self::REPLACED>  $marks
     * @return list<int>
     */
    public static function ids(ConnectionInterface $connection, string $table, array $marks, ?bool $trusted = null): array
    {
        $driver = method_exists($connection, 'getDriverName') ? $connection->getDriverName() : 'sqlite';
        $query = $connection->table($table)->where('type', 'tool_result')
            ->where(function ($any) use ($driver, $marks): void {
                foreach ($marks as $key) {
                    $any->orWhereRaw(self::topLevel($driver, $key));
                }
            });
        if ($trusted !== null) {
            $query->where('harness_written', $trusted);
        }
        $ids = [];
        foreach ($query->select(['id', 'run_id', 'payload'])->lazyById(500) as $row) {
            $payload = is_string($row->payload) ? json_decode($row->payload, true) : (array) $row->payload;
            if (! is_array($payload)) {
                continue;
            }
            $runId = is_string($row->run_id ?? null) && $row->run_id !== '' ? $row->run_id : null;
            if ((in_array(self::STARTED, $marks, true) && self::isStarted($payload, $runId))
                || (in_array(self::REPLACED, $marks, true) && self::isReplaced($payload))) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    /**
     * Exactly the write-ahead started row v0.26.10 and v0.26.11 stored, under a run.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function isStarted(array $payload, ?string $runId): bool
    {
        $keys = array_keys($payload);
        sort($keys);
        $started = $payload[self::STARTED] ?? null;
        $answers = $payload['harness_answers_step'] ?? null;

        return $runId !== null
            && $keys === ['harness_answers_step', self::STARTED, 'tool_approval_responses', 'tool_results']
            && $payload['tool_results'] === [] && $payload['tool_approval_responses'] === []
            && is_array($started) && self::hasExactly($started, ['approval_id', 'tool_call_id', 'tool_name'])
            && is_string($started['tool_call_id']) && is_string($started['tool_name']) && is_string($started['approval_id'])
            && is_array($answers) && self::hasExactly($answers, ['position']) && is_int($answers['position']);
    }

    /**
     * A replaced row as a released version stored it: its denials, the mark,
     * and nothing a released version did not write beside them.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function isReplaced(array $payload): bool
    {
        $allowed = ['tool_results', 'tool_approval_responses', self::REPLACED, 'harness_new_outcomes', 'harness_answers_step'];
        if (array_diff(array_keys($payload), $allowed) !== [] || ! array_key_exists(self::REPLACED, $payload)) {
            return false;
        }
        $mark = $payload[self::REPLACED];
        if (! is_array($mark) || ! self::hasExactly($mark, ['approval_ids']) || ! is_array($mark['approval_ids'])
            || ! array_is_list($mark['approval_ids']) || array_filter($mark['approval_ids'], static fn (mixed $id): bool => ! is_string($id)) !== []) {
            return false;
        }
        if (array_key_exists('harness_new_outcomes', $payload) && $payload['harness_new_outcomes'] !== true) {
            return false;
        }
        $answers = $payload['harness_answers_step'] ?? null;
        if ($answers !== null && ! (is_array($answers) && self::hasExactly($answers, ['position']) && is_int($answers['position']))) {
            return false;
        }

        return is_array($payload['tool_results'] ?? null) && array_is_list($payload['tool_results'])
            && is_array($payload['tool_approval_responses'] ?? []) && array_is_list($payload['tool_approval_responses'] ?? []);
    }

    /** SQL true when `$key` is a top-level key of the JSON payload, whatever its value. */
    public static function topLevel(string $driver, string $key): string
    {
        return match ($driver) {
            'sqlite' => "json_type(payload, '$.{$key}') is not null",
            'pgsql' => "(payload::jsonb -> '{$key}') is not null",
            'mysql', 'mariadb' => "json_contains_path(payload, 'one', '$.{$key}') = 1",
            default => "json_extract(payload, '$.{$key}') is not null",
        };
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  list<string>  $keys  sorted
     */
    private static function hasExactly(array $value, array $keys): bool
    {
        $have = array_map('strval', array_keys($value));
        sort($have);

        return $have === $keys;
    }
}
