<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\Support\ReleasedTrustRows;

/**
 * Re-derive which rows stored before the trust column the harness wrote
 * (G-387 round 18, A4 and F1; corrected by the round-18 security review).
 *
 * An unreleased build of the trust-column migration marked rows by a TEXT
 * match over the payload, which also matched a mark name inside a tool's
 * arguments or results, or a host row carrying any mark. A database that
 * ran it trusts rows the released rule never would. Here:
 *
 *  1. every TRUSTED row that text match could have marked is untrusted,
 *     unless it is a `tool_result` row with `harness_replaced` or
 *     `harness_started` as a top-level key (those both builds trusted);
 *  2. an UNTRUSTED row is trusted only when it is EXACTLY the write-ahead
 *     started row v0.26.10 / v0.26.11 stored ({@see ReleasedTrustRows}): an
 *     earlier build of the trust-column migration missed it, and without it
 *     a call that started before the upgrade would run again. A row of that
 *     exact shape a host forged can only make its call read as interrupted;
 *     a row with any other key is never trusted here. `harness_replaced` is
 *     never trusted here: every build of the trust-column migration already
 *     trusted it.
 *
 * Only a database that ran an unreleased build of the trust-column migration
 * (no tag carries one) can hold such rows. Step 1 also untrusts a row the
 * RUNTIME wrote after the column whose payload names another mark (a resume's
 * `harness_answers_step`, a journal row): it then reads as a host row. That
 * errs on the safe side (its marks are ignored; no call runs because of it).
 *
 * Restart every worker after migrating (the trust column's presence is
 * cached per process, positively only).
 */
return new class extends Migration
{
    /** Every mark name the text match looked for. */
    private const TEXT_MATCHED = ['harness_answers_step', 'harness_started', 'harness_ended_by_start', 'harness_superseded', 'harness_replaced', 'harness_journal'];

    /** The marks a released version wrote, each on a tool_result row. */
    private const RELEASED_MARKS = ['harness_replaced', 'harness_started'];

    public function up(): void
    {
        $connection = DB::connection(Schema::getConnection()->getName());
        $driver = $connection->getDriverName();
        $text = $driver === 'pgsql' ? 'payload::text' : 'payload';
        $released = function (Builder $query) use ($driver): void {
            $query->where('type', 'tool_result')->where(function (Builder $any) use ($driver): void {
                foreach (self::RELEASED_MARKS as $key) {
                    $any->orWhereRaw(self::topLevel($driver, $key));
                }
            });
        };

        // Untrust what only the text match trusted.
        $connection->table('harness_thread_messages')
            ->where('harness_written', true)
            ->where(function (Builder $any) use ($text): void {
                foreach (self::TEXT_MATCHED as $mark) {
                    $any->orWhereRaw("{$text} like ?", ['%"'.$mark.'"%']);
                }
            })
            ->whereNot($released)
            ->update(['harness_written' => false]);

        // Trust exactly the released started rows an earlier build missed.
        $ids = ReleasedTrustRows::ids($connection, 'harness_thread_messages', [ReleasedTrustRows::STARTED], trusted: false);
        foreach (array_chunk($ids, 500) as $chunk) {
            $connection->table('harness_thread_messages')->whereIn('id', $chunk)->update(['harness_written' => true]);
        }
    }

    public function down(): void
    {
        // A correction: nothing to undo.
    }

    /** SQL true when `$key` is a top-level key of the JSON payload, whatever its value. */
    private static function topLevel(string $driver, string $key): string
    {
        return match ($driver) {
            'sqlite' => "json_type(payload, '$.{$key}') is not null",
            'pgsql' => "(payload::jsonb -> '{$key}') is not null",
            'mysql', 'mariadb' => "json_contains_path(payload, 'one', '$.{$key}') = 1",
            default => "json_extract(payload, '$.{$key}') is not null",
        };
    }
};
