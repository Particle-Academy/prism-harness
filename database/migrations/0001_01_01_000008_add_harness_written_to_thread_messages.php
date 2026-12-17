<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\Support\ReleasedTrustRows;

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
 * path, AND is exactly the shape a released version wrote, with no other key
 * ({@see ReleasedTrustRows}; round 18, security review). Without the started
 * row a call that started and never finished before the upgrade would run
 * AGAIN; a row of that exact shape a host forged can only make its call read
 * as interrupted (started) or its approvals answered as replaced, never run
 * anything, and carries no other mark. Never a text match over
 * the payload, which would also match a key inside a tool's arguments or
 * results (chosen by a model) or a host row carrying any other mark name.
 *
 * Not `harness_tool_names` on a step (v0.26.11): before this column a host
 * step and the runtime's cannot be told apart, and trusting it would let a
 * row a host wrote widen what a resumed run is offered; such a step can only
 * be denied (an approval is refused, offer_probe_required), or replaced by a
 * new message. Not `harness_answers_step` on a row without
 * `harness_started`. Every other row written before, and every row written
 * from now on that the runtime did not write, is a host row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('harness_thread_messages', function (Blueprint $table): void {
            $table->boolean('harness_written')->default(false)->after('run_id');
        });

        $connection = DB::connection(Schema::getConnection()->getName());
        // Exactly the rows a released version wrote, by shape (round 18,
        // security review): a row with any other key is not one of them.
        $ids = ReleasedTrustRows::ids($connection, 'harness_thread_messages', [ReleasedTrustRows::REPLACED, ReleasedTrustRows::STARTED]);
        foreach (array_chunk($ids, 500) as $chunk) {
            $connection->table('harness_thread_messages')->whereIn('id', $chunk)->update(['harness_written' => true]);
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
