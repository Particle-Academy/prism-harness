<?php

declare(strict_types=1);

namespace Prism\Harness\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Casts\StoredPayloadCast;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\ThreadReads;
use Prism\Prism\Contracts\Message;

/**
 * One turn in a stored conversation.
 *
 * `type` is a real column rather than a key inside the payload so the four
 * message kinds can be queried and indexed — counting tool results or finding
 * the last assistant turn should not mean unpacking JSON for every row.
 *
 * @property int $id
 * @property int $thread_id
 * @property int $position
 * @property string $type
 * @property string|null $run_id
 * @property bool $harness_written whether the harness runtime wrote the row (G-387 round 16): never mass-assignable
 * @property array<string, mixed> $payload
 */
class ThreadMessage extends Model
{
    protected $table = 'harness_thread_messages';

    /** @var list<string> */
    protected $fillable = [
        'thread_id',
        'position',
        'type',
        'run_id',
        'payload',
    ];

    /** @var array<string, true> by connection name: the trust column exists (a POSITIVE answer only) */
    private static array $trusted = [];

    /** @var array<string, true> by connection name: the missing column was already reported */
    private static array $warned = [];

    /**
     * Whether this connection's schema has the trust column (G-387 round 16,
     * migration 0001_01_01_000008). A database that has not run it yet FAILS
     * CLOSED (round 17): no row is read as the harness's own, whatever run id
     * it carries, no run starts ({@see RunNotPermitted::notMigrated()}), and
     * a warning says so once. A run id is never a trust signal.
     *
     * Only a column that EXISTS is remembered (round 18, A5): a missing one
     * is read again on every call, so a worker sees the migration as soon as
     * it has run. (A column dropped by a rollback is still remembered:
     * restart the workers after migrating either way.)
     *
     * @internal
     */
    public static function hasTrustColumn(?string $connection): bool
    {
        $name = $connection ?? (string) config('database.default');
        if (isset(self::$trusted[$name])) {
            return true;
        }
        if (Schema::connection($connection)->hasColumn('harness_thread_messages', 'harness_written')) {
            self::$trusted[$name] = true;

            return true;
        }
        if (! isset(self::$warned[$name])) {
            self::$warned[$name] = true;
            Log::warning('The harness_thread_messages.harness_written column is missing: run the prism-harness migrations. Until then no harness run starts, and no row is read as written by the harness.');
        }

        return false;
    }

    /**
     * Forget what {@see self::hasTrustColumn()} read of each schema: after a
     * migration runs (or is rolled back) in the same process.
     *
     * @internal
     */
    public static function forgetSchema(): void
    {
        self::$trusted = [];
        self::$warned = [];
    }

    protected static function booted(): void
    {
        // A row changed or removed in place: what a locked operation kept of
        // its thread is no longer it (G-387 round 16, ThreadReads).
        $forget = static function (self $row): void {
            ThreadReads::forget((int) $row->thread_id);
        };
        static::updated($forget);
        static::deleted($forget);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => StoredPayloadCast::class,
            'position' => 'integer',
            'harness_written' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'thread_id');
    }

    public function toPrismMessage(): Message
    {
        return MessageMapper::fromArray($this->type, $this->payload);
    }
}
