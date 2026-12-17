<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The run lease a fenced session lock holds, beside the thread tables
 * (G-472). Taking the session's fenced lock records its token here, and
 * every row the runtime writes checks it in the SAME transaction as the
 * write, by a conditional update: a run whose lease lapsed, or that another
 * worker took, writes nothing, and no check is ever separated from its write.
 *
 * Restart every worker after migrating.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('harness_run_leases', function (Blueprint $table): void {
            $table->string('session_key')->primary();
            $table->string('token', 64);
            // Epoch milliseconds, taken BEFORE the store's lock was acquired,
            // so it never outlasts the store's own lease.
            $table->unsignedBigInteger('lease_until');
            // Bumped by every check, so the check is a write that always
            // changes the row (and locks it) on every database.
            $table->unsignedBigInteger('checks')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('harness_run_leases');
    }
};
