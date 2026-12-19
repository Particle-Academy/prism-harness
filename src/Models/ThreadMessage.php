<?php

declare(strict_types=1);

namespace Prism\Harness\Models;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Prism\Harness\Exceptions\ReservedRowKey;
use Prism\Harness\Support\MessageMapper;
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

    /**
     * The payload keys only the harness writes: recovery's marks and the
     * harness origin. A model save of a new row carrying one is refused
     * outside recovery, and so is a model save of a row carrying one. A
     * write past the model (the query builder, a database client) is not
     * refused here: the readers honour such a row only where recovery itself
     * would have written it, and there it can only deny. A row an earlier
     * release stored with one is read as it was.
     */
    public const RESERVED_KEYS = ['unreplayable', 'recovery_denial', 'harness'];

    private static bool $recovering = false;

    /**
     * Run `$write` as recovery's own write, the one writer of the reserved keys.
     *
     * @internal Called by Thread::recoverRepeatedIdSteps() only.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function writingRecovery(Closure $write): mixed
    {
        $was = self::$recovering;
        self::$recovering = true;
        try {
            return $write();
        } finally {
            self::$recovering = $was;
        }
    }

    protected static function booted(): void
    {
        static::saving(function (self $row): void {
            if ($row->exists) {
                $original = $row->getOriginal('payload');
                foreach (self::RESERVED_KEYS as $key) {
                    if (is_array($original) && array_key_exists($key, $original)) {
                        throw ReservedRowKey::in($key);
                    }
                }
            }
            $payload = $row->payload;
            foreach (self::RESERVED_KEYS as $key) {
                if (array_key_exists($key, $payload) && (! self::$recovering || $row->exists)) {
                    throw ReservedRowKey::in($key);
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'position' => 'integer',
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
