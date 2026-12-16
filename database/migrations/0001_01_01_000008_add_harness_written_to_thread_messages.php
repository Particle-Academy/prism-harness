<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\Models\ThreadMessage;

/**
 * Which rows the harness runtime wrote itself (G-387 round 16).
 *
 * The harness keeps its own bookkeeping in a thread's rows: which step a
 * result answers, that a call was started, that a call was ended or denied
 * as replaced. Those marks decide what is pending, what is answered and what
 * the model is told, so they may only come from the runtime. A run id cannot
 * say so: any writer can put one on a row. This column is the one signal: the
 * runtime sets it on the rows it writes, no public write sets it (it is not
 * mass-assignable, and Thread::record() never sets it), and every reader
 * reads a mark only on a row that carries it.
 *
 * Rows stored before this column existed: the marks a released version
 * wrote are `harness_replaced`, on the tool_result row that denies a
 * replaced step's calls, and (v0.26.10 and v0.26.11, G-410) the write-ahead
 * STARTED row, a tool_result row with `harness_started` (and the
 * `harness_answers_step` of its step) written just before an approved call
 * ran. Exactly those rows are marked as the harness's own here, once (G-387
 * round 17, item 2; round 18, F1): a `tool_result` row whose payload has
 * `harness_replaced` or `harness_started` as a TOP-LEVEL key, read by JSON
 * path. Without the started row a call that started and never finished
 * before the upgrade would run AGAIN; a started row a host forged can only
 * make its call read as interrupted, never run it. Never a text match over
 * the payload, which would also match a key inside a tool's arguments or
 * results (chosen by a model) or a host row carrying any other mark name.
 *
 * Not `harness_tool_names` on a step (v0.26.11): before this column a host
 * step and the runtime's cannot be told apart, and trusting it would let a
 * row a host wrote widen what a resumed run is offered; such a step resumes
 * with the legacy scope. Not `harness_answers_step` on a row without
 * `harness_started`. Every other row written before, and every row written
 * from now on that the runtime did not write, is a host row.
 */
return new class extends Migration
{
    /** The marks a released version wrote, each on a tool_result row. */
    private const RELEASED_MARKS = ['harness_replaced', 'harness_started'];

    public function up(): void
    {
        Schema::table('harness_thread_messages', function (Blueprint $table): void {
            $table->boolean('harness_written')->default(false)->after('run_id');
        });

        $connection = DB::connection(Schema::getConnection()->getName());
        foreach (self::RELEASED_MARKS as $key) {
            $rows = $connection->table('harness_thread_messages')->where('type', 'tool_result');
            match ($connection->getDriverName()) {
                // The key at the top level of the JSON object only, present
                // whatever its value (a JSON null included).
                'sqlite' => $rows->whereRaw("json_type(payload, '$.{$key}') is not null"),
                'pgsql' => $rows->whereRaw("(payload::jsonb -> '{$key}') is not null"),
                'mysql', 'mariadb' => $rows->whereRaw("json_contains_path(payload, 'one', '$.{$key}') = 1"),
                default => $rows->whereNotNull('payload->'.$key),
            };
            $rows->update(['harness_written' => true]);
        }
        // This process reads the schema again (round 18, A5).
        ThreadMessage::forgetSchema();
    }

    public function down(): void
    {
        Schema::table('harness_thread_messages', function (Blueprint $table): void {
            $table->dropColumn('harness_written');
        });
        ThreadMessage::forgetSchema();
    }
};
