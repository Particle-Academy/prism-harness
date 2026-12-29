<?php

declare(strict_types=1);

namespace Prism\Harness\Models;

use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Context\NoCompaction;
use Prism\Harness\Context\ToolPairGuard;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Contracts\EvictionSink;
use Prism\Harness\Contracts\FencedSessionStore;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Events\RecoveryRowIgnored;
use Prism\Harness\Events\ResultRowIgnored;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\ApprovalPending;
use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Exceptions\InvalidToolCallId;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\UnreplayableStoredContent;
use Prism\Harness\Exceptions\UnresolvedToolResult;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Participants\ParticipantRef;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\DatabaseAddressIndex;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionAddress;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Support\BlankTurns;
use Prism\Harness\Support\CopiedCalls;
use Prism\Harness\Support\EmptyCallId;
use Prism\Harness\Support\FallbackCalls;
use Prism\Harness\Support\HostValues;
use Prism\Harness\Support\InRunRecording;
use Prism\Harness\Support\LeftOutContent;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\PairingFormat;
use Prism\Harness\Support\StepCallIds;
use Prism\Harness\Support\StepRows;
use Prism\Harness\Support\StoredAnswer;
use Prism\Harness\Support\StoredStepCheck;
use Prism\Harness\Support\ToolResultRuns;
use Prism\Harness\Tools\CurrentModeTool;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\Thread as ThreadContract;
use Prism\Prism\Providers\Anthropic\Support\ContentBlocks;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;
use Prism\Prism\Support\ReplyAfterApproval;
use Prism\Prism\Support\StoredEntries;
use Prism\Prism\Support\ToolCallIdText;
use Prism\Prism\Support\UnclearQuestion;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

/**
 * A stored conversation.
 *
 * Satisfies Prism's `Thread` contract, so it can be handed straight to
 * `withThread()` and Prism reads the history from the database instead of the
 * caller rebuilding a message array on every request.
 *
 * Addressed by participant AND scope, not by participant alone. One user can
 * hold several unrelated conversations at once — a support chat and a coding
 * session are not the same thread and must not bleed into one another — so the
 * scope is part of the address rather than a label hung off it.
 *
 * @property int $id
 * @property int|null $parent_thread_id
 * @property string $scope
 * @property string|null $root_run_id
 * @property string|null $title
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $retired_at
 * @property string|null $live_key
 * @property string|null $agent_id
 * @property string|null $participant_ref_type
 * @property string|null $participant_ref_id
 * @property string|null $address_key
 * @property-read Collection<int, ThreadMessage> $storedMessages
 * @property-read self|null $parentThread
 */
class Thread extends Model implements ThreadContract
{
    use ThreadRunState;

    protected $table = 'harness_threads';

    /**
     * Explicitly listed rather than `$guarded = []`. A host application that
     * reaches for `Thread::create($request->all())` should not be able to set
     * the participant columns from request input and address somebody else's
     * conversation.
     *
     * @var list<string>
     */
    protected $fillable = [
        'participant_type',
        'participant_id',
        'scope',
        'title',
        'metadata',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $thread): void {
            $fields = ['participant_type', 'participant_id', 'participant_ref_type', 'participant_ref_id', 'scope', 'agent_id'];
            $indexed = $thread->agent_id !== null || $thread->participant_ref_type !== null
                || $thread->getOriginal('agent_id') !== null || $thread->getOriginal('participant_ref_type') !== null;
            if ($thread->exists && ($indexed || config('prism-harness.addresses.immutable_legacy_threads', false)) && $thread->isDirty($fields)) {
                throw new \LogicException('A resolved harness thread address is immutable; import into a new address explicitly.');
            }
            $address = new SessionAddress(
                $thread->participant_ref_type ?? $thread->getAttribute('participant_type'),
                $thread->participant_ref_id ?? ($thread->getAttribute('participant_id') === null ? null : (string) $thread->getAttribute('participant_id')),
                $thread->scope,
                $thread->agent_id,
                $thread->participant_ref_type !== null,
            );
            // Publish ownership before the row. All retired generations keep
            // this indexed address_key; failed row writes leave harmless entries.
            if ($address->agent !== null || $address->reference) {
                DatabaseAddressIndex::configured($thread->getConnection())->record($address);
                $thread->address_key = $address->indexKey();
            } elseif ($thread->isDirty('address_key')) {
                $thread->address_key = $thread->getOriginal('address_key');
            }
            // Derived, never mass-assignable. Retirement releases the unique key
            // in the very UPDATE that stamps retired_at. An unrelated save on a
            // stale model must not reclaim a key released by another worker.
            if (! $thread->exists || $thread->isDirty(['participant_type', 'participant_id', 'scope', 'retired_at'])) {
                $thread->live_key = $thread->retired_at !== null ? null : $address->threadKey();
            } elseif ($thread->isDirty('live_key')) {
                $thread->live_key = $thread->getOriginal('live_key');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'retired_at' => 'datetime',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function participant(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return HasMany<ThreadMessage, $this>
     */
    public function storedMessages(): HasMany
    {
        $relation = $this->hasMany(ThreadMessage::class, 'thread_id');

        // Ordered on the underlying query rather than by chaining, which would
        // hand back a builder instead of the relation. Ordering belongs here so
        // that every read — eager load, lazy cursor, count — is oldest-first
        // without each caller having to remember.
        $relation->getQuery()->orderBy('position');

        return $relation;
    }

    /**
     * The open reading: `of`, the thread and the fiber it belongs to, `at`,
     * the writes there were when it was read, and what was read since.
     *
     * @var \ArrayObject<string, mixed>|null
     */
    private static ?\ArrayObject $reading = null;

    /** How often a row was stored: a reading from before the last time is not used. */
    private static int $written = 0;

    /**
     * What `$read` does with one reading of the stored rows and of the
     * session's provider. A row the harness writes ends that reading, and the
     * next question reads anew. What another process stored meanwhile is not
     * seen: nothing is written on it (see deciding()).
     *
     * @internal
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function readOnce(Closure $read): mixed
    {
        return $this->sharing() ? $read() : $this->withReading($read);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function withReading(Closure $read): mixed
    {
        $outer = self::$reading;
        self::$reading = new \ArrayObject(['of' => [$this->getKey(), \Fiber::getCurrent()]]);
        try {
            return $read();
        } finally {
            // The reading around this one, unless another fiber opened it.
            self::$reading = ($outer['of'][1] ?? null) === \Fiber::getCurrent() ? $outer : null;
        }
    }

    private function sharing(): bool
    {
        return self::$reading !== null && self::$reading['of'] === [$this->getKey(), \Fiber::getCurrent()];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T what `$work` gives, once for each reading
     */
    private function once(string $what, Closure $work): mixed
    {
        $reading = self::$reading;
        if ($reading === null || ! $this->sharing()) {
            return $work();
        }
        $written = self::$written;
        if (($reading['at'] ?? null) !== $written) {
            $reading->exchangeArray(['of' => $reading['of'], 'at' => $written]);
        }
        if (! $reading->offsetExists($what)) {
            $value = $work();
            if (self::$written !== $written) {
                return $value;
            }
            // In the reading it was asked for, whichever is open now.
            $reading[$what] = $value;
        }

        return $reading[$what];
    }

    /**
     * The stored rows in order, all or those of `$types`.
     *
     * @param  list<string>  $types
     * @return iterable<int, ThreadMessage|\stdClass>
     */
    private function rows(array $types = [], bool $newestFirst = false): iterable
    {
        if (! $this->sharing()) {
            $query = $this->storedMessages()->reorder('position', $newestFirst ? 'desc' : 'asc');
            if ($types !== []) {
                // Asked for ids and answers only, never for the call of a result.
                return $query->whereIn('type', $types)->cursor();
            }

            return $newestFirst ? $this->callsNamedBackwards($query->cursor()) : self::callsNamed($query->cursor());
        }
        $rows = $this->allRows();
        $rows = $types === [] ? $rows : $this->once('rows '.implode(' ', $types), static fn (): array => array_filter($rows, static fn (ThreadMessage|\stdClass $row): bool => in_array($row->type, $types, true)));

        return $newestFirst ? array_reverse($rows, true) : $rows;
    }

    private function rowAt(int $position): ThreadMessage|\stdClass|null
    {
        return $this->sharing() ? ($this->allRows()[$position] ?? null) : $this->storedMessages()->where('position', $position)->first();
    }

    /**
     * Every stored row by position, with its payload decoded once as the
     * model's cast does. An application that listens to the model's
     * `retrieved` event can change a row as it is loaded: it gets models.
     *
     * @return array<int, ThreadMessage|\stdClass>
     */
    private function allRows(): array
    {
        return $this->once('rows', function (): array {
            if (ThreadMessage::getEventDispatcher()?->hasListeners('eloquent.retrieved: '.ThreadMessage::class)) {
                return iterator_to_array(self::callsNamed($this->storedMessages()->get()->keyBy('position')->all()));
            }
            $rows = [];
            foreach ($this->storedMessages()->toBase()->get() as $row) {
                $row->position = (int) $row->position;
                $row->payload = in_array($row->payload, [null, ''], true) ? null : Json::decode($row->payload);
                $rows[$row->position] = $row;
            }

            return iterator_to_array(self::callsNamed($rows));
        });
    }

    /**
     * `$rows`, oldest first, each stored result with the ids and the tool of
     * the call it names (see entriesOf()). Nothing stored is changed.
     *
     * @param  iterable<int, ThreadMessage|\stdClass>  $rows
     * @return Generator<int, ThreadMessage|\stdClass>
     */
    private static function callsNamed(iterable $rows): Generator
    {
        $calls = ['id' => [], 'key' => []];
        $last = 0;
        foreach ($rows as $at => $row) {
            $payload = is_array($row->payload ?? null) ? $row->payload : [];
            if ($row->type === MessageMapper::TYPE_ASSISTANT) {
                foreach (is_array($payload['tool_calls'] ?? null) ? array_values($payload['tool_calls']) : [] as $index => $call) {
                    if (! is_array($call)) {
                        continue;
                    }
                    $last = (int) $row->position;
                    $call['step'] = $last;
                    $calls['id'][self::idText($call['id'] ?? null)][$last.':'.$index] = $call;
                    if (isset($call['result_id'])) {
                        $calls['key'][self::idText($call['result_id'])][$last.':'.$index] = $call;
                    }
                }
            } elseif ($row->type === MessageMapper::TYPE_TOOL_RESULT) {
                $named = self::resultsWithCalls($payload, $calls, $last);
                if ($named !== $payload) {
                    $row = clone $row;
                    $row->payload = $named;
                }
            }

            yield $at => $row;
        }
    }

    /**
     * The same for `$rows`, newest first. The steps before a result are read
     * for it only when it does not fit the step it stands behind.
     *
     * @param  iterable<int, ThreadMessage|\stdClass>  $rows
     * @return Generator<int, ThreadMessage|\stdClass>
     */
    private function callsNamedBackwards(iterable $rows): Generator
    {
        $held = [];
        $results = [];
        foreach ($rows as $row) {
            $payload = is_array($row->payload ?? null) ? $row->payload : [];
            if ($row->type === MessageMapper::TYPE_TOOL_RESULT) {
                array_push($results, ...(is_array($payload['tool_results'] ?? null) ? array_values($payload['tool_results']) : []), ...(isset($payload['result']) ? [$payload] : []));
            }
            if ($results === []) {
                yield $row;

                continue;
            }
            $held[] = $row;
            $calls = $row->type === MessageMapper::TYPE_ASSISTANT && is_array($payload['tool_calls'] ?? null) ? array_filter($payload['tool_calls'], is_array(...)) : [];
            if ($calls === []) {
                continue;
            }
            $fits = static fn (mixed $result): bool => is_array($result) && array_filter($calls, static fn (array $call): bool => isset($result['tool_call_id'], $result['tool_name'])
                && $result['tool_call_id'] === ($call['id'] ?? null) && $result['tool_name'] === ($call['name'] ?? null)
                && (($result['tool_call_result_id'] ?? null) === ($call['result_id'] ?? $call['id'])
                    || (! isset($result['tool_call_result_id']) && ! in_array($result['tool_call_id'], array_column($calls, 'result_id'), true)))) !== [];
            if (array_filter($results, static fn (mixed $result): bool => ! $fits($result)) !== []) {
                $upTo = $this->storedMessages()->where('position', '<=', (int) $held[0]->position)->cursor();

                yield from array_reverse(iterator_to_array(self::callsNamed($upTo), false));

                return;
            }

            yield from $held;
            $held = $results = [];
        }

        yield from $held;
    }

    /** The payload key of a row's results as they were stored, where they are read with other ids. Never stored. */
    private const AS_STORED = 'as_stored';

    /**
     * The payload of a result row with each of its results as entriesOf()
     * reads it, also one that stands beside the list. When that one can mean
     * several calls, it says none, and holds each that waits (see
     * unreadableResults()).
     *
     * @param  array<array-key, mixed>  $payload
     * @param  array{id: array<array-key, array<string, array<array-key, mixed>>>, key: array<array-key, array<string, array<array-key, mixed>>>}  $calls  those before the row
     * @param  int  $last  the position of the step the row stands behind
     * @return array<array-key, mixed>
     */
    private static function resultsWithCalls(array $payload, array $calls, int $last): array
    {
        $step = is_array($payload[self::ANSWERS_STEP] ?? null) ? ($payload[self::ANSWERS_STEP]['position'] ?? null) : null;
        $steps = is_int($step) ? [$step, $last] : [$last];
        $results = is_array($payload['tool_results'] ?? null) ? array_values($payload['tool_results']) : [];
        if ($results !== [] && ($step ?? $last) === $last && ! isset($payload['result']) && array_filter($results, static fn (mixed $result): bool => ! self::namesOneBehind($result, $calls, $last)) === []) {
            // Each stays as it is. Many calls under one id cost no more than others.
            return $payload;
        }
        $named = array_merge([], ...array_map(static fn (mixed $result): array => self::entriesOf($result, $calls, $steps), $results));
        if ($named !== $results) {
            $payload['tool_results'] = $named;
            // Says later which of them named their call by its call id only.
            $payload[self::AS_STORED] = $results;
        }
        // A result with both ids of a call belongs to its step, also where a later one has the id.
        $of = array_unique(array_map(static function (mixed $result) use ($calls): mixed {
            $same = is_array($result) ? $calls['id'][self::idText($result['tool_call_id'] ?? null)] ?? [] : [];
            $fits = array_column(array_filter($same, static fn (array $call): bool => isset($call['result_id']) && $call['result_id'] === ($result['tool_call_result_id'] ?? null)), 'step');

            return count($fits) === 1 && $fits[0] < max(array_column($same, 'step')) ? $fits[0] : 0;
        }, $named));
        if (count($of) === 1 && $of[0] > 0 && $step === null && ! isset($payload['result']) && StoredAnswer::ofRow(MessageMapper::TYPE_TOOL_RESULT, $payload) === []) {
            // Only read so: `read` tells it from a row the harness wrote.
            $payload[self::ANSWERS_STEP] = ['position' => $of[0], 'read' => true];
        }
        if (isset($payload['result'])) {
            $beside = self::entriesOf(array_intersect_key($payload, ['tool_call_id' => true, 'tool_name' => true, 'tool_call_result_id' => true]), $calls, $steps);
            $payload = [...$payload, ...(count($beside) === 1 && is_array($beside[0]) ? $beside[0] : ['tool_call_id' => null, 'tool_name' => null])];
        }

        return $payload;
    }

    /**
     * Whether `$result` has the id and the tool of one call of the step it
     * stands behind, and its call id or none, and no other call of that step
     * has the id. Only the newest calls with the id are looked at.
     *
     * @param  array{id: array<array-key, array<string, array<array-key, mixed>>>, key: array<array-key, array<string, array<array-key, mixed>>>}  $calls  those before it, by id and by call id
     */
    private static function namesOneBehind(mixed $result, array $calls, int $last): bool
    {
        $id = is_array($result) ? ($result['tool_call_id'] ?? null) : null;
        if (! is_string($id) || EmptyCallId::is($id)) {
            return false;
        }
        $own = array_filter(array_slice($calls['id'][$id] ?? [], -2), static fn (array $call): bool => $call['step'] === $last);
        $other = array_filter(array_slice($calls['key'][$id] ?? [], -2), static fn (array $call): bool => $call['step'] === $last && ($call['id'] ?? null) !== $id);
        $call = $own === [] ? [] : reset($own);

        return count($own) === 1 && $other === [] && isset($result['tool_name'], $call['name']) && $result['tool_name'] === $call['name']
            && in_array($result['tool_call_result_id'] ?? null, [null, $call['result_id'] ?? $id], true);
    }

    /**
     * A stored result as the results of the calls it names. Its id names the
     * call that has it as its own, else the one that has it as its call id,
     * and so does its call id. The tool name says only which step is meant
     * where several have the id, and otherwise is that of the call. When the
     * two ids name different calls, or one id can mean several calls of the
     * step, each of them reads that it may have run. So does a call of these
     * steps that has the own id of another one as its call id, and that other
     * one too when it is of another step, unless the result has two different
     * ids that both fit one call. A result under an id no call before it
     * has stays as it is. Within one step, one with an empty id is for the
     * call that has its call id as such; one that has it as its own id reads
     * that it may have run.
     *
     * @param  array{id: array<array-key, array<string, array<array-key, mixed>>>, key: array<array-key, array<string, array<array-key, mixed>>>}  $calls  those before it, by id and by call id
     * @param  list<int>  $steps  the step its row names, if it names one, and the one it stands behind
     * @return list<mixed>
     */
    private static function entriesOf(mixed $result, array $calls, array $steps): array
    {
        if (! is_array($result)) {
            return [$result];
        }
        $id = self::idText($result['tool_call_id'] ?? null);
        $key = self::idText($result['tool_call_result_id'] ?? null);
        $name = $result['tool_name'] ?? null;
        $find = static function (string $one) use ($calls): array {
            $found = $calls['id'][$one] ?? $calls['key'][$one] ?? [];

            return $found === [] || EmptyCallId::is($one) ? [] : $found;
        };
        [$own, $other] = [$find($id), $find($key)];
        if ($own === [] && $other === []) {
            return [$result];
        }
        if (count($steps) === 2 && $id === $key) {
            // Its row names the step. When one call of that step goes by this id, as its own, and has no other call id, the result is that call's.
            $only = array_values(array_filter(($calls['id'][$id] ?? []) + ($calls['key'][$id] ?? []), static fn (array $call): bool => $call['step'] === $steps[0]));
            if (count($only) === 1 && [self::idText($only[0]['id'] ?? null), self::idText($only[0]['result_id'] ?? $id)] === [$id, $key] && $name !== null && ($only[0]['name'] ?? null) === $name) {
                return [$result];
            }
        }
        $fit = array_filter($own, static fn (array $call): bool => self::idText($call['result_id'] ?? $call['id'] ?? null) === $key);
        $exact = $id !== $key && $fit !== [];
        [$all, $own] = [$own, $fit === [] ? $own : $fit];
        $doubt = ! $exact && $own !== [] && $other !== [] && array_intersect_key($own, $other) === [];
        $held = $exact ? [] : array_filter(array_diff_key($all, $own), static fn (array $call): bool => in_array($call['step'], $steps, true));
        foreach ($exact ? [] : [$id, $key] as $one) {
            if (isset($calls['id'][$one]) && ! EmptyCallId::is($one)) {
                $held += array_filter($calls['key'][$one] ?? [], static fn (array $call): bool => self::idText($call['id'] ?? null) !== $one && in_array($call['step'], $steps, true));
            }
        }
        $ofStep = static function (array $named) use ($name, $steps): array {
            $all = array_column($named, 'step');
            $fits = array_column(array_filter($named, static fn (array $call): bool => $name !== null && ($call['name'] ?? null) === $name), 'step');
            $here = [...array_intersect($steps, $fits), ...($fits === [] ? array_intersect($steps, $all) : [max($fits)])];
            $step = $here[0] ?? (count(array_unique($all)) === 1 ? $all[0] : 0);

            return array_filter($named, static fn (array $call): bool => $call['step'] === $step);
        };
        $named = $doubt ? $ofStep($own) + $ofStep($other) : $ofStep($own === [] ? $other : $own);
        $unclear = static fn (array $call): array => [
            'tool_call_id' => $call['id'] ?? null,
            'tool_name' => $call['name'] ?? null,
            'args' => is_array($call['arguments'] ?? null) ? $call['arguments'] : [],
            'result' => self::EARLIER_INTERRUPTED_RESULT,
            'tool_call_result_id' => $call['result_id'] ?? null,
            'artifacts' => [],
        ];
        $apart = array_diff(array_column($held, 'step'), array_column($named, 'step')) !== [];
        if (! $apart && $held !== [] && EmptyCallId::is($id)) {
            // It is for the call with that call id, as the wire pairs it. The one with that own id can have run too.
            $of = array_map($unclear, array_values($held));
            $read = count($of) === 1 && $name !== null ? [[...$result, ...array_intersect_key($of[0], ['tool_call_id' => true, 'tool_name' => true, 'tool_call_result_id' => true])]] : $of;

            return [...$read, ...array_map($unclear, array_values($named))];
        }
        $held = array_map($unclear, array_values(array_diff_key($held, $named)));
        $named = array_values($named);
        if ($apart) {
            // An id that calls of two steps have says neither: each keeps a result of its own only.
            return [...array_map($unclear, $named), ...$held];
        }
        $byId = isset($calls['id'][$id]) && $own !== [];
        $fits = array_filter($named, static fn (array $call): bool => $name !== null && ($call['name'] ?? null) === $name) !== [];
        if ($named === [] || (! $doubt && $fits && ($byId || EmptyCallId::is($id)))) {
            return [$result, ...$held];
        }
        if (! $doubt && count($named) === 1) {
            $call = $named[0];
            if ($name === null) {
                // Without a tool it cannot be read, and holds what it can mean.
                return [EmptyCallId::is($id) ? $result : [...$result, 'tool_call_id' => $call['id'] ?? null], ...$held];
            }

            return [[...$result, ...($byId ? [] : ['tool_call_id' => $call['id'] ?? null, 'tool_call_result_id' => $call['result_id'] ?? null]), 'tool_name' => $call['name'] ?? null], ...$held];
        }

        return [...array_map($unclear, $named), ...$held];
    }

    private static function idText(mixed $id): string
    {
        return is_scalar($id) ? (string) $id : '';
    }

    /**
     * The LIVE thread at this address, created if there is not one.
     *
     * A session is RESOLVED, not constructed: a fresh worker asking for the
     * same address must land on the same conversation rather than starting a
     * new one.
     *
     * "Live" is the whole of the change here: a retired thread is skipped, so
     * the next resolve after {@see self::retire()} starts a fresh conversation
     * at the same address rather than reopening the old one. Retired rows stay
     * exactly where they are — see the migration for why that is not optional.
     */
    public static function forParticipant(Model|ParticipantRef $participant, string $scope, ?string $agent = null): self
    {
        return static::forAddress(SessionAddress::forParticipant($participant, $scope, $agent));
    }

    public static function findLive(Model|ParticipantRef $participant, string $scope, ?string $agent = null): ?self
    {
        return static::lookupAddress(SessionAddress::forParticipant($participant, $scope, $agent))->first();
    }

    public static function findShared(string $scope, ?string $agent = null): ?self
    {
        return static::lookupAddress(SessionAddress::forParticipant(null, $scope, $agent))->first();
    }

    /**
     * Resolve a live thread addressed by scope alone, without a participant.
     *
     * This makes no claim about who may read it. A host may restrict a shared
     * thread to admins only; authorization is the host's decision. A shared
     * conversation belonging to an agency should instead use forParticipant()
     * with that agency, because the agency is its participant.
     */
    public static function shared(string $scope, ?string $agent = null): self
    {
        return static::forAddress(SessionAddress::forParticipant(null, $scope, $agent));
    }

    /**
     * @return array<string, mixed>
     */
    protected static function addressFields(SessionAddress $address): array
    {
        if ($address->agent === null && ! $address->reference) {
            // Keep the published legacy query and create fields: these columns
            // exist before the optional named-address migration is installed.
            return [
                'participant_type' => $address->participantType,
                'participant_id' => $address->participantId,
                'scope' => $address->scope,
            ];
        }
        DatabaseAddressIndex::configured(static::query()->getModel()->getConnection());

        return [
            'participant_type' => $address->reference ? null : $address->participantType,
            'participant_id' => $address->reference ? null : $address->participantId,
            'participant_ref_type' => $address->reference ? $address->participantType : null,
            'participant_ref_id' => $address->reference ? $address->participantId : null,
            'scope' => $address->scope,
            'agent_id' => $address->agent,
        ];
    }

    /** @return Builder<self> */
    protected static function lookupAddress(SessionAddress $address): Builder
    {
        /** @var Builder<self> $query */
        $query = static::query()->where(static::addressFields($address))
            ->where('live_key', $address->threadKey())
            ->whereNull('retired_at')
            ->orderByDesc('id');

        return $query;
    }

    public static function forAddress(SessionAddress $address): self
    {
        $lookup = static::lookupAddress($address);
        /** @var self|null $live */
        $live = (clone $lookup)->first();
        if ($live !== null) {
            return $live;
        }

        try {
            // A savepoint keeps PostgreSQL's outer transaction usable after a
            // rejected INSERT. Lookup-only fields never enter the create data.
            return static::query()->withSavepointIfNeeded(function () use ($address): self {
                $thread = static::query()->getModel()->newInstance();
                // Trusted address fields are not mass-assignable request input.
                $thread->forceFill(array_filter(static::addressFields($address), fn (mixed $value): bool => $value !== null));
                $thread->save();

                return $thread;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Read the writer, not a replica. A locking read also sees the winner
            // inside an InnoDB REPEATABLE READ transaction instead of its old snapshot.
            /** @var self|null $winner */
            $winner = $lookup->useWritePdo()->lockForUpdate()->first();

            return $winner ?? throw $exception;
        }
    }

    /**
     * End this conversation without ending the record of it.
     *
     * The next {@see self::forParticipant()} at the same address returns a new,
     * empty thread. This one keeps every message it ever had, still readable,
     * still addressable by id — which is what separates "start a new chat" from
     * "delete my history", two things a single button is very often asked to
     * mean at once.
     *
     * Idempotent: retiring an already-retired thread keeps the original
     * timestamp, because the question the column answers is when the
     * conversation ENDED, not when someone last pressed the button.
     */
    public function retire(): self
    {
        if ($this->retired_at === null) {
            // `freshTimestamp()` rather than `now()`: the model's own clock,
            // typed as the Carbon the property declares, and the same instant
            // Eloquent would stamp `updated_at` with on this save.
            $this->retired_at = $this->freshTimestamp();
            $this->save();
        }

        return $this;
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /**
     * Record that this thread is a subagent's, run beneath another.
     *
     * Assigned directly rather than through `$fillable` for the same reason the
     * participant columns are not fillable: lineage decides which conversation
     * a run belongs to, and nothing reachable from request input should be able
     * to set it. The harness writes it; a host application never does.
     */
    public function linkBeneath(self $parent, string $rootRunId): self
    {
        $this->parent_thread_id = $parent->getKey();
        $this->root_run_id = $rootRunId;
        $this->save();

        return $this;
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parentThread(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_thread_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAddressedTo(Builder $query, Model|ParticipantRef $participant, ?string $scope = null, ?string $agent = null): Builder
    {
        $fields = static::addressFields(SessionAddress::forParticipant($participant, $scope ?? '', $agent));
        unset($fields['scope']);
        $query->where($fields);

        return $scope === null ? $query : $query->where('scope', $scope);
    }

    /**
     * The conversation so far, oldest first, after compaction.
     *
     * Yields rather than building an array: Prism materialises what it needs
     * for the payload, and this way a long history is paged out of the database
     * in chunks instead of every row being hydrated at once.
     *
     * COMPACTION SHORTENS THE VIEW, NEVER THE STORAGE. Every row stays where it
     * is; what changes is which of them are replayed to the model. That
     * separation is what makes the decision reversible — change the strategy and
     * the next turn sees a different window over the same unaltered history —
     * and it is why the thread can still be rendered whole for a human while
     * the model sees less.
     *
     * The default strategy replays everything, so this is exactly what it has
     * always been until an application chooses otherwise.
     *
     * A GENERATOR, not the relation. `$thread->messages()->count()` therefore
     * fails with "Call to undefined method Generator::count()" -- reach for
     * {@see self::storedMessages()} when you want the Eloquent relation to
     * count, paginate or query. Noted here because the error names Generator
     * and not this method, so it points at PHP rather than at the choice made
     * on this line; a consumer lost time to it.
     *
     * @return Generator<int, Message>
     */
    #[\Override]
    public function messages(): Generator
    {
        yield from $this->compacted(false);
    }

    /**
     * The conversation a run sends: messages(), with every call of the last
     * step that no result answers and no approval request names answered with
     * {@see ToolResultRuns::NO_RESULT}. A provider refuses a call that is not
     * answered in the very next message. The answer is made for the request
     * and never stored, so the application can still record the call's
     * result, which is then the one sent.
     *
     * @internal
     *
     * @return list<Message>
     */
    public function historyToSend(): array
    {
        return $this->readOnce(fn (): array => iterator_to_array($this->compacted(true), false));
    }

    /** @return Generator<int, Message> */
    private function compacted(bool $toSend): Generator
    {
        $strategy = $this->compactionStrategy();

        if ($strategy instanceof NoCompaction) {
            // The lazy path, kept intact for the default. Compaction has to
            // materialise the conversation — a strategy that counts, or looks
            // at the end, cannot work from a generator — and paying that on
            // every thread to support a strategy nobody selected would make the
            // common case worse to serve the uncommon one.
            yield from $this->replayed($toSend);

            return;
        }

        $messages = iterator_to_array($this->replayed($toSend), false);

        $outcome = app(ToolPairGuard::class)->enforce($strategy->compact($messages));

        if ($outcome->compacted()) {
            // Handed over BEFORE the turn is sent, so the detail is recoverable
            // by the very turn that lost it — an agent that calls a recall tool
            // in the same run finds what was just evicted. Doing this afterwards
            // would leave exactly one turn unable to see what it needed.
            //
            // A sink that fails must not take the turn down with it: the model
            // can still answer from what remains, and trading a degraded
            // conversation for no conversation is the wrong way round.
            // Resolved OUTSIDE the try, deliberately.
            //
            // A guard meant for a failing sink must not also swallow a
            // programming error here: that would let compaction evict messages
            // while storing nothing.
            $sink = app(EvictionSink::class);
            $scope = (string) $this->getKey();

            try {
                $sink->store($outcome->evicted, $scope);
            } catch (Throwable $failure) {
                report($failure);
            }
        }

        yield from $outcome->kept;
    }

    /**
     * The stored rows folded for replay, each result row the harness wrote
     * for a step placed with that step: its `harness_answers_step`
     * mark names the step's position. The mark itself is not replayed.
     *
     * @return Generator<int, Message>
     */
    private function replayed(bool $toSend): Generator
    {
        $asked = self::NOTHING_ASKED;
        $omit = $this->unreplayableRows(report: true)['omit'];
        $this->refuseMisPairedAnswers($omit);
        $messages = [];
        $positions = [];
        $marks = [];
        $additive = [];
        $interrupted = $this->interruptedCalls();
        $sentCalls = $this->replayedCallKeys($omit);
        ['results' => $replacedOutcomes, 'denials' => $denials, 'texts' => $texts, 'outcomes' => $outcomes] = $this->replacedOpenOutcomes($omit);
        $leftOut = $this->leftOutResults($omit, $replacedOutcomes);
        $stepsSeen = [];
        /** @var array<int, list<string>> $hostMayHaveRun by step position: its calls that may have run (see hostCallMayHaveRun()) */
        $hostMayHaveRun = [];
        $byResultCallId = ! PairingFormat::byName($this->replayProvider()) && $this->pairsByResultCallId();
        /** @var list<ToolCall> $stepCalls */
        $stepCalls = [];
        /** @var array<string, true> $itemIds the ids of the output items sent so far */
        $itemIds = [];
        foreach ($this->rows() as $stored) {
            $position = (int) $stored->position;
            $narrowed = null;
            $asked = self::askedWith($asked, $stored, isset($omit[$position]));
            if (isset($omit[$position])) {
                // A step marked unreplayable, and the rows answering its
                // calls, are never replayed (see recoverRepeatedIdSteps()),
                // nor is a step that is set aside (see copiesSetAside()).
                continue;
            }
            if (($journalled = self::journalledCall($stored)) !== null) {
                // A call written down before it ran, whose step was never
                // stored: it is sent as that call, and may have run.
                array_push($messages, ...$journalled);

                continue;
            }
            if (isset($interrupted[$position])) {
                // The call of a started row, or of a result that cannot be
                // read, that has no result of its own is replayed with one
                // result, interrupted, with the step.
                $messages[] = new ToolResultMessage($interrupted[$position]['results']);
                $marks[count($messages) - 1] = $interrupted[$position]['step'];
                $additive[spl_object_id($messages[count($messages) - 1])] = true;
            }
            if (($stored->type ?? null) === MessageMapper::TYPE_TOOL_RESULT && self::startedMark($stored) !== null) {
                // The row itself is never replayed.
                continue;
            }
            if (($stored->type ?? null) === MessageMapper::TYPE_TOOL_RESULT) {
                $row = MessageMapper::fromArray($stored->type, $stored->payload);
                if ($row instanceof ToolResultMessage && ! $this->answersACall($row, $sentCalls)) {
                    // A result that answers no call of a step that is sent
                    // pairs with nothing: it is left out, and stays stored.
                    event(new ResultRowIgnored($this->sessionKeyOrNull(), $position));

                    continue;
                }
                // A result that gives way to another of its call or to a refusal
                // (see replacedOpenOutcomes()), or whose call already has
                // another (see leftOutResults()), is not sent, and stays stored.
                $instead = ($replacedOutcomes[$position] ?? []) + array_fill_keys(array_keys($leftOut[$position] ?? []), false);
                if ($row instanceof ToolResultMessage && $instead !== []) {
                    $results = array_values(array_filter(array_replace(array_values($row->toolResults), $instead)));
                    $narrowed = new ToolResultMessage($results, $row->toolApprovalResponses);
                    if ($results === [] && $row->toolApprovalResponses === []) {
                        if (isset($leftOut[$position]) || ! self::writtenByHarness($stored)) {
                            event(new ResultRowIgnored($this->sessionKeyOrNull(), $position));
                        }

                        continue;
                    }
                }
            }
            $message = $narrowed ?? MessageMapper::fromArray($stored->type, $stored->payload);
            if ($message instanceof AssistantMessage && ($message->additionalContent[self::HOST_ROW] ?? null) !== true) {
                // Only the calls its raw blocks give it (see FallbackCalls).
                $message = FallbackCalls::served($message) ?? throw UnreplayableStoredContent::stored();
            }
            // A row the harness wrote is sent as stored or not at all: when
            // its provider content does not match its calls, nothing is sent
            // until the thread is recovered. A host's row is sent from its
            // own text and calls instead (see withOwnProviderContent()), and
            // is held to the same rule in that form, as recovery judges it.
            if ($message instanceof AssistantMessage && $this->unreplayableReason($message) === 'stored_content_mismatch') {
                throw UnreplayableStoredContent::stored();
            }
            if ($message instanceof AssistantMessage) {
                if (PairingFormat::byName($this->replayProvider())) {
                    StepCallIds::assertProviderRunIdentified($message, InvalidToolCallId::stored(...));
                    if ($this->unreplayableReason($message) === 'empty_call_id') {
                        throw InvalidToolCallId::stored();
                    }
                } else {
                    StepCallIds::assertIdentified($message, InvalidToolCallId::stored(...));
                }
            }
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $stepCalls = $message->toolCalls;
                $stepsSeen[$position] = $stepCalls;
                foreach ($message->toolApprovalRequests === [] ? [] : $stepCalls as $call) {
                    if ($this->hostCallMayHaveRun($message, $call, forWrite: false)) {
                        $hostMayHaveRun[$position][] = $call->id;
                    }
                }
            } elseif ($message instanceof ToolResultMessage && $byResultCallId) {
                $message = self::withBlankIdsNamed($message, $stepCalls);
            }
            if ($message instanceof ToolResultMessage) {
                $message = self::withDenialsRead(self::withDenialsNamed($message, $asked), $denials);
                $once = self::writtenByHarness($stored) && ! isset($stored->payload[self::ANSWERS_STEP]['read']) ? [] : $message->toolResults;
                foreach ($once as $result) {
                    if (! self::mayRepeat($result, $stored, $stepCalls, $outcomes[array_key_last($stepsSeen) ?? 0] ?? [])) {
                        ToolResultRuns::storedOnce($result);
                    }
                }
            }
            if (self::isTrusted($stored) && BlankTurns::isFlaggedBlank((string) $stored->type, $stored->payload)) {
                // Sent as the placeholder it was sent as in its own run.
                $message = BlankTurns::placeholder();
            }
            $messages[] = self::withOwnProviderContent(self::withoutSentItems($message, $itemIds));
            $positions[$position] = count($messages) - 1;
            if (! $message instanceof ToolResultMessage && ($noes = self::answersOf($stored)) !== []) {
                $messages[] = self::withDenialsRead(self::withDenialsNamed(new ToolResultMessage([], $noes), $asked), $denials);
            }
            if (($stored->payload[self::NEW_OUTCOMES] ?? null) === true) {
                $additive[spl_object_id($messages[count($messages) - 1])] = true;
            }
            $mark = $stored->payload[self::ANSWERS_STEP]['position'] ?? null;
            if (! is_int($mark) && $message instanceof ToolResultMessage && $message->toolApprovalResponses === []) {
                // The application's result for a call of an earlier step,
                // recorded after a later step: it is sent with its own step.
                $mark = $this->earlierStepNamed($message, $stepsSeen);
            }
            if (is_int($mark)) {
                $marks[count($messages) - 1] = $mark;
            }
        }
        $answers = [];
        foreach ($marks as $index => $position) {
            if (isset($positions[$position])) {
                $answers[$index] = $positions[$position];
            }
        }

        $mayHaveRun = [];
        if ($stepsSeen !== []) {
            $calls = $this->approvalsBeforeStartedRowsByStep();
            // The paused step's denials are still to be answered.
            $calls[array_key_last($stepsSeen)] = $this->approvalsToGiveAgain();
            foreach ($calls as $position => $callIds) {
                if (isset($positions[$position])) {
                    $mayHaveRun[$positions[$position]] = array_values($callIds);
                }
            }
        }

        foreach ($hostMayHaveRun as $position => $callIds) {
            if (isset($positions[$position])) {
                $mayHaveRun[$positions[$position]] = array_values(array_unique([...($mayHaveRun[$positions[$position]] ?? []), ...$callIds]));
            }
        }

        $read = [];
        foreach ($texts as $position => $ofCalls) {
            if (isset($positions[$position])) {
                $read[$positions[$position]] = $ofCalls;
            }
        }

        yield from ToolResultRuns::fold($messages, $answers, $additive, $toSend, $mayHaveRun, $read, PairingFormat::byName($this->replayProvider()));
    }

    /**
     * Whether a run may store a result of the application again beside those
     * it got: it has the id, the tool and the call id of a call of the step
     * that is answered, as it was stored, and that call has no outcome of
     * the harness. Any other one is read from its own row only.
     *
     * @param  list<ToolCall>  $calls  the calls of the step
     * @param  array<string, bool>  $outcomes  see settledCalls()
     */
    private static function mayRepeat(ToolResult $result, object $stored, array $calls, array $outcomes): bool
    {
        $named = array_filter($calls, static fn (ToolCall $call): bool => $call->id === $result->toolCallId && $call->name === $result->toolName
            && in_array($result->toolCallResultId, [$call->resultId, $call->resultId ?? $call->id], true));
        $entries = $stored->payload[self::AS_STORED] ?? $stored->payload['tool_results'] ?? [];
        $same = array_filter(is_array($entries) ? $entries : [], static fn (mixed $entry): bool => is_array($entry) && ($entry['result'] ?? null) === $result->result
            && [self::idText($entry['tool_call_id'] ?? null), $entry['tool_name'] ?? null, self::idText($entry['tool_call_result_id'] ?? null)] === [$result->toolCallId, $result->toolName, (string) $result->toolCallResultId]);
        $outcome = $outcomes[$result->toolCallId."\0".$result->toolName] ?? null;

        return $named !== [] && $same !== [] && ($outcome === null || ($outcome === false && is_string($stored->run_id ?? null)));
    }

    /**
     * A row the application recorded, without its OpenAI output items when
     * one of them has the id of an item sent before: a copy of a reply. A
     * provider refuses a request that holds an item id twice. The row is sent
     * from its own text and calls then. The ids that are sent are added to
     * `$sent`.
     *
     * @param  array<string, true>  $sent
     */
    private static function withoutSentItems(Message $message, array &$sent): Message
    {
        $items = $message instanceof AssistantMessage ? ($message->additionalContent['output_items'] ?? null) : null;
        if (! $message instanceof AssistantMessage || ! is_array($items)) {
            return $message;
        }
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== '') {
                $ids['id:'.$item['id']] = true;
            }
        }
        if (self::recordedByHost($message) && array_intersect_key($ids, $sent) !== []) {
            return new AssistantMessage($message->content, $message->toolCalls, array_diff_key($message->additionalContent, ['output_items' => true]), $message->toolApprovalRequests);
        }
        $sent += $ids;

        return $message;
    }

    /**
     * An assistant row, replayed with its provider content (OpenAI
     * `output_items`, Anthropic `content_blocks`) only when that content is
     * the row's own: its tool items are exactly the row's tool calls
     * (ids and names, as a multiset) and its text is the row's text. Core
     * sends the provider content in place of the row's text and calls, so a
     * host note or an edited copy carrying another step's content would send
     * that step's calls, unanswered, in every later request, and never send
     * the row's own text. Otherwise the provider content is dropped, and the
     * row is sent from its own text and tool calls. A row the harness records
     * from a provider response matches, and is replayed unchanged. A row a
     * host recorded (its {@see self::HOST_ROW} mark) that carries reasoning
     * is sent without any provider content and without reasoning.
     */
    private static function withOwnProviderContent(Message $message): Message
    {
        if (! $message instanceof AssistantMessage) {
            return $message;
        }
        $calls = array_map(static fn (ToolCall $call): string => strlen($call->id).':'.$call->id.'|'.$call->name, $message->toolCalls);
        sort($calls);
        $content = $message->additionalContent;
        $toolCalls = $message->toolCalls;
        $changed = false;
        $host = false;
        if (array_key_exists(LeftOutContent::MARK, $content)) {
            unset($content[LeftOutContent::MARK]);
            $changed = true;
        }
        if (array_key_exists(self::HOST_ROW, $content)) {
            $host = $content[self::HOST_ROW] === true;
            unset($content[self::HOST_ROW]);
            $changed = true;
            if ($host && self::carriesReasoning($content, $toolCalls)) {
                // Reasoning cannot be checked against the row (a signature,
                // an encrypted item): a host row's is another response's, and
                // would be sent twice. Its provider content goes entirely, and
                // its calls are sent without reasoning.
                foreach (['output_items', 'content_blocks', 'thinking', 'thinking_signature', 'thinking_blocks'] as $key) {
                    unset($content[$key]);
                }
                $toolCalls = array_map(static fn (ToolCall $call): ToolCall => new ToolCall($call->id, $call->name, $call->arguments(), $call->resultId), $toolCalls);
            }
        }

        $items = $content['output_items'] ?? null;
        if (is_array($items) && ! self::outputItemsAreOwn(array_values($items), $calls, $message->content)) {
            unset($content['output_items']);
            $changed = true;
        }
        $blocks = $content['content_blocks'] ?? null;
        if (is_array($blocks) && ! self::contentBlocksAreOwn(array_values($blocks), $calls, $message->content)) {
            unset($content['content_blocks']);
            $changed = true;
        }
        if ($host && $toolCalls !== [] && $message->content !== '' && ! isset($content['output_items']) && ! isset($content['content_blocks'])) {
            // A host row with no provider content: core sends it on OpenAI
            // as its calls, then its text, which parts each call from its
            // output. Its own items instead: its text, then its calls. A row
            // the harness recorded is never rewritten.
            $content['output_items'] = [
                ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $message->content]]],
                ...array_map(static fn (ToolCall $call): array => ['type' => 'function_call', 'id' => $call->id, 'call_id' => $call->resultId,
                    'name' => $call->name, 'arguments' => $call->argumentsAsJson()], array_values($toolCalls)),
            ];
            $changed = true;
        }

        return $changed ? new AssistantMessage($message->content, $toolCalls, $content, $message->toolApprovalRequests) : $message;
    }

    /**
     * Whether provider content carries reasoning that cannot be checked
     * against the row: OpenAI reasoning items, Anthropic thinking blocks or
     * thinking fields, or calls naming a reasoning item.
     *
     * @param  array<string, mixed>  $content
     * @param  array<array-key, ToolCall>  $toolCalls
     */
    private static function carriesReasoning(array $content, array $toolCalls): bool
    {
        foreach (['thinking', 'thinking_signature', 'thinking_blocks'] as $key) {
            if (! empty($content[$key])) {
                return true;
            }
        }
        foreach (is_array($content['output_items'] ?? null) ? $content['output_items'] : [] as $item) {
            if (is_array($item) && ($item['type'] ?? null) === 'reasoning') {
                return true;
            }
        }
        foreach (is_array($content['content_blocks'] ?? null) ? $content['content_blocks'] : [] as $block) {
            if (is_array($block) && in_array($block['type'] ?? null, ContentBlocks::THINKING_TYPES, true)) {
                return true;
            }
        }
        foreach ($toolCalls as $call) {
            if ($call->reasoningId !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether OpenAI output items are the row's own: their function calls
     * are the row's calls, no item answers a call, and their text is the
     * row's text as core reads it (the final answer, every message, or the
     * last message).
     *
     * @param  list<mixed>  $items
     * @param  list<string>  $calls  the row's calls, sorted
     */
    private static function outputItemsAreOwn(array $items, array $calls, string $text): bool
    {
        $tools = [];
        $texts = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                return false;
            }
            $type = $item['type'] ?? null;
            if ($type === 'function_call_output') {
                return false;
            }
            if ($type === 'function_call') {
                $id = (string) ($item['id'] ?? '');
                $tools[] = strlen($id).':'.$id.'|'.(string) ($item['name'] ?? '');
            }
            if ($type === 'message') {
                $part = '';
                foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $piece) {
                    if (is_array($piece) && ($piece['type'] ?? null) === 'output_text') {
                        $part .= (string) ($piece['text'] ?? '');
                    }
                }
                $texts[] = $part;
            }
        }
        sort($tools);
        if ($tools !== $calls) {
            return false;
        }
        $candidates = [implode('', $texts), OutputItems::text($items), OutputItems::finalMessageText($items)];

        return in_array($text, $candidates, true);
    }

    /**
     * Whether Anthropic content blocks are the row's own: the tool_use
     * blocks of the model that served the response are the row's calls, no
     * block answers a call, and the text blocks are the row's text.
     *
     * @param  list<mixed>  $blocks
     * @param  list<string>  $calls  the row's calls, sorted
     */
    private static function contentBlocksAreOwn(array $blocks, array $calls, string $text): bool
    {
        $texts = '';
        foreach ($blocks as $block) {
            if (! is_array($block) || ($block['type'] ?? null) === 'tool_result') {
                return false;
            }
            if (($block['type'] ?? null) === 'text') {
                $texts .= (string) ($block['text'] ?? '');
            }
        }
        $tools = [];
        /** @var array<int, array<string, mixed>> $serving */
        $serving = $blocks;
        foreach (ContentBlocks::servingBlocks($serving) as $block) {
            if (($block['type'] ?? null) === 'tool_use') {
                $id = (string) ($block['id'] ?? '');
                $tools[] = strlen($id).':'.$id.'|'.(string) ($block['name'] ?? '');
            }
        }
        sort($tools);

        return $tools === $calls && $texts === $text;
    }

    /**
     * The configured strategy, resolved per call.
     *
     * Per call rather than cached on the model, because a strategy is a
     * container binding an application may swap — in a test, or per mode — and
     * a thread holding the one that existed when it was hydrated would ignore
     * that silently.
     */
    private function compactionStrategy(): CompactionStrategy
    {
        return app(CompactionStrategy::class);
    }

    /**
     * Append messages to the end of the conversation.
     *
     * Made for `$response->messages`, which is the full exchange including the
     * tool calls and results from every step — so recording a turn is one call
     * and a conversation interrupted mid-tool-loop resumes where it stopped.
     *
     * `$runId` attributes each row to the run that produced it. Optional, and
     * null for anything written outside a run — but without it a parent and a
     * subagent writing into the same conversation are indistinguishable after
     * the fact, which makes a tree impossible to reconstruct from storage.
     *
     * A text or user row written HERE is written outside the run that owns
     * a paused step, whatever `$runId` says, and so supersedes that step.
     *The harness records its own runs' rows through
     * recordForRun().
     *
     * Whoever can write an assistant message with tool calls and approval
     * requests decides what a later approval runs. Never build such a message
     * from client input or from an imported transcript.
     *
     * @param  iterable<Message>  $messages
     * @param  list<string>|null  $toolNames  the actual offer, stored only beside pending approvals
     * @param  array{harness_steps_used: int, harness_steps_left: int}|null  $parked  the runtime's only: stored on the row a run parks on
     * @param  list<array{message: Message, approvals: list<string>}>  $endedByStart  the runtime's only: the result rows a runner start ended calls with
     *
     * @throws ApprovalNotPending when a denial names no question while the newest step waits for one
     */
    public function record(iterable $messages, ?string $runId = null, ?array $toolNames = null, ?array $parked = null, array $endedByStart = []): self
    {
        $messages = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        // The runtime's own record call, and only that one: claimed on entry,
        // so a record() an application makes while this write runs is outside,
        // whatever run id it names.
        $context = $runId === null ? null : InRunRecording::take($runId);
        if ($runId !== null && $context !== null) {
            return $this->recordOfRun($messages, $runId, $toolNames, is_int($context['answers'] ?? null) ? $context['answers'] : null, self::runFacts($context, $parked, $endedByStart));
        }
        if ($parked !== null || $endedByStart !== []) {
            throw new InvalidArgumentException('Only the harness runtime records a parked count or the rows a runner start ended calls with.');
        }
        // Each call, request, result and decision as the plain value it is
        // stored as, before anything reads it.
        $messages = HostValues::messages($messages);
        HostValues::assertSerialisable($messages);
        $messages = $this->readOnce(function () use ($messages): array {
            $messages = $this->withCallIdsGiven($this->withResultsNamed($this->withCallsNamed(self::markedAsHost($messages))));
            $this->refuseUnansweringResults($messages);
            $this->refuseDenialsOfNoQuestion($messages);

            return $messages;
        });

        return $this->recordRows($messages, $runId, $toolNames, outside: true);
    }

    /**
     * `$messages` with each result under the ids and the tool of the one call
     * it names, as a stored one is read (see entriesOf()). One that can mean
     * several calls stays as it is, and is refused as before.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    private function withCallsNamed(array $messages): array
    {
        $given = array_filter($messages, static fn (Message $message): bool => $message instanceof ToolResultMessage && $message->toolResults !== []);
        if ($given === []) {
            return $messages;
        }
        $rows = $this->allRows();
        $first = max([0, ...array_keys($rows)]) + 1;
        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage || isset($given[$index])) {
                $rows[$first + $index] = (object) ['position' => $first + $index, 'type' => MessageMapper::typeOf($message), 'payload' => MessageMapper::toArray($message)];
            }
        }
        $named = iterator_to_array(self::callsNamed($rows));
        foreach ($messages as $index => $message) {
            if (! $message instanceof ToolResultMessage || ! isset($given[$index])) {
                continue;
            }
            $results = array_values($message->toolResults);
            $entries = $named[$first + $index]->payload['tool_results'];
            if (count($entries) !== count($results)) {
                continue;
            }
            foreach ($results as $at => $result) {
                $entry = $entries[$at];
                if ($entry['result'] === $result->result && [$entry['tool_call_id'], $entry['tool_name'], $entry['tool_call_result_id']] !== [$result->toolCallId, $result->toolName, $result->toolCallResultId]) {
                    $results[$at] = new ToolResult((string) $entry['tool_call_id'], (string) $entry['tool_name'], $result->args, $result->result, $entry['tool_call_result_id'], $result->artifacts);
                }
            }
            if ($results !== array_values($message->toolResults)) {
                $messages[$index] = new ToolResultMessage($results, $message->toolApprovalResponses);
            }
        }

        return $messages;
    }

    /**
     * Refuse a denial whose id names no question of the conversation or of
     * `$messages`, with nothing written, while the newest step waits for an
     * answer: it would stop every call that waits (see denied()). One whose
     * id differs from that of a question only by characters nobody sees or by
     * case is taken and does. One that names a call by its call id is taken
     * and stops the calls that have it.
     *
     * @param  list<Message>  $messages
     *
     * @throws ApprovalNotPending
     */
    private function refuseDenialsOfNoQuestion(array $messages): void
    {
        $noes = $known = [];
        foreach ($messages as $message) {
            $known += $message instanceof AssistantMessage ? self::questionsOf($message) : [];
            foreach ($message instanceof ToolResultMessage ? $message->toolApprovalResponses : [] as $response) {
                $noes += $response->approved || EmptyCallId::is($response->approvalId) ? [] : [$response->approvalId => 'not_waiting'];
            }
        }
        if (($noes = array_diff_key($noes, $known)) === []) {
            return;
        }
        $asked = $this->questionsAsked($this->unreplayableRows()['omit']);
        // As the core compares the id of a no.
        $plain = static fn (int|string $id): string => strtolower(preg_replace('/['.ToolCallIdText::ENDS.']+/u', '', (string) $id) ?? (string) $id);
        $asks = array_map($plain, array_keys($asked['now']));
        $noes = array_filter(array_diff_key($noes, $asked['now'], $asked['before'], array_flip($asked['now']), array_flip(array_filter($asked['calls'], is_string(...)))),
            static fn (int|string $id): bool => ! in_array($plain($id), $asks, true) && self::alikeAsNumbers((string) $id, $asked['now']) === [], ARRAY_FILTER_USE_KEY);
        if ($noes !== [] && array_filter($this->approvalStates(), static fn (array $states): bool => $states[count($states) - 1]['last'] && in_array($states[count($states) - 1]['state'], ['open', 'partly_started'], true)) !== []) {
            throw ApprovalNotPending::refused($noes, []);
        }
    }

    /**
     * `$messages` with each result whose id names no call given the id of the
     * one call it can be for, on formats that pair results by tool name. That
     * is the one open call of its tool in the newest step that nobody
     * refused. One of several, or none in the conversation, is refused, as
     * the approved call would run beside it.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     *
     * @throws UnresolvedToolResult
     */
    private function withResultsNamed(array $messages): array
    {
        if (! PairingFormat::byName($this->replayProvider()) || array_filter($messages, static fn (Message $message): bool => $message instanceof AssistantMessage && $message->toolCalls !== []) !== []) {
            return $messages;
        }
        $steps = null;
        // One of these results takes a call: a second one cannot.
        $taken = [];
        foreach ($messages as $message) {
            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                $taken[$result->toolCallId] = true;
            }
        }
        foreach ($messages as $at => $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }
            $results = array_values($message->toolResults);
            foreach ($results as $index => $result) {
                $steps ??= iterator_to_array($this->stepsNewestFirst(), false);
                $known = array_merge(...array_map(static fn (array $step): array => array_map(static fn (ToolCall|ToolResult $one): string => $one instanceof ToolCall ? $one->id : $one->toolCallId, [...$step['assistant']->toolCalls, ...$step['results']]), $steps));
                $ofTool = static fn (ToolCall $call): bool => $call->name === $result->toolName;
                if (in_array($result->toolCallId, $known, true) || array_filter($steps, static fn (array $step): bool => array_filter($step['assistant']->toolCalls, $ofTool) !== []) === []) {
                    continue;
                }
                // A call that holds only the harness's own text can still take it,
                // one a person refused cannot.
                $standing = $this->recordedDecisions();
                $asked = static fn (array $step, ToolCall $call): array => array_keys(self::questionsOf($step['assistant']), $call->id, true);
                $open = array_map(fn (array $step): array => array_values(array_filter(
                    $this->callsWithoutResult($step['assistant']->toolCalls, array_filter($step['results'], static fn (ToolResult $one): bool => ! in_array($one->result, [self::REPLACED_REASON, self::INTERRUPTED_RESULT, self::EARLIER_INTERRUPTED_RESULT], true))),
                    static fn (ToolCall $call): bool => $ofTool($call) && array_intersect($asked($step, $call), array_keys($standing, false, true)) === [],
                )), $steps);
                $takes = $open[0];
                if (array_filter($takes, static fn (ToolCall $call): bool => array_diff($asked($steps[0], $call), array_keys($standing)) !== []) !== []) {
                    // Refused as one that is still waiting (see refuseResultsNamingNoOpenCall()).
                    continue;
                }
                $open = array_map(static fn (array $calls): array => array_values(array_filter($calls, static fn (ToolCall $call): bool => ! isset($taken[$call->id]))), $open);
                $takes = $open[0];
                if (count($takes) > 1 || array_filter($open) === []) {
                    throw UnresolvedToolResult::recorded();
                }
                if (count($takes) === 1) {
                    $taken[$takes[0]->id] = true;
                    $results[$index] = new ToolResult($takes[0]->id, $result->toolName, $result->args, $result->result, $takes[0]->resultId, $result->artifacts);
                    $messages[$at] = new ToolResultMessage($results, $message->toolApprovalResponses);
                }
            }
        }

        return $messages;
    }

    /**
     * `$messages` with each result that has no call id given that of its
     * call, on the format that pairs results by call id: of the one stored
     * call that has the result's id as its own. Where several calls have the
     * id, one of them as its call id or not, or where the call has no call
     * id or is of a step that is left out (see unreplayableRows()), the
     * result stays as it is, and is treated as before.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    private function withCallIdsGiven(array $messages): array
    {
        if (! $this->pairsByResultCallId() || array_filter($messages, static fn (Message $message): bool => $message instanceof AssistantMessage && $message->toolCalls !== []) !== []) {
            return $messages;
        }
        $calls = null;
        foreach ($messages as $at => $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }
            $results = array_values($message->toolResults);
            foreach ($results as $index => $result) {
                if ($result->toolCallResultId !== null || EmptyCallId::is($result->toolCallId)) {
                    continue;
                }
                if ($calls === null) {
                    $calls = [];
                    $omit = $this->unreplayableRows()['omit'];
                    foreach ($this->rows([MessageMapper::TYPE_ASSISTANT]) as $stored) {
                        $step = self::storedMessage($stored);
                        foreach ($step instanceof AssistantMessage ? $step->toolCalls : [] as $call) {
                            $calls[] = [$call, isset($omit[(int) $stored->position])];
                        }
                    }
                }
                $named = array_values(array_filter($calls, static fn (array $one): bool => in_array($result->toolCallId, [$one[0]->id, $one[0]->resultId], true)));
                if (count($named) !== 1 || $named[0][1] || $named[0][0]->id !== $result->toolCallId || EmptyCallId::is($named[0][0]->resultId)) {
                    continue;
                }
                $results[$index] = new ToolResult($result->toolCallId, $result->toolName, $result->args, $result->result, $named[0][0]->resultId, $result->artifacts);
            }
            if ($results !== array_values($message->toolResults)) {
                $messages[$at] = new ToolResultMessage($results, $message->toolApprovalResponses);
            }
        }

        return $messages;
    }

    /**
     * Record the decisions a person gave through the session, marked as the
     * harness's own (see approvalsBeforeStartedRows()).
     *
     * @internal The session's decide() and approve() only.
     *
     * @param  array{key: string, token: string}|null  $lease  the lease the write needs: once it lapsed, nothing is written
     */
    public function recordDecisions(ToolResultMessage $decisions, ?string $runId = null, ?array $lease = null): self
    {
        return $this->recordRows([$decisions], $runId, null, outside: true, decisions: true, facts: $lease === null ? null : self::runFacts(null, lease: $lease));
    }

    /**
     * Refuse rows to record when a tool result row among them answers no
     * call of the conversation (see answersACall()), or a call that a row
     * before it among them has answered, with nothing written.
     *
     * @param  list<Message>  $messages
     *
     * @throws UnresolvedToolResult
     * @throws DuplicateToolCallId
     */
    private function refuseUnansweringResults(array $messages): void
    {
        $calls = null;
        $reused = null;
        $given = [];
        foreach ($messages as $message) {
            // Where results pair by name a later step can use a call id again:
            // a result behind it is for that step.
            foreach ($message instanceof AssistantMessage ? $message->toolCalls : [] as $call) {
                unset($given['id:'.$call->id], $given['key:'.($call->resultId ?? $call->id)]);
            }
            if ($message instanceof AssistantMessage && $message->toolCalls !== [] && ! PairingFormat::byName($this->replayProvider())) {
                $keys = array_map(fn (ToolCall $call): string => $this->pairingKey($call), $message->toolCalls);
                $session = $this->sessionKeyOrNull();
                if ($session !== null && array_intersect_key(array_flip($keys), Session::runningCalls($session)) !== []) {
                    throw DuplicateToolCallId::reusedRunningCall();
                }
                $reused ??= $this->sentCallKeys();
                if (array_intersect_key(array_flip($keys), $reused) !== []) {
                    throw DuplicateToolCallId::reusedAcrossSteps();
                }
                $reused += array_fill_keys($keys, true);
            }
            if ($message instanceof AssistantMessage) {
                $calls ??= $this->replayedCallKeys($this->unreplayableRows()['omit']);
                $calls = self::withCallKeys($calls, $message);
            }
            if ($message instanceof ToolResultMessage) {
                $this->refuseResultsNamingNoOpenCall($message);
            }
            if ($message instanceof ToolResultMessage && ! $this->answersACall($message, $calls ??= $this->replayedCallKeys($this->unreplayableRows()['omit']))) {
                throw UnresolvedToolResult::recorded();
            }
            if ($message instanceof ToolResultMessage) {
                $names = self::callsNamedBy($message);
                if (array_intersect_key($names, $given) !== []) {
                    throw DuplicateToolCallId::answeredTwice();
                }
                $given += $names;
            }
        }
    }

    /**
     * The ids the results of `$row` name their calls by, each kind apart.
     *
     * @return array<string, true>
     */
    private static function callsNamedBy(ToolResultMessage $row): array
    {
        $names = [];
        foreach ($row->toolResults as $result) {
            if (! EmptyCallId::is($result->toolCallId)) {
                $names['id:'.$result->toolCallId] = true;
            }
            if ($result->toolCallResultId !== null && ! EmptyCallId::is($result->toolCallResultId)) {
                $names['key:'.$result->toolCallResultId] = true;
            }
        }

        return $names;
    }

    /**
     * Refuse a host result, writing nothing, when on OpenAI's Responses
     * format its two ids name different calls or it has no call id
     * (unresolved_tool_result); when it names a call whose approval is still
     * pending, whatever its ids (approval_pending); or when it names a call
     * that already has an outcome (duplicate_tool_call_id). The result of an
     * approved call is taken: the application may have run it itself.
     *
     * @throws UnresolvedToolResult
     * @throws ApprovalPending
     * @throws DuplicateToolCallId
     */
    private function refuseResultsNamingNoOpenCall(ToolResultMessage $message): void
    {
        if ($message->toolResults === []) {
            return;
        }
        $omit = $this->unreplayableRows()['omit'];
        $byResultCallId = $this->pairsByResultCallId();
        $byName = PairingFormat::byName($this->replayProvider());
        $calls = [];
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT]) as $stored) {
            $step = isset($omit[(int) $stored->position]) ? null : self::storedMessage($stored);
            if ($step instanceof AssistantMessage) {
                foreach ($step->toolCalls as $call) {
                    $calls[$call->id] ??= $call;
                }
            }
        }
        if ($byResultCallId) {
            foreach ($message->toolResults as $result) {
                $named = EmptyCallId::is($result->toolCallId) ? null : ($calls[$result->toolCallId] ?? null);
                if ($named !== null && $result->toolCallResultId !== null && $result->toolCallResultId !== ($named->resultId ?? $named->id)) {
                    throw UnresolvedToolResult::recorded();
                }
            }
        }
        $step = $this->resolvableStep();
        if ($step !== null) {
            $decided = array_fill_keys($this->answeredApprovalIds(), true);
            $open = $this->callsWithoutResult($step['assistant']->toolCalls, $step['results']);
            // Where the step's ids do not say which call is meant, a yes
            // settles none of them.
            $clear = ! StepCallIds::repeat($step['assistant']) && ! $this->stepHasEmptyCallId($step['assistant']);
            $standing = $clear ? $this->recordedDecisions() : [];
            foreach ($step['assistant']->toolApprovalRequests as $request) {
                if (isset($decided[$request->approvalId]) || ($standing[$request->approvalId] ?? false)) {
                    continue;
                }
                foreach ($open as $call) {
                    if ($call->id !== $request->toolCallId) {
                        continue;
                    }
                    foreach ($message->toolResults as $result) {
                        if ($result->toolCallId === $call->id
                            || ($result->toolCallResultId !== null && $result->toolCallResultId === ($call->resultId ?? $call->id))
                            || ($byName && $result->toolName === $call->name)) {
                            throw ApprovalPending::forCall($call->name);
                        }
                    }
                }
            }
        }
        if ($byResultCallId) {
            foreach ($message->toolResults as $result) {
                if ($result->toolCallResultId === null && ! EmptyCallId::is($result->toolCallId) && isset($calls[$result->toolCallId])) {
                    throw UnresolvedToolResult::recorded();
                }
            }
        }
        $answered = [];
        $open = $this->openOutcomes($omit);
        // Where results pair by name a later step may reuse a call id: a
        // result given now answers the newest step with its id, and only that
        // step's results make it a second answer.
        $steps = $byName ? $this->stepsByCallId($omit) : [];
        foreach ($this->rows([MessageMapper::TYPE_TOOL_RESULT]) as $stored) {
            $row = isset($omit[(int) $stored->position]) ? null : self::storedMessage($stored);
            foreach ($row instanceof ToolResultMessage ? array_values($row->toolResults) : [] as $index => $result) {
                if (isset($open[(int) $stored->position][$index])) {
                    // No outcome: an earlier version stored it for a call
                    // whose result it did not have.
                    continue;
                }
                $answers = $stored->payload[self::ANSWERS_STEP]['position'] ?? (int) $stored->position;
                if ($answers < max([0, ...($steps[$result->toolCallId] ?? [])])) {
                    continue;
                }
                if (! EmptyCallId::is($result->toolCallId)) {
                    $answered['id:'.$result->toolCallId] = true;
                }
                if ($result->toolCallResultId !== null && ! EmptyCallId::is($result->toolCallResultId)) {
                    $answered['key:'.$result->toolCallResultId] = true;
                }
            }
        }
        foreach ($message->toolResults as $result) {
            if ((! EmptyCallId::is($result->toolCallId) && isset($answered['id:'.$result->toolCallId]))
                || ($result->toolCallResultId !== null && isset($answered['key:'.$result->toolCallResultId]))) {
                throw DuplicateToolCallId::answeredTwice();
            }
        }
    }

    /**
     * The key the conversation's format pairs a call's result by: its call
     * id (its result id when it has one) where results pair across the whole
     * request (see PairingFormat::byCallIdAcrossRequest()), its id otherwise.
     *
     * @internal
     */
    public function pairingKey(ToolCall $call): string
    {
        return 'id:'.(PairingFormat::byCallIdAcrossRequest($this->replayProvider()) ? ($call->resultId ?? $call->id) : $call->id);
    }

    /**
     * The pairing keys (see pairingKey()) of the calls of every stored step
     * a request sends. None on a format that pairs results by name.
     *
     * @internal
     *
     * @return array<string, true>
     */
    public function sentCallKeys(): array
    {
        if (! $this->sharing()) {
            return $this->readOnce($this->sentCallKeys(...));
        }
        if (PairingFormat::byName($this->replayProvider())) {
            return [];
        }
        $omit = $this->unreplayableRows()['omit'];
        $keys = [];
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT]) as $stored) {
            $message = isset($omit[(int) $stored->position]) ? null : self::storedMessage($stored);
            foreach ($message instanceof AssistantMessage ? self::sentForm($message)->toolCalls : [] as $call) {
                $keys[$this->pairingKey($call)] = true;
            }
        }

        return $keys;
    }

    /**
     * Every id a stored call or result has, also in a row no request replays.
     *
     * @internal
     *
     * @return list<string>
     */
    public function heldCallIds(): array
    {
        $ids = [];
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT, MessageMapper::TYPE_TOOL_RESULT]) as $stored) {
            $payload = is_array($stored->payload ?? null) ? $stored->payload : [];
            foreach (['tool_calls' => ['id', 'result_id'], 'tool_results' => ['tool_call_id', 'tool_call_result_id']] as $list => $keys) {
                foreach (is_array($payload[$list] ?? null) ? $payload[$list] : [] as $entry) {
                    foreach ($keys as $key) {
                        if (is_array($entry) && is_string($entry[$key] ?? null)) {
                            $ids[] = $entry[$key];
                        }
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Refuse a provider's steps, before any of their rows is written, when
     * one of their calls reuses the call id of an earlier step's call: of a
     * step the conversation holds, or of one before it in `$messages`.
     *
     * @internal
     *
     * @param  list<mixed>  $messages
     *
     * @throws DuplicateToolCallId
     */
    public function refuseReusedCallIds(array $messages): void
    {
        $steps = array_filter($messages, static fn (mixed $message): bool => $message instanceof AssistantMessage && $message->toolCalls !== []);
        if ($steps === [] || PairingFormat::byName($this->replayProvider())) {
            return;
        }
        $earlier = $this->sentCallKeys();
        foreach ($steps as $step) {
            $keys = array_fill_keys(array_map(fn (ToolCall $call): string => $this->pairingKey($call), $step->toolCalls), true);
            if (array_intersect_key($keys, $earlier) !== []) {
                throw DuplicateToolCallId::reusedByProviderStep();
            }
            $earlier += $keys;
        }
    }

    /**
     * The keys a result can answer a call of a sent step by: on formats that
     * pair results by name, each call's name; otherwise each call's id and
     * result id.
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     * @return array<string, true>
     */
    private function replayedCallKeys(array $omit): array
    {
        $keys = [];
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT]) as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            $message = self::storedMessage($stored);
            if ($message instanceof AssistantMessage) {
                $served = ($message->additionalContent[self::HOST_ROW] ?? null) === true ? $message : (FallbackCalls::served($message) ?? $message);
                $keys = self::withCallKeys($keys, $served);
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, true>  $keys
     * @return array<string, true>
     */
    private static function withCallKeys(array $keys, AssistantMessage $step): array
    {
        foreach ($step->toolCalls as $call) {
            $keys['name:'.$call->name] = true;
            $keys['id:'.$call->id] = true;
            if ($call->resultId !== null) {
                $keys['id:'.$call->resultId] = true;
            }
            // The call's own pair, for formats that pair results by result id
            // (see resultNamesCall()): its pairing key, and that key with its id.
            $key = $call->resultId ?? $call->id;
            $keys['key:'.strlen($key).':'.$key] = true;
            $keys['pair:'.strlen($key).':'.$key.'|'.$call->id] = true;
        }

        return $keys;
    }

    /**
     * Whether a tool result row answers a call: it carries a decision, has
     * no results, or one of its results names a call by the key the format
     * pairs results by.
     *
     * @param  array<string, true>  $keys  see replayedCallKeys()
     */
    private function answersACall(ToolResultMessage $row, array $keys): bool
    {
        if ($row->toolResults === [] || $row->toolApprovalResponses !== []) {
            return true;
        }
        $byName = PairingFormat::byName($this->replayProvider());
        $byResultCallId = ! $byName && $this->pairsByResultCallId();
        foreach ($row->toolResults as $result) {
            if ($byResultCallId) {
                // Both ids must name the same call, or the call id is blank
                // and the result id names it (see resultNamesCall()).
                $rid = $result->toolCallResultId;
                if ($rid !== null && (isset($keys['pair:'.strlen($rid).':'.$rid.'|'.$result->toolCallId])
                    || (EmptyCallId::is($result->toolCallId) && isset($keys['key:'.strlen($rid).':'.$rid])))) {
                    return true;
                }

                continue;
            }
            if ($byName ? isset($keys['name:'.$result->toolName])
                : (isset($keys['id:'.$result->toolCallId]) || ($result->toolCallResultId !== null && isset($keys['id:'.$result->toolCallResultId])))) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$messages`, each assistant row carrying the host mark beside its
     * provider content, so its replay can tell it from a row the harness
     * recorded from a provider response.
     *
     * @param  iterable<Message>  $messages
     * @return list<Message>
     */
    private static function markedAsHost(iterable $messages): array
    {
        return array_map(
            static fn (Message $message): Message => $message instanceof AssistantMessage
                ? new AssistantMessage($message->content, $message->toolCalls, [...$message->additionalContent, self::HOST_ROW => true], $message->toolApprovalRequests)
                : $message,
            is_array($messages) ? array_values($messages) : iterator_to_array($messages, false),
        );
    }

    /** The additional-content key marking an assistant row a host recorded through record(). Never sent. */
    public const HOST_ROW = 'harness_host_row';

    /**
     * Append the rows a harness run wrote, attributed to `$runId`. Its text
     * and user rows never supersede a paused step: the run that resolves a
     * step writes them. A later tool-call step always does.
     * Called from inside a tool that is running, it writes as that run, and
     * its result rows carry the harness's own mark.
     *
     * @internal The harness's own turns only.
     *
     * @param  iterable<Message>  $messages
     * @param  list<string>|null  $toolNames
     */
    public function recordForRun(iterable $messages, string $runId, ?array $toolNames = null, ?int $answers = null): self
    {
        return $this->recordOfRun($messages, $runId, $toolNames, $answers, self::runFacts(InRunRecording::take($runId)));
    }

    /**
     * @param  iterable<Message>  $messages
     * @param  list<string>|null  $toolNames
     * @param  array<string, mixed>  $facts  see runFacts()
     */
    private function recordOfRun(iterable $messages, string $runId, ?array $toolNames, ?int $answers, array $facts): self
    {
        // Only the run that holds this thread's session writes as a run: from
        // anywhere else this is an ordinary record(), with its lock and its
        // replaced denials.
        $key = $this->sessionKeyOrNull();
        if ($key === null) {
            // A shared thread has no session, so no run holds it: the
            // harness's own runs write it here, unmarked.
            return $this->recordRows(ToolResultRuns::withoutUnstored($messages), $runId, $toolNames, outside: true, facts: $facts);
        }
        if (! Session::holdsLock($key) && ! $facts['trusted']) {
            // Not the run that holds the session: a host's write, marked as
            // record() marks it.
            return $this->recordRows(self::markedAsHost($messages), $runId, $toolNames, outside: true);
        }

        return $this->recordRows(ToolResultRuns::withoutUnstored($messages), $runId, $toolNames, outside: false, answers: $answers, facts: $facts);
    }

    /**
     * The outcomes the harness stored for a call whose result it did not
     * have, by row position and index of the result: the exact text of this
     * or an earlier version, on a row of new outcomes naming the step it answers, or
     * the same outcome restated by another harness row that names the step.
     * Its own "a later step replaced it" text counts too, on a replaced row
     * of new outcomes and on each other harness row that repeats it for the
     * step. A replaced row that names no step answers the newest earlier step
     * with the call. Only these may give way to the application's result: a
     * recorded run, a person's decision, an approval not settled and the
     * "not offered" text never do. The application's record() never writes
     * those keys, so its own result is never one of these.
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     * @return array<int, array<int, ToolResult>>
     */
    private function openOutcomes(array $omit): array
    {
        $found = [];
        $new = [];
        $steps = null;
        foreach ($this->rows([MessageMapper::TYPE_TOOL_RESULT]) as $stored) {
            $position = (int) $stored->position;
            $payload = $stored->payload ?? null;
            $step = is_array($payload) ? ($payload[self::ANSWERS_STEP]['position'] ?? null) : null;
            // The harness's own "a later step replaced it" for a call of a
            // superseded step: it says the call was not run because it had no
            // result, so the application's real result may still take its
            // place. One written while a host's row was recorded names no
            // step: it answers the newest earlier step with the call. One
            // that names its step answers that step.
            $replaced = is_array($payload) && isset($payload[self::REPLACED_MARK]) && ($payload[self::NEW_OUTCOMES] ?? null) === true;
            $row = isset($omit[$position]) || (! is_int($step) && ! $replaced) ? null : self::storedMessage($stored);
            foreach ($row instanceof ToolResultMessage ? array_values($row->toolResults) : [] as $index => $result) {
                $answers = $step;
                if (! is_int($answers)) {
                    $steps ??= $this->stepsByCallId($omit);
                    $answers = max([0, ...array_filter($steps[$result->toolCallId] ?? [], static fn (int $at): bool => $at < $position)]);
                    if ($answers === 0) {
                        continue;
                    }
                }
                $call = json_encode([$answers, $result->toolCallId, $result->toolCallResultId, $result->toolName], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                if (! in_array($result->result, [self::INTERRUPTED_RESULT, self::EARLIER_INTERRUPTED_RESULT, self::REPLACED_REASON], true)) {
                    continue;
                }
                $found[$call][$position][$index] = $result;
                // Recovery's row for the step before the ones it leaves out
                // carries the replaced mark in place of new outcomes.
                // "A later step replaced it" gives way only where such a
                // replaced row says it: another row of the step repeats it.
                if ($replaced || ($result->result !== self::REPLACED_REASON && (($payload[self::NEW_OUTCOMES] ?? null) === true || isset($payload[self::REPLACED_MARK])))) {
                    $new[$call] = true;
                }
            }
        }
        $open = [];
        foreach (array_intersect_key($found, $new) as $rows) {
            foreach ($rows as $position => $results) {
                $open[$position] = ($open[$position] ?? []) + $results;
            }
        }

        return $open;
    }

    /**
     * The positions of the steps with a call of each id, ascending.
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     * @return array<string, list<int>>
     */
    private function stepsByCallId(array $omit): array
    {
        $steps = [];
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT]) as $stored) {
            $position = (int) $stored->position;
            $step = isset($omit[$position]) ? null : self::storedMessage($stored);
            foreach ($step instanceof AssistantMessage ? $step->toolCalls : [] as $call) {
                $steps[$call->id][] = $position;
            }
        }

        return $steps;
    }

    /**
     * The open outcomes (see openOutcomes()) of calls the application has
     * since recorded a result for: they are not sent, and stay stored. They
     * are added to what settledCalls() gives.
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     * @return array{results: array<int, array<int, ToolResult|false>>, denials: array<array-key, string>, texts: array<int, array<array-key, string>>, outcomes: array<int, array<string, bool>>}
     */
    private function replacedOpenOutcomes(array $omit): array
    {
        $open = $this->openOutcomes($omit);
        $settled = $this->settledCalls($omit, $open);
        if ($open === []) {
            return $settled;
        }
        $recorded = [];
        $first = min(array_keys($open));
        foreach ($this->rows() as $stored) {
            $position = (int) $stored->position;
            if ($position <= $first || $stored->type !== MessageMapper::TYPE_TOOL_RESULT) {
                continue;
            }
            $payload = $stored->payload ?? null;
            $row = isset($omit[$position]) || (is_array($payload) && array_key_exists(self::ANSWERS_STEP, $payload)) ? null : self::storedMessage($stored);
            foreach (array_diff_key($row instanceof ToolResultMessage ? array_values($row->toolResults) : [], $settled['results'][$position] ?? []) as $result) {
                $recorded[] = [$position, $result];
            }
        }
        $byResultCallId = $this->pairsByResultCallId();
        $steps = $this->stepsByCallId($omit);
        $kept = null;
        foreach ($open as $position => $results) {
            foreach (array_diff_key($results, $settled['results'][$position] ?? []) as $index => $outcome) {
                // Up to the next step that reuses the call's id, if one does.
                $next = min([PHP_INT_MAX, ...array_filter($steps[$outcome->toolCallId] ?? [], static fn (int $step): bool => $step > $position)]);
                foreach ($recorded as [$at, $result]) {
                    if ($at > $position && $at < $next && $result->toolName === $outcome->toolName
                        && self::resultNamesCall($result, new ToolCall($outcome->toolCallId, $outcome->toolName, [], $outcome->toolCallResultId), $byResultCallId)) {
                        $settled['results'][$position][$index] = false;

                        break;
                    }
                }
                if ($outcome->result === self::REPLACED_REASON && ! isset($settled['results'][$position][$index]) && (($kept ??= $this->resultsKept())[$position][$outcome->toolCallId."\0".$outcome->toolName] ?? false)) {
                    $settled['results'][$position][$index] = new ToolResult($outcome->toolCallId, $outcome->toolName, $outcome->args, self::INTERRUPTED_RESULT, $outcome->toolCallResultId);
                }
            }
        }

        return $settled;
    }

    /**
     * By the position of a row, and by the id and tool of each of its calls or
     * results: whether the next row with both holds the application's result.
     * Not when that row is a step with such a call: then the result can be for
     * that one. Read once, however many outcomes ask.
     *
     * @return array<int, array<string, bool>>
     */
    private function resultsKept(): array
    {
        return $this->once('results kept', function (): array {
            $kept = $next = [];
            foreach ($this->rows(newestFirst: true) as $stored) {
                $row = self::storedMessage($stored);
                $names = match (true) {
                    $row instanceof AssistantMessage => array_map(static fn (ToolCall $call): string => $call->id."\0".$call->name, $row->toolCalls),
                    $row instanceof ToolResultMessage => array_map(static fn (ToolResult $result): string => $result->toolCallId."\0".$result->toolName, $row->toolResults),
                    default => [],
                };
                $outcome = $row instanceof ToolResultMessage && self::writtenByHarness($stored);
                foreach ($names as $name) {
                    $kept[(int) $stored->position][$name] = $next[$name] ?? false;
                }
                foreach ($outcome ? [] : $names as $name) {
                    $next[$name] = $row instanceof ToolResultMessage;
                }
            }

            return $kept;
        });
    }

    /** Whether the harness wrote this row for a step: no public record() path writes these keys. */
    private static function writtenByHarness(mixed $stored): bool
    {
        $payload = is_object($stored) ? ($stored->payload ?? null) : null;

        return is_array($payload) && (is_int($payload[self::ANSWERS_STEP]['position'] ?? null) || isset($payload[self::REPLACED_MARK]));
    }

    /**
     * What a request says of the calls whose outcome the stored rows settle.
     *
     * A call a person refused before it could start reads the refusal. A
     * result the application stored after the refusal is not sent; one stored
     * before it stays. When an earlier version stored an approval before the
     * refusal, and nothing shows whether the call started, the application's
     * result is sent; without one, the call reads that it may have run, with
     * the person's reason. A result the harness stored for a call it ran is
     * the call's only one. A result belongs to the step its row names, else to
     * the newest step before it with a call of its id and tool, unless it is
     * left out (see withoutUnplacedResults()). Nothing stored is changed.
     *
     * `results` holds what is sent for a stored result, by its row's position
     * and its index, or false for nothing; `denials` what a denial reads, by
     * approval id; `texts` what a call without a result reads, by its step's
     * position and its id; `outcomes` the calls with a result the harness
     * stored, by their step's position, their id and their tool, or false
     * where only a run is named, as 0.26.9 stored it.
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     * @param  array<int, array<int, ToolResult>>  $open  see openOutcomes()
     * @return array{results: array<int, array<int, ToolResult|false>>, denials: array<array-key, string>, texts: array<int, array<array-key, string>>, outcomes: array<int, array<string, bool>>}
     */
    private function settledCalls(array $omit, array $open): array
    {
        $settled = ['results' => [], 'denials' => [], 'texts' => [], 'outcomes' => []];
        $steps = $newest = $given = $questions = $answers = $started = $last = $earlier = [];
        $asked = self::NOTHING_ASKED;
        $byResultCallId = $this->pairsByResultCallId();
        $byName = PairingFormat::byName($this->replayProvider());
        $at = 0;
        foreach ($this->rows() as $stored) {
            $position = (int) $stored->position;
            $asked = self::askedWith($asked, $stored, isset($omit[$position]));
            if (isset($omit[$position])) {
                continue;
            }
            foreach (self::startedMarks($stored) as $start) {
                $of = $start['step'] ?: $at;
                foreach (isset($steps[$of]) ? self::startedCalls($start, $steps[$of][2]) : [] as $call) {
                    $started[$of][$call->id] = true;
                }
            }
            if (($stored->type ?? null) === MessageMapper::TYPE_TOOL_RESULT && self::startedMark($stored) !== null) {
                continue;
            }
            $row = self::storedMessage($stored);
            $records = ($stored->payload[self::RECORDS_STARTS] ?? null) === true;
            if ($row instanceof AssistantMessage) {
                $row = self::recordedByHost($row) ? $row : (FallbackCalls::served($row) ?? $row);
                if ($row->toolCalls !== []) {
                    [$at, $last] = [$position, array_values($row->toolCalls)];
                    $steps[$at] = [$records, [], $row];
                    foreach ($last as $call) {
                        $steps[$at][1][$call->id."\0".$call->name][] = $call;
                        $newest[$call->id."\0".$call->name] = $at;
                    }
                }
                foreach ($row->toolApprovalRequests as $request) {
                    $questions[$at][$request->toolCallId][] = $request->approvalId;
                }
            }
            foreach (self::withDenialsNamed($row instanceof ToolResultMessage ? $row : new ToolResultMessage([], self::answersOf($stored)), $asked)->toolApprovalResponses as $answer) {
                $answers[$answer->approvalId][] = [$position, $answer, $records];
            }
            if (! $row instanceof ToolResultMessage) {
                continue;
            }
            $harness = self::writtenByHarness($stored) && ! isset($stored->payload[self::ANSWERS_STEP]['read']);
            $ids = isset($stored->payload[self::AS_STORED]) ? array_map(self::idText(...), array_column($stored->payload[self::AS_STORED], 'tool_call_id')) : array_map(static fn (ToolResult $one): string => $one->toolCallId, $row->toolResults);
            foreach (array_values(($byResultCallId ? self::withBlankIdsNamed($row, $last) : $row)->toolResults) as $index => $result) {
                $key = $result->toolCallId."\0".$result->toolName;
                $step = $stored->payload[self::ANSWERS_STEP]['position'] ?? null;
                $step = is_int($step) ? $step : ($newest[$key] ?? 0);
                if (isset($steps[$step][1][$key]) && self::resultNamesCall($result, $steps[$step][1][$key][0], $byResultCallId)) {
                    $given[$step][$key][] = [$position, $index, $result, $harness, in_array($result->toolCallId, $ids, true) && ! isset($stored->payload[self::ANSWERS_STEP]['read'])];
                    if ($harness || is_string($stored->run_id ?? null)) {
                        $settled['outcomes'][$step][$key] = $harness || ($settled['outcomes'][$step][$key] ?? false);
                    }
                }
            }
        }
        foreach ($steps as $at => [$records, $byKey]) {
            $sharing = array_count_values(array_map(static fn (ToolCall $call): string => $call->id, array_merge(...array_values($byKey))));
            foreach ($byKey as $key => $calls) {
                $call = $calls[0];
                $results = $given[$at][$key] ?? [];
                $recorded = array_filter($results, static fn (array $one): bool => ! $one[3]);
                $own = array_diff_key($results, $recorded);
                $real = array_filter($own, static fn (array $one): bool => ! isset($open[$one[0]][$one[1]]));
                $refused = isset($started[$at][$call->id]) ? null : self::refusal($questions[$at][$call->id] ?? [], $answers, $at, $records, $sharing[$call->id]);
                if ($refused !== null && $refused['unknown'] === null) {
                    // That a later step replaced it is not known of a call approved before.
                    $refused = array_filter(array_diff_key($own, $real), static fn (array $one): bool => $one[0] > $refused['at'] && $one[2]->result === self::REPLACED_REASON) === [] ? null : ['unknown' => true] + $refused;
                }
                if ($refused !== null) {
                    ['at' => $no, 'reason' => $reason, 'unknown' => $unknown] = $refused;
                    $text = $unknown ? implode('. ', array_filter([self::INTERRUPTED_RESULT, $reason], is_string(...))) : ($reason ?? self::DENIED_RESULT);
                    $settled['texts'][$at][$call->id] = $text;
                    $said = new ToolResult($call->id, $call->name, $call->argumentsForResult(), $text, $call->resultId);
                    if ($unknown) {
                        $settled['denials'] += array_fill_keys($questions[$at][$call->id], $text);
                        // What was stored for the refusal does not say that the call did not run.
                        $real = array_filter($real, static fn (array $one): bool => ! in_array($one[2]->result, [self::DENIED_RESULT, $reason, self::NOT_OFFERED_RESULT, self::NOT_GATED_RESULT, self::PASSED_RESULT], true));
                    } else {
                        // Whatever kept it from running before, the person refused it.
                        $real = array_filter($real, static fn (array $one): bool => ! is_string($one[2]->result) || preg_match(self::NOT_RUN, $one[2]->result) !== 1);
                    }
                }
                if ($refused !== null && count($real) < count($calls)) {
                    $late = $unknown ? [] : array_filter($recorded, static fn (array $one): bool => $one[0] > $no);
                    // Its own text for a call no one had an answer for says the refusal,
                    // unless a result of the application stands in its place.
                    $left = count($calls) - count($real) - count($recorded) + count($late);
                    foreach (array_diff_key($own, $real) as [$position, $index]) {
                        $settled['results'][$position][$index] = $left-- > 0 ? $said : false;
                    }
                    $held = count($results) - count($late);
                    foreach ($late as [$position, $index]) {
                        $settled['results'][$position][$index] = $held++ < count($calls) ? $said : false;
                    }
                } elseif (count(array_filter($real, static fn (array $one): bool => $one[2]->result !== Session::REPEATED_CALL_ID_REASON)) >= count($calls)) {
                    foreach ($recorded as [$position, $index, $result]) {
                        if (array_filter($real, static fn (array $one): bool => $one[2]->result === $result->result && $one[2]->args === $result->args) === []) {
                            $settled['results'][$position][$index] = false;
                        }
                    }
                }
                // A result that names the call by its call id only never takes the place of one under its own id.
                $named = array_filter($recorded, static fn (array $one): bool => $one[4] && $one[2]->result !== self::EARLIER_INTERRUPTED_RESULT);
                foreach (count($named) >= count($calls) ? array_filter($recorded, static fn (array $one): bool => ! $one[4]) : [] as [$position, $index]) {
                    $settled['results'][$position][$index] ??= false;
                }
                // An outcome stored without a result gives way to the application's result.
                foreach ($refused === null && $recorded !== [] && count($calls) === 1 ? array_diff_key($own, $real) : [] as [$position, $index]) {
                    $settled['results'][$position][$index] ??= false;
                }
                // A result that can mean this call or another one (see entriesOf()).
                $unsure = array_filter($recorded, static fn (array $one): bool => $one[2]->result === self::EARLIER_INTERRUPTED_RESULT);
                if ($unsure !== []) {
                    $settled['texts'][$at][$call->id] ??= self::EARLIER_INTERRUPTED_RESULT;
                    $certain = array_filter(array_diff_key($results, $unsure), static fn (array $one): bool => ! isset($open[$one[0]][$one[1]])) !== [];
                    foreach ($certain ? $unsure : [] as [$position, $index]) {
                        $settled['results'][$position][$index] ??= false;
                    }
                }
            }
            foreach ($byName ? array_intersect_key($byKey, $earlier) : [] as $key => $calls) {
                foreach (self::resultsOfEarlierCalls($byKey, $given[$at] ?? [], $settled['texts'][$at] ?? [], $key, $earlier[$key]) as [$position, $index]) {
                    $settled['results'][$position][$index] ??= false;
                }
            }
            foreach ($byName ? $byKey : [] as $key => $calls) {
                $earlier[$key] = [...($earlier[$key] ?? []), ...$calls];
            }
        }

        return $settled;
    }

    /**
     * The results of the application behind a step that are for a call of an
     * earlier step, on a format that pairs a result by its place: their id and
     * tool are those of a call of this step too, but their arguments are only
     * those of the earlier call. Sent, one would be read as the result of
     * another call of this step. None while a call of the step has neither a
     * result nor a refusal, or while the call with the id has none of its own.
     * A result that can mean either call (see entriesOf()) is sent: it says of
     * neither what it gave.
     *
     * @param  array<string, non-empty-list<ToolCall>>  $byKey  the calls of the step, by id and tool
     * @param  array<string, list<array{int, int, ToolResult, bool, bool}>>  $given  their results, each with its row's position and its index
     * @param  array<array-key, string>  $refused  what its refused calls read, by call id
     * @param  list<ToolCall>  $earlier  the calls of earlier steps with this id and tool
     * @return list<array{int, int}>
     */
    private static function resultsOfEarlierCalls(array $byKey, array $given, array $refused, string $key, array $earlier): array
    {
        foreach ($byKey as $one => $calls) {
            if (count($given[$one] ?? []) < count($calls) && ! isset($refused[$calls[0]->id])) {
                return [];
            }
        }
        $asStored = static fn (array $arguments): string => StoredStepCheck::canonical(json_decode((string) json_encode($arguments), true));
        $of = static fn (array $calls): array => array_map(static fn (ToolCall $call): string => $asStored($call->argumentsForResult()), $calls);
        [$own, $before] = [$of($byKey[$key]), $of($earlier)];
        $others = array_filter($given[$key] ?? [], static fn (array $one): bool => ! in_array($asStored($one[2]->args), $own, true));
        if (count($given[$key] ?? []) - count($others) < count($own)) {
            return [];
        }

        return array_values(array_map(static fn (array $one): array => [$one[0], $one[1]],
            array_filter($others, static fn (array $one): bool => ! $one[3] && $one[2]->result !== self::EARLIER_INTERRUPTED_RESULT && in_array($asStored($one[2]->args), $before, true))));
    }

    /**
     * The refusal that stands for a call: where it is stored, the person's
     * reason, and whether an earlier version stored an approval before it with
     * no record of a start. Where `$sharing` calls have the call's id, each of
     * them must be refused. An answer in which 0.26.11 wrote its own text for
     * a call it did not run is no person's refusal.
     *
     * @param  list<string>  $approvals
     * @param  array<array-key, list<array{int, ToolApprovalResponse, bool}>>  $answers  by approval id, each with its position and whether its row records starts
     * @return array{at: int, reason: ?string, unknown: ?bool}|null `unknown` is null for such an approval that nobody refused
     */
    private static function refusal(array $approvals, array $answers, int $step, bool $records, int $sharing): ?array
    {
        $refusals = [];
        foreach ($approvals as $approval) {
            $known = $records;
            $unknown = false;
            foreach ($answers[$approval] ?? [] as [$position, $answer, $marked]) {
                if ($answer->approved) {
                    $known = $known || ($marked && $position > $step);
                    $unknown = ! $known && ($unknown || $position > $step);
                    $yes = $unknown ? ($yes ?? $position) : null;

                    continue;
                }
                $written = $answer->reason === self::REPLACED_REASON || ($sharing > 1 && $answer->reason === Session::REPEATED_CALL_ID_REASON);
                if ($written && ! $marked && ! $unknown) {
                    continue;
                }
                $none = $written || trim((string) $answer->reason) === '' || in_array($answer->reason, [self::INTERRUPTED_RESULT, self::EARLIER_INTERRUPTED_RESULT], true);
                $refusals[$position] ??= ['at' => $position, 'reason' => $none ? null : $answer->reason, 'unknown' => $unknown];
                $count = ($count ?? 0) + 1;

                break;
            }
        }
        if (($count ?? 0) < $sharing) {
            return $sharing === 1 && isset($yes) ? ['at' => $yes, 'reason' => null, 'unknown' => null] : null;
        }

        return $sharing > 1 ? $refusals[max(array_keys($refusals))] : $refusals[min(array_keys($refusals))];
    }

    /**
     * `$row` with each denial that `$denials` names saying the text it holds.
     *
     * @param  array<array-key, string>  $denials  see settledCalls()
     */
    private static function withDenialsRead(ToolResultMessage $row, array $denials): ToolResultMessage
    {
        $read = array_map(static fn (ToolApprovalResponse $answer): ToolApprovalResponse => ! $answer->approved && isset($denials[$answer->approvalId])
            ? new ToolApprovalResponse($answer->approvalId, false, $denials[$answer->approvalId]) : $answer, $row->toolApprovalResponses);

        return $read === $row->toolApprovalResponses ? $row : new ToolResultMessage($row->toolResults, $read);
    }

    /**
     * The position of the step a result row the application recorded answers
     * when that is not the step it follows: the newest earlier step with a
     * call of each of its results. Null when it answers the step it follows,
     * or none. Which of them is sent is decided in withoutUnplacedResults().
     *
     * @param  array<int, list<ToolCall>>  $steps  the calls of the steps before the row, by position
     */
    private function earlierStepNamed(ToolResultMessage $row, array $steps): ?int
    {
        $last = array_fill_keys(array_map(static fn (ToolCall $call): string => $call->id."\0".$call->name, $steps === [] ? [] : $steps[array_key_last($steps)]), true);
        if ($row->toolResults === [] || array_filter($row->toolResults, static fn (ToolResult $result): bool => isset($last[$result->toolCallId."\0".$result->toolName])) !== []) {
            return null;
        }
        foreach (array_reverse($steps, true) as $position => $calls) {
            $names = array_fill_keys(array_map(static fn (ToolCall $call): string => $call->id."\0".$call->name, $calls), true);
            $named = array_filter($row->toolResults, static fn (ToolResult $result): bool => isset($names[$result->toolCallId."\0".$result->toolName]));
            if ($position === array_key_last($steps)) {
                if ($named !== []) {
                    return null;
                }

                continue;
            }
            if (count($named) === count($row->toolResults)) {
                return $position;
            }
        }

        return null;
    }

    /**
     * @param  iterable<Message>  $messages
     * @param  list<string>|null  $toolNames
     * @param  array<string, mixed>|null  $facts  see runFacts()
     */
    private function recordRows(iterable $messages, ?string $runId, ?array $toolNames, bool $outside, ?int $answers = null, bool $decisions = false, ?array $facts = null): self
    {
        $messages = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        // A shared thread (no participant) has no session, so no run holds it.
        $key = $this->sessionKeyOrNull();
        if ($key === null || ! $outside || ! $this->wouldSupersedeOpenStep($messages)) {
            return $this->writeRows($messages, $runId, $toolNames, $outside, $answers, decisions: $decisions, facts: $facts);
        }
        if (Session::holdsLock($key)) {
            // Written from inside the run that holds the session (a host tool
            // or listener): waiting for the lock would wait on itself, and the
            // host is never refused. When that run is answering the paused
            // step, its own result rows name that step, so nothing is
            // ended here; otherwise the step is superseded as usual.
            $step = $this->resolvableStep();
            $answering = $step !== null && $step['position'] === Session::answering($key);

            return $this->writeRows($messages, $runId, $toolNames, true, null, ! $answering);
        }
        // From outside the run (another worker or process): SERIALISED with
        // the run that may be acting on the step. It takes the
        // session's own lock and waits as a turn does, or throws SessionLocked
        // having written nothing. A run that has begun and not finished is
        // still acting on the step even if its lock lease lapsed (a call that
        // outlives lock_ttl): its calls are then left to it, never denied.
        $store = app(SessionStoreManager::class)->ephemeral();
        if (! $store instanceof FencedSessionStore) {
            return $this->writeRows($messages, $runId, $toolNames, true);
        }

        return $store->withFencedLock($key, function (Closure $owned) use ($messages, $runId, $toolNames, $key, $store): self {
            $owned();

            return $this->writeRows($messages, $runId, $toolNames, true, null, ! self::runInFlight($store, $key));
        }, max(1, (int) config('prism-harness.agent.lock_ttl', 300)), max(0, (int) config('prism-harness.agent.lock_wait', 0)));
    }

    /** Whether the session at `$key` has a run that began and has not finished. */
    private static function runInFlight(FencedSessionStore $store, string $key): bool
    {
        $state = $store->get($key.':ephemeral') ?? $store->get($key);

        return is_array($state) && is_array($state['run'] ?? null) && ($state['run']['status'] ?? null) === 'running';
    }

    /** The key of the session this thread belongs to, or null for a shared thread (no participant). */
    public function sessionKey(): ?string
    {
        return $this->sessionKeyOrNull();
    }

    /** This thread's session key, or null for a shared thread (no participant). */
    private function sessionKeyOrNull(): ?string
    {
        $address = $this->sessionAddress();

        return $address->participantType === null ? null : $address->sessionKey();
    }

    /**
     * Whether recording `$messages` outside a run would supersede the
     * paused step while it still has a call with no result.
     *
     * @param  list<Message>  $messages
     */
    private function wouldSupersedeOpenStep(array $messages): bool
    {
        $supersedes = array_filter($messages, static fn (Message $message): bool => $message instanceof AssistantMessage || $message instanceof UserMessage);
        if ($supersedes === []) {
            return false;
        }
        $step = $this->resolvableStep();

        return $step !== null && $step['assistant']->toolApprovalRequests !== []
            && self::callsWithoutResult($step['assistant']->toolCalls, $step['results']) !== [];
    }

    /** The session address this thread belongs to, as its saving hook builds it. */
    private function sessionAddress(): SessionAddress
    {
        return new SessionAddress(
            $this->participant_ref_type ?? $this->getAttribute('participant_type'),
            $this->participant_ref_id ?? ($this->getAttribute('participant_id') === null ? null : (string) $this->getAttribute('participant_id')),
            $this->scope,
            $this->agent_id,
            $this->participant_ref_type !== null,
        );
    }

    /**
     * @param  list<Message>  $messages
     * @param  list<string>|null  $toolNames
     * @param  array<string, mixed>|null  $facts  see runFacts()
     */
    private function writeRows(array $messages, ?string $runId, ?array $toolNames, bool $outside, ?int $answers = null, bool $endSteps = true, bool $newOutcomes = false, bool $decisions = false, ?array $facts = null): self
    {
        // ATOMIC ACROSS THE WHOLE TURN, and serialised against other recorders.
        //
        // Reading the high-water mark and then inserting is a read-modify-write:
        // two requests recording to one thread both read the same max and both
        // claim the next slot. `unique(thread_id, position)` means the loser
        // gets a QueryException rather than a silently misordered conversation
        // — the right failure mode, and still a lost turn.
        //
        // Two workers on one thread is NORMAL here, not exotic: a queued job
        // recording a response while the user sends another message is enough,
        // and an approval is written outside the run lock by design, because
        // taking that lock here would deadlock against the resume it precedes.
        //
        // The transaction also makes a multi-step tool exchange all-or-nothing.
        // A turn that half-writes leaves a tool call with no result, which
        // replays to the model as an unanswered question rather than as an
        // error anyone can see.
        //
        // Asked before the write: a tool source may be slow, or write itself.
        $unsupplied = $this->unsuppliedNames($messages);

        return $this->deciding(function () use ($messages, $runId, $toolNames, $outside, $answers, $endSteps, $newOutcomes, $decisions, $facts, $unsupplied): self {
            self::assertLease($facts['lease'] ?? null);
            if ($facts !== null && $runId !== null) {
                $this->removeJournal($facts['journal'], $runId);
            }
            $position = (int) $this->storedMessages()->max('position');

            [$messages, $marks, $replacedStep] = $endSteps ? $this->withReplacedStepsEnded($messages, $outside) : [$messages, new \WeakMap, null];
            $deferred = null;
            if (! $endSteps && $outside) {
                $paused = $this->resolvableStep();
                $deferred = $paused === null ? null : array_values(array_unique(array_map(
                    static fn (ToolApprovalRequest $request): string => $request->approvalId,
                    $paused['assistant']->toolApprovalRequests,
                )));
            }
            // The step each result row the HARNESS writes answers: the
            // step before it in this write, else the step this run answers.
            // Rows a host writes carry no mark.
            $own = $outside ? null : $this->newestStepOf($runId);
            $target = $outside ? null : ($answers === null ? $own : max($answers, $own ?? 0));
            foreach ($messages as $message) {
                // Re-read: a write nested inside this one (a host listener)
                // may have taken the next position.
                $position = max($position, (int) $this->storedMessages()->max('position'));
                if ($message instanceof AssistantMessage && $message->toolCalls !== [] && ! $outside) {
                    $target = $position + 1;
                }
                // On the format that pairs results by call id, a result that
                // a run stores, or that ends a replaced step, names its call
                // by call id (see withOwnCallIds()). The application's own
                // rows are not changed here, and neither are the results of
                // a run in a thread without a session. The row recovery
                // writes for a step it leaves out does not pass here.
                $payload = MessageMapper::toArray($message instanceof ToolResultMessage && (! $outside || isset($marks[$message])) ? $this->withOwnCallIds($message) : $message);
                if ($message instanceof ToolResultMessage && isset($marks[$message])) {
                    // Harness metadata, beside the results: these calls were
                    // ended because their step was superseded, under these
                    // approvals. MessageMapper does not send it back.
                    $payload[self::REPLACED_MARK] = ['approval_ids' => $marks[$message]];
                }
                if ($message instanceof ToolResultMessage && ($newOutcomes || isset($marks[$message]))) {
                    // Only new outcomes, for calls with none: the replay
                    // adds them to the results held, never in their place,
                    // even for a call identical to one answered.
                    $payload[self::NEW_OUTCOMES] = true;
                }
                if ($message instanceof AssistantMessage && $message->toolApprovalRequests !== []) {
                    // An answer is for the call the person is shown, and no other.
                    $payload = StepRows::withShownCalls($payload);
                    // Harness metadata on the same durable approval record.
                    // MessageMapper does not send it back to the provider. A
                    // step recorded without its offer is offered the tools its
                    // own approval requests name, so the next turn
                    // resolves it instead of sending its calls unanswered.
                    $payload['harness_tool_names'] = array_values(array_unique($toolNames ?? self::requestedToolNames($message)));
                    // The calls no tool stood behind as the question was
                    // asked: a yes to one never runs a tool registered later.
                    $payload[self::UNSUPPLIED_AT_PARK] = self::unsuppliedCalls($message, $unsupplied);
                }
                if ($decisions || (! $outside && $message instanceof AssistantMessage && $this->asksFirst($message))) {
                    // Written by a version that records a call's start: with
                    // no started row, an approved call has not run (see
                    // approvalsBeforeStartedRows()).
                    $payload[self::RECORDS_STARTS] = true;
                }
                if ($deferred !== null && $deferred !== [] && ($message instanceof UserMessage || $message instanceof AssistantMessage)) {
                    // Superseded while a run answers it: the row names the
                    // step's approvals, so no later decision for it runs.
                    $payload[self::REPLACED_MARK] = ['approval_ids' => $deferred];
                    $deferred = null;
                }
                // A row the harness writes of itself is its own, wherever the
                // write that needs it comes from.
                $byHarness = $facts === null ? ! $outside : (bool) $facts['trusted'];
                if ($message instanceof ToolResultMessage && isset($marks[$message])) {
                    $byHarness = true;
                } elseif ($facts !== null) {
                    [$payload, $byHarness] = $this->withRunFacts($payload, $message, $facts);
                }
                $answered = $message instanceof ToolResultMessage && isset($marks[$message]) ? $replacedStep : $target;
                if ($message instanceof ToolResultMessage && $message->toolResults !== [] && ! $outside && $answered !== null) {
                    // Harness metadata, beside the results: the step these
                    // results answer, wherever the row lands.
                    $payload[self::ANSWERS_STEP] = ['position' => $answered];
                }
                $this->storeRow(++$position, MessageMapper::typeOf($message), $runId, $payload, $byHarness);
            }
            // Again just before the write commits.
            self::assertLease($facts['lease'] ?? null);

            return $this->afterRecording();
        });
    }

    /**
     * `$row` with each result that has no call id given its own id as call
     * id, on the format that pairs results by call id. A call without a call
     * id is sent under its id, and only a result under that id answers it.
     */
    private function withOwnCallIds(ToolResultMessage $row): ToolResultMessage
    {
        if (! $this->pairsByResultCallId()) {
            return $row;
        }

        return new ToolResultMessage(array_map(
            static fn (ToolResult $result): ToolResult => $result->toolCallResultId !== null || EmptyCallId::is($result->toolCallId)
                ? $result
                : new ToolResult($result->toolCallId, $result->toolName, $result->args, $result->result, $result->toolCallId, $result->artifacts),
            $row->toolResults,
        ), $row->toolApprovalResponses);
    }

    /** The call id a result of `$call` is stored with (see withOwnCallIds()). */
    private function ownCallId(ToolCall $call): ?string
    {
        return $call->resultId ?? ($this->pairsByResultCallId() && ! EmptyCallId::is($call->id) ? $call->id : null);
    }

    /**
     * The decision standing for every approval a decision has been recorded
     * for, in any row: false when any of them is a denial, true when
     * all of them are approvals. An approval stored before any row asked for
     * it counts for nothing; a denial there counts. Rows marked unreplayable
     * count: a denial recovery recorded stands like any other.
     *
     * @internal Read when decisions are recorded.
     *
     * @return array<string, bool>
     */
    public function recordedDecisions(): array
    {
        $standing = [];
        ['omit' => $omit, 'recovery' => $recovery, 'ignored' => $ignored] = $this->unreplayableRows();
        $everAsked = [];
        $asked = self::NOTHING_ASKED;
        foreach ($this->rows() as $stored) {
            $at = (int) $stored->position;
            $payload = is_array($stored->payload ?? null) ? $stored->payload : [];
            $questions = $stored->type === MessageMapper::TYPE_ASSISTANT ? array_column(StoredAnswer::questions($payload['tool_approval_requests'] ?? null), 'tool_call_id', 'approval_id') : [];
            $everAsked += $questions;
            // Of a row that only looks like recovery's, and of recovery's
            // own, the denials count and nothing else.
            $leftOut = isset($omit[$at]) && ! isset($recovery[$at]);
            $asked = self::askedWith($asked, $stored, $leftOut);
            if ($leftOut && ! isset($ignored[$at])) {
                continue;
            }
            foreach (StoredAnswer::ofRow((string) $stored->type, $payload) as $response) {
                if ($response['approved'] && ($leftOut || ! isset($everAsked[$response['approval_id']]))) {
                    continue;
                }
                foreach (array_keys($response['approved'] ? [$response['approval_id'] => null] : self::denied($response['approval_id'], null, $asked)) as $id) {
                    $standing[$id] = ! isset($recovery[$at]) && ($standing[$id] ?? true) && $response['approved'];
                }
            }
        }

        return $standing;
    }

    /** The result a call of a step superseded before it was resolved is recorded with. */
    public const REPLACED_REASON = 'Tool call was not run because a later step replaced it';

    /**
     * Whether the paused step repeats a call id, among its tool calls or
     * among its approval requests. A decision reaches a call through the
     * call id its request names, so a repeated id cannot say which call a
     * decision belongs to.
     *
     * The paused step is chosen by CORE's rule, the one that decides what
     * runs: the newest assistant row that carries tool calls, wherever it
     * sits. Rows recorded after it (an assistant note, a user message, a
     * system or tool result row) do not move it.
     *
     * @internal Read when decisions are recorded.
     */
    public function pausedStepRepeatsCallIds(): bool
    {
        $step = $this->resolvableStep();

        return $step !== null && $this->stepRepeatsCallIds($step['assistant'], $step['position']);
    }

    /**
     * The approval ids of every step in this thread whose call ids or
     * request call ids repeat, wherever the step sits. An approval of one of
     * them is refused, and a denial stored, so no transcript shape can make it
     * run a call.
     *
     * @internal Read when decisions are recorded.
     *
     * @return list<string>
     */
    public function repeatedIdApprovalIds(): array
    {
        $ids = [];
        foreach ($this->stepsWithRows() as $position => [$message, $rows]) {
            if ($message->toolApprovalRequests !== [] && ($this->stepRepeatsCallIds($message) || $this->reusesEarlierCallId($message, $position, $rows))) {
                foreach ($message->toolApprovalRequests as $request) {
                    $ids[] = $request->approvalId;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Give every call still without a result, in the paused step when its
     * call ids repeat, the denial `$reason` as its result, recorded as one
     * tool result row. Returns the approved calls among them, each with the
     * result it was given.
     *
     * A result names its call only by id, so in such a step a result of one
     * call reads as the result of every call sharing its id: an ungated call
     * that ran would make a gated call with the same id look done, and that
     * call would end with no outcome at all. Results are matched to calls BY
     * POSITION here instead (each result is used once, by the first call it
     * fits), so every gated call of the step gets exactly one outcome, and
     * none of them runs.
     *
     * The step is the one core resolves (see pausedStepRepeatsCallIds()),
     * and only a step that asked for approval is touched; calling it again
     * writes nothing.
     *
     * @internal Called by every turn before it reads the conversation.
     *
     * @return list<array{approval_id: string, tool_call_id: string, result: string}>
     */
    public function endRepeatedIdStep(string $reason, ?string $runId = null, bool $locked = false): array
    {
        $step = $this->resolvableStep();
        if ($step === null || ! $this->stepRepeatsCallIds($step['assistant'], $step['position'])) {
            return [];
        }
        $assistant = $step['assistant'];
        $results = $step['results'];
        if ($assistant->toolApprovalRequests === []) {
            return [];
        }

        $open = self::callsWithoutResult($assistant->toolCalls, $results);
        if ($open === []) {
            return [];
        }

        if (! $locked) {
            return $this->deciding(fn (): array => $this->endRepeatedIdStep($reason, $runId, true));
        }

        $reason = match (true) {
            $this->stepHasEmptyCallId($assistant) => Session::EMPTY_CALL_ID_REASON,
            StepCallIds::repeat($assistant) => $reason,
            // The application recorded this step: it may have run the call
            // itself, so the call is never said not to have run.
            self::recordedByHost($assistant) => self::INTERRUPTED_RESULT,
            default => Session::REUSED_CALL_ID_REASON,
        };
        // One that may have run is never recorded as not run.
        $mayHaveRun = array_fill_keys($this->approvalsBeforeStartedRowsByStep()[$step['position']] ?? [], true);
        // Nor is one that needed no approval, or may be such a call.
        $gated = self::askedCalls($assistant, $open);
        // Nor one the application may have run, its tool taking no approval now.
        $hostMayHaveRun = [];
        foreach ($open as $call) {
            if ($this->hostCallMayHaveRun($assistant, $call)) {
                $hostMayHaveRun[spl_object_id($call)] = true;
            }
        }
        $text = static fn (ToolCall $call): string => isset($mayHaveRun[$call->id]) || ! in_array($call, $gated, true) || isset($hostMayHaveRun[spl_object_id($call)]) ? self::INTERRUPTED_RESULT : $reason;
        $approved = self::approvedCalls($assistant, array_combine(array_map(spl_object_id(...), $open), array_map($text, $open)), $this->recordedDecisions());
        $this->writeRows([new ToolResultMessage(array_map(
            static fn (ToolCall $call): ToolResult => new ToolResult(
                toolCallId: $call->id,
                toolName: $call->name,
                args: $call->argumentsForResult(),
                result: $text($call),
                toolCallResultId: $call->resultId,
            ),
            $open,
        ))], $runId, null, false, $step['position'], false, true);

        return $approved;
    }

    /**
     * The calls of `$step` being ended that an approval stands for, each call
     * matched to its own request by position.
     *
     * @param  array<int, string>  $ended  the result each call is given, by the call's object id
     * @param  array<string, bool>  $decided  see recordedDecisions()
     * @return list<array{approval_id: string, tool_call_id: string, result: string}>
     */
    private static function approvedCalls(AssistantMessage $step, array $ended, array $decided): array
    {
        $approved = [];
        $requests = $step->toolApprovalRequests;
        foreach ($step->toolCalls as $call) {
            foreach ($requests as $index => $request) {
                if ($request->toolCallId === $call->id) {
                    unset($requests[$index]);
                    $result = $ended[spl_object_id($call)] ?? null;
                    if ($result !== null && ($decided[$request->approvalId] ?? false)) {
                        $approved[] = ['approval_id' => $request->approvalId, 'tool_call_id' => $call->id, 'result' => $result];
                    }

                    break;
                }
            }
        }

        return $approved;
    }

    /**
     * The approval ids of stored steps a call of which has an empty id (see
     * stepHasEmptyCallId()); a subset of repeatedIdApprovalIds().
     *
     * @internal Read when decisions are recorded.
     *
     * @return list<string>
     */
    public function emptyIdApprovalIds(): array
    {
        $omit = $this->unreplayableRows()['omit'];
        $ids = [];
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT]) as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            $message = self::storedMessage($stored);
            if ($message instanceof AssistantMessage && $this->stepHasEmptyCallId($message)) {
                foreach ($message->toolApprovalRequests as $request) {
                    $ids[] = $request->approvalId;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The approval ids of stored steps that repeat no id of their own but
     * reuse the call id of an earlier step's call (see
     * reusesEarlierCallId()); a subset of repeatedIdApprovalIds(). With
     * $recordedByHost, only those of steps the application recorded.
     *
     * @internal Read when decisions are recorded.
     *
     * @return list<string>
     */
    public function reusedIdApprovalIds(bool $recordedByHost = false): array
    {
        $ids = [];
        foreach ($this->stepsWithRows() as $position => [$message, $rows]) {
            if ($message->toolApprovalRequests !== []
                && ! StepCallIds::repeat($message) && $this->reusesEarlierCallId($message, $position, $rows)
                && (! $recordedByHost || self::recordedByHost($message))) {
                foreach ($message->toolApprovalRequests as $request) {
                    $ids[] = $request->approvalId;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Whether the application recorded this step (its {@see self::HOST_ROW}
     * mark). The harness cannot know whether the application ran such a
     * step's calls itself.
     */
    private static function recordedByHost(AssistantMessage $step): bool
    {
        return ($step->additionalContent[self::HOST_ROW] ?? null) === true;
    }

    /**
     * Whether `$call` of `$step` may have run with no trace here: the
     * application recorded the step, so it may have run the call itself, and
     * the tool takes no approval in the session's current mode, so nothing
     * here held it back. Such a call is never said not to have run.
     *
     * The session's current mode decides. A thread with no session reads
     * every such call as possibly run. When the session's mode cannot be
     * resolved, a write fails with the mode's own error and writes nothing,
     * and a read takes the call as possibly run.
     */
    private function hostCallMayHaveRun(AssistantMessage $step, ToolCall $call, bool $forWrite = true): bool
    {
        if (! self::recordedByHost($step)) {
            return false;
        }
        $key = $this->sessionKeyOrNull();
        if ($key === null) {
            return true;
        }
        $state = Session::stateAt(app(SessionStoreManager::class)->ephemeral(), $key);
        try {
            $name = Session::modeIn($state, app(SessionStoreManager::class)->durable(), $key);
            $mode = app(ModeRegistry::class)->forAgent($this->agent_id)->resolve($name);
        } catch (InvalidArgumentException|\RuntimeException $failure) {
            if ($forWrite) {
                throw $failure;
            }

            return true;
        }

        return AgentRuntime::takesNoApproval($mode, app(ToolRegistry::class)->forAgent($this->agent_id), $call->name);
    }

    /**
     * The approval ids of this thread's calls that {@see self::hostCallMayHaveRun()}.
     *
     * @internal Read when decisions are recorded.
     *
     * @return list<string>
     */
    public function hostApprovalIdsThatMayHaveRun(): array
    {
        $ids = [];
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT]) as $stored) {
            $step = self::storedMessage($stored);
            if (! $step instanceof AssistantMessage || $step->toolApprovalRequests === [] || ! self::recordedByHost($step)) {
                continue;
            }
            foreach ($step->toolApprovalRequests as $request) {
                foreach ($step->toolCalls as $call) {
                    if ($call->id === $request->toolCallId && $this->hostCallMayHaveRun($step, $call)) {
                        $ids[] = $request->approvalId;

                        break;
                    }
                }
            }
        }

        return $ids;
    }

    /** The payload key of a write-ahead started row. */
    public const STARTED = 'harness_started';

    /** What a call that was started and never got a result reads. */
    public const INTERRUPTED_RESULT = ToolResultRuns::NO_RESULT;

    /**
     * The same outcome as 0.26.10 and 0.26.11 wrote it. Still read, never
     * written. A call reads it too when a stored result can mean it or
     * another one (see entriesOf()).
     */
    public const EARLIER_INTERRUPTED_RESULT = 'Tool call was interrupted, it may have run';

    /**
     * The stored payload of a started row: an empty result row, the
     * call about to run and the approval it runs under, then the step it
     * answers as the LAST key. Pure.
     *
     * @return array<string, mixed>
     */
    public static function startedPayload(string $callId, string $toolName, string $approvalId, int $position): array
    {
        return [
            'tool_results' => [],
            'tool_approval_responses' => [],
            self::STARTED => ['tool_call_id' => $callId, 'tool_name' => $toolName, 'approval_id' => $approvalId],
            self::ANSWERS_STEP => ['position' => $position],
        ];
    }

    /**
     * Record the write-ahead STARTED row for an approved call of the
     * step at `$position`, immediately before the call runs. A later run does
     * not start a call whose start is stored. Written only while the
     * call is open in the step this run resolves (no started row, and no
     * result with its id and tool, whatever call id that has or lacks),
     * under its own approval request, with no denial of that approval
     * stored, behind the step or before it. Returns true when it was written, or, when `$starts`
     * answers no (the mode or a policy refuses the call, so it will not run),
     * when it could have been. `$starts` is asked last, under the lock, and
     * `$stopped` right after it: what it answers, when it answers something.
     * Otherwise the call must not run: false; the text of that denial,
     * that its question is not clear (see askedElsewhere()), or that it may
     * have run, when an earlier row holds it (see copiedCallsIn()); or, when a
     * message stands behind its step (see messageFollowed()), what
     * became of the call, whose result is stored in the same transaction;
     * or, when a step with calls does, what replacedBeforeStart() gives.
     *
     * @internal The harness runtime only, while its run holds the session.
     *
     * @param  (Closure(): bool)|null  $starts
     * @param  array{key: string, token: string}|null  $lease  the run's lease: once it lapsed, nothing is written and the call does not run
     * @param  (Closure(string): ?string)|null  $stopped  what the call of the approval with this id reads when a person stopped what it was asked for, or null: no start is stored then
     */
    public function recordStarted(string $runId, int $position, ToolCall $call, ?int $readUpTo = null, ?Closure $starts = null, ?array $lease = null, ?Closure $stopped = null): bool|string|ApprovalNotCarriedOut
    {
        $key = $this->sessionKeyOrNull();
        if ($runId === '' || $key === null || ! Session::holdsLock($key)) {
            throw new \LogicException('Only the harness runtime records a started row, inside its run.');
        }

        return $this->deciding(function () use ($key, $runId, $position, $call, $readUpTo, $starts, $lease, $stopped): bool|string|ApprovalNotCarriedOut {
            self::assertLease($lease);
            $step = $this->resolvableStep();
            if ($step === null || $step['position'] !== $position) {
                return $this->replacedBeforeStart($key, $runId, $position, $call);
            }
            $open = false;
            foreach (self::callsWithoutResult($step['assistant']->toolCalls, $step['results']) as $candidate) {
                if ($candidate->id === $call->id && $candidate->name === $call->name) {
                    $open = true;

                    break;
                }
            }
            $approvalId = null;
            foreach ($step['assistant']->toolApprovalRequests as $request) {
                if ($request->toolCallId === $call->id) {
                    $approvalId = $request->approvalId;

                    break;
                }
            }
            if (! $open || self::startOrResultStored($step, $call) || $approvalId === null || isset($this->approvalsToGiveAgain()[$approvalId])) {
                return false;
            }
            // Every one behind the step: a row that is not replayed can hold a denial the run has not read.
            $after = $this->storedMessages()->where('position', '>', $position);
            ['omit' => $omit, 'recovery' => $recovery, 'ignored' => $ignored] = $this->unreplayableRows();
            $denied = [];
            $asked = null;
            foreach ($after->cursor() as $stored) {
                if (isset($omit[(int) $stored->position]) && ! isset($recovery[(int) $stored->position]) && ! isset($ignored[(int) $stored->position])) {
                    continue;
                }
                foreach (StoredAnswer::ofRow((string) $stored->type, $stored->payload) as $response) {
                    $no = $response['approved'] ? [] : self::denied($response['approval_id'], $response['reason'], $asked ??= $this->questionsAsked($omit));
                    if (array_key_exists($approvalId, $no)) {
                        $denied[$response['approval_id']] ??= $no[$approvalId] ?? self::DENIED_RESULT;
                    }
                }
            }
            if ($denied !== []) {
                // One that names the question goes before one that names none.
                return $denied[$approvalId] ?? $denied[$call->id] ?? $denied[$call->resultId ?? $call->id] ?? reset($denied);
            }
            $unclear = $this->askedElsewhere($step, $approvalId, $call->id);
            if ($unclear !== null) {
                return $unclear;
            }
            if ($this->messageFollowed($runId, $position, $approvalId, $readUpTo ?? 0, $omit)) {
                $text = $step['records'] && ! self::recordedByHost($step['assistant']) ? self::PASSED_RESULT : self::INTERRUPTED_RESULT;
                $result = new ToolResult($call->id, $call->name, $call->argumentsForResult(), $text, $call->resultId);
                $this->writeRows([new ToolResultMessage([$result])], $runId, null, false, $position, false, true);

                return new ApprovalNotCarriedOut($key, $runId, $approvalId, $call->id, $text);
            }
            if (($this->recordedDecisions()[$approvalId] ?? null) === false) {
                // A denial before the step stands too, also in a row that is
                // not sent: recovery's row, once the step it names is gone.
                return self::DENIED_RESULT;
            }
            if (in_array($call->id, $this->copiedCalls()[$position] ?? [], true)) {
                // An earlier row holds this call: no answer starts it again.
                return self::INTERRUPTED_RESULT;
            }
            $asking = $this->storedMessages()->where('position', $position)->first();
            if (self::isTrusted($asking) && ! StepRows::isShownCall(is_array($asking?->payload) ? $asking->payload : [], $approvalId, $call)) {
                // The stored call was changed after the question was asked: the yes was for another call.
                return false;
            }
            if ($starts !== null && ! $starts()) {
                return true;
            }
            $stop = $stopped === null ? null : $stopped($approvalId);
            if ($stop !== null) {
                return $stop;
            }

            $this->storeRow((int) $this->storedMessages()->max('position') + 1, MessageMapper::TYPE_TOOL_RESULT, $runId,
                self::startedPayload($call->id, $call->name, $approvalId, $position), true);
            // Again just before the write commits: a started row that lands
            // is the call's licence to run.
            self::assertLease($lease);
            $this->afterRecording();

            return true;
        });
    }

    /**
     * What an approved call of the step at `$position` reads that does not
     * start because a step with calls was stored behind its own, as the next
     * turn reads it: a person's refusal, unless a result stands before it. One
     * with a result reads that it may have run; nothing is stored, and the
     * result stays the one that is sent. Any other was replaced, and the
     * application is told. Where the application recorded the step, it may
     * have run the call itself: the call reads that. That outcome is stored
     * here, for this step, and gives way to a real result (see
     * openOutcomes()). With its results the run stores again only the text
     * that a later step replaced the call, and a row of it that names this
     * step gives way too. False when no later step is stored,
     * nobody was asked about the call, or a run started it. No path starts
     * the call.
     */
    private function replacedBeforeStart(string $key, string $runId, int $position, ToolCall $call): false|string|ApprovalNotCarriedOut
    {
        $step = null;
        $later = false;
        foreach ($this->stepsNewestFirst() as $one) {
            if ($one['position'] === $position) {
                $step = $one;

                break;
            }
            $later = true;
        }
        $approvalId = $step === null ? false : array_search($call->id, self::questionsOf($step['assistant']), true);
        if ($step === null || ! $later || $approvalId === false || isset($step['started'][$call->id])) {
            return false;
        }
        $omit = $this->unreplayableRows()['omit'];
        $rows = [];
        foreach ($this->rows() as $stored) {
            if (! isset($omit[(int) $stored->position])) {
                $rows[(int) $stored->position] = $stored;
            }
        }
        $answered = $this->hasOwnResult($rows, $position, $call, $omit) || $this->callsWithoutResult([$call], $step['results']) === [];
        $settled = $this->settledCalls($omit, $this->openOutcomes($omit));
        $refusal = $settled['texts'][$position][$call->id] ?? null;
        $said = array_filter(array_merge([], ...array_values($settled['results'])), static fn (ToolResult|false $one): bool => $one !== false && $one->toolCallId === $call->id && $one->toolName === $call->name && $one->result === $refusal);
        if ($refusal !== null && (! $answered || $said !== [])) {
            return $refusal;
        }
        if ($answered) {
            return self::INTERRUPTED_RESULT;
        }
        $text = self::recordedByHost($step['assistant']) ? self::INTERRUPTED_RESULT : self::REPLACED_REASON;
        // The row names this step, not the newest one stored under the id of
        // this run, which can be the later one.
        $row = $this->withOwnCallIds(new ToolResultMessage([new ToolResult($call->id, $call->name, $call->argumentsForResult(), $text, $call->resultId)]));
        $this->storeRow((int) $this->storedMessages()->max('position') + 1, MessageMapper::TYPE_TOOL_RESULT, $runId, [
            ...MessageMapper::toArray($row), self::NEW_OUTCOMES => true,
            ...($text === self::REPLACED_REASON ? [self::REPLACED_MARK => ['approval_ids' => [(string) $approvalId]]] : []),
            self::ANSWERS_STEP => ['position' => $position],
        ], true);
        $this->afterRecording();

        return new ApprovalNotCarriedOut($key, $runId, (string) $approvalId, $call->id, $text);
    }

    /**
     * The questions of the newest step, and the ids asked or answered under
     * before it (see askedWith()).
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     * @return array{now: array<array-key, string>, before: array<array-key, mixed>, answered: array<array-key, true>, calls: array<array-key, string>, earlier: array<array-key, string>}
     */
    private function questionsAsked(array $omit): array
    {
        $asked = self::NOTHING_ASKED;
        foreach ($this->rows() as $stored) {
            $asked = self::askedWith($asked, $stored, isset($omit[(int) $stored->position]));
        }

        return $asked;
    }

    /**
     * Whether the conversation went on behind the step at `$position` without
     * the run `$runId`: a user message or a reply (see ReplyAfterApproval)
     * was stored after the run read it, or one stored while a run answered
     * the step names this approval (see REPLACED_MARK). The run's own rows,
     * system messages and tool result rows do not count.
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     */
    private function messageFollowed(string $runId, int $position, string $approvalId, int $readUpTo, array $omit): bool
    {
        foreach ($this->storedMessages()->whereIn('type', [MessageMapper::TYPE_USER, MessageMapper::TYPE_ASSISTANT])->where('position', '>', $position)->cursor() as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            $payload = is_array($stored->payload ?? null) ? $stored->payload : [];
            $names = $payload[self::REPLACED_MARK]['approval_ids'] ?? null;
            if (is_array($names) && in_array($approvalId, $names, true)) {
                return true;
            }
            if ((int) $stored->position <= $readUpTo || $stored->run_id === $runId) {
                continue;
            }
            if ($stored->type === MessageMapper::TYPE_USER || ReplyAfterApproval::isReply(self::storedMessage($stored))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a run started this call of the step at `$position`, or it has a
     * result: another worker can have done so after this run read the
     * conversation. So does one an earlier version approved: it may have
     * run then. Read when recordStarted() wrote nothing.
     *
     * @internal The harness runtime only.
     */
    public function startedOrAnswered(int $position, ToolCall $call): bool
    {
        foreach ($this->storedMessages()->where('type', MessageMapper::TYPE_TOOL_RESULT)->where('position', '>', $position)->cursor() as $stored) {
            $start = self::startedMark($stored);
            if ($start !== null && $start['step'] === $position && $start['tool_call_id'] === $call->id && $start['tool_name'] === $call->name) {
                return true;
            }
        }
        $step = $this->resolvableStep();
        if ($step !== null && $step['position'] === $position && (in_array($call->id, $this->approvalsToGiveAgain(), true) || self::startOrResultStored($step, $call))) {
            return true;
        }

        return $step !== null && $step['position'] === $position && array_filter(
            self::callsWithoutResult($step['assistant']->toolCalls, $step['results']),
            static fn (ToolCall $open): bool => $open->id === $call->id && $open->name === $call->name,
        ) === [];
    }

    /**
     * Whether a start of this call of `$step`, or a result with its id and
     * tool, is stored, whatever call id the result has or lacks.
     *
     * @param  array{results: list<ToolResult>, started: array<string, true>, ...}  $step
     */
    private static function startOrResultStored(array $step, ToolCall $call): bool
    {
        return isset($step['started'][$call->id])
            || array_filter($step['results'], static fn (ToolResult $result): bool => $result->toolCallId === $call->id && $result->toolName === $call->name) !== [];
    }

    /**
     * Whether the call this approval was asked for was started and has no
     * result of its own: it was interrupted, and it may have run.
     */
    public function interrupted(string $approvalId): bool
    {
        foreach ($this->interruptedCalls() as $call) {
            if (in_array($approvalId, $call['approval_ids'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The started rows the harness wrote whose call has no result of its
     * own, other than the running run's, by the started row's position: the step it answers, the approvals
     * of the calls it names, and the interrupted results they are replayed with.
     *
     * @return array<int, array{step: int, approval_ids: list<string>, results: non-empty-list<ToolResult>}>
     */
    private function interruptedCalls(): array
    {
        $omit = $this->unreplayableRows()['omit'];
        // The run that started a call still reads it as awaiting its result
        // while it runs: what it records for the call is that result.
        $key = $this->sessionKeyOrNull();
        $running = $key === null ? null : Session::heldRun($key);
        $rows = [];
        foreach ($this->rows() as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            $rows[(int) $stored->position] = $stored;
        }
        $interrupted = $begun = [];
        $newest = 0;
        foreach ($rows as $at => $stored) {
            if (($stored->type ?? null) === MessageMapper::TYPE_ASSISTANT && ($stored->payload['tool_calls'] ?? []) !== []) {
                $newest = $at;
            }
            foreach (($stored->type ?? null) === MessageMapper::TYPE_TOOL_RESULT ? self::startedMarks($stored) : [] as $start) {
                // A mark that does not say its step means the newest one before it.
                $position = $start['step'] ?: $newest;
                if ($position >= $at || ! isset($rows[$position]) || ($running !== null && $stored->run_id === $running)) {
                    continue;
                }
                $step = self::storedMessage($rows[$position]);
                if (! $step instanceof AssistantMessage || $step->toolCalls === []) {
                    continue;
                }
                $calls = array_filter(self::startedCalls($start, $step), fn (ToolCall $call): bool => ! $this->hasOwnResult($rows, $position, $call, $omit)
                    && (! isset($begun[$position][$call->id]) || ($call->id === $start['tool_call_id'] && $call->name === $start['tool_name'])));
                if ($calls === []) {
                    continue;
                }
                $begun[$position] = ($begun[$position] ?? []) + array_fill_keys(array_map(static fn (ToolCall $call): string => $call->id, $calls), true);
                $approvals = array_filter($step->toolApprovalRequests, static fn (ToolApprovalRequest $request): bool => isset($begun[$position][$request->toolCallId]));
                $interrupted[$at] = [
                    'step' => $position,
                    'approval_ids' => $start['approval_id'] !== '' && count($calls) === 1 ? [$start['approval_id']] : array_values(array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId, $approvals)),
                    'results' => [...($interrupted[$at]['results'] ?? []), ...array_values(array_map($this->interruptedResult(...), $calls))],
                ];
            }
        }

        return $interrupted;
    }

    /**
     * Whether `$call` of the step at `$position` has a result of its own: a
     * result row after the step whose valid mark names the step, or one with
     * no mark in the step's own segment, or one the application recorded for
     * it after a later step (see earlierStepNamed()).
     *
     * @param  array<int, mixed>  $rows
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     */
    private function hasOwnResult(array $rows, int $position, ToolCall $call, array $omit): bool
    {
        $steps = [];
        foreach ($rows as $at => $stored) {
            if ($at < $position) {
                continue;
            }
            $message = self::storedMessage($stored);
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $steps[$at] = array_values($message->toolCalls);

                continue;
            }
            if (! $message instanceof ToolResultMessage || self::startedMark($stored) !== null) {
                continue;
            }
            $mark = $stored->payload[self::ANSWERS_STEP]['position'] ?? null;
            $mine = match (true) {
                is_int($mark) => $mark === $position && $this->answersStep($message, $mark, $at, $omit),
                count($steps) === 1 => true,
                default => $message->toolApprovalResponses === [] && $this->earlierStepNamed($message, $steps) === $position,
            };
            if (! $mine) {
                continue;
            }
            foreach ($message->toolResults as $result) {
                if ($result->toolCallId === $call->id && $result->toolName === $call->name) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The started mark of a row the harness wrote, or null. Honoured only on
     * a row with a run id (no public record() path writes the key) whose
     * payload holds no result and no answer; any other row carrying the key
     * is read as if it were absent. What cannot be read of it is empty, or 0
     * for the step: the call it may name does not run (see startedCalls()).
     *
     * @return array{tool_call_id: string, tool_name: string, approval_id: string, step: int, denied: list<string>}|null
     */
    private static function startedMark(mixed $stored): ?array
    {
        $payload = is_object($stored) ? ($stored->payload ?? null) : null;
        $unread = self::unreadableResults($stored);
        if (is_array($payload) && $unread !== []) {
            // Nothing else in the row: it is a mark, and no result row.
            $results = $payload['tool_results'] ?? [];

            return (! is_array($results) || array_filter($results, MessageMapper::isReadableResult(...)) === []) && StoredAnswer::ofRow(MessageMapper::TYPE_TOOL_RESULT, $payload) === [] ? $unread[0] : null;
        }
        $runId = is_object($stored) ? ($stored->run_id ?? null) : null;
        if (! is_string($runId) || $runId === '' || ! is_array($payload)) {
            return null;
        }
        foreach (['tool_results', 'tool_approval_responses'] as $list) {
            if (! array_key_exists(self::STARTED, $payload) || (is_array($payload[$list] ?? null) && $payload[$list] !== [])) {
                return null;
            }
        }
        $start = is_array($payload[self::STARTED]) ? $payload[self::STARTED] : [];
        $step = is_array($payload[self::ANSWERS_STEP] ?? null) ? ($payload[self::ANSWERS_STEP]['position'] ?? null) : null;
        $text = static fn (string $key): string => is_string($start[$key] ?? null) ? $start[$key] : '';

        return ['tool_call_id' => $text('tool_call_id'), 'tool_name' => $text('tool_name'), 'approval_id' => $text('approval_id'), 'step' => is_numeric($step) ? (int) $step : 0, 'denied' => []];
    }

    /**
     * The results of a row that cannot be read, each as a mark of the calls
     * it may name (see startedCalls()): they do not run. `denied` holds the
     * approval ids the same row says no to; those calls read the refusal.
     *
     * @return list<array{tool_call_id: string, tool_name: string, approval_id: string, step: int, denied: list<string>}>
     */
    private static function unreadableResults(mixed $stored): array
    {
        $payload = is_object($stored) ? ($stored->payload ?? null) : null;
        if (! is_array($payload) || ($stored->type ?? null) !== MessageMapper::TYPE_TOOL_RESULT) {
            return [];
        }
        $results = $payload['tool_results'] ?? [];
        if (array_key_exists(self::STARTED, $payload) && ! is_array($results) && ! isset($payload['result'])) {
            // A started row whose list is damaged: its mark says which call.
            return [];
        }
        $entries = is_array($results) ? array_filter($results, static fn (mixed $entry): bool => ! MessageMapper::isReadableResult($entry)) : [[]];
        if (isset($payload['result'])) {
            // A result beside the list is one more entry that cannot be read.
            $entries[] = $payload;
        }
        if ($entries === []) {
            return [];
        }
        if (is_array($payload[self::STARTED] ?? null) && is_string($stored->run_id ?? null) && $stored->run_id !== '') {
            // The call its start names is held beside those of its results.
            $entries[] = $payload[self::STARTED];
        }
        $step = is_array($payload[self::ANSWERS_STEP] ?? null) ? ($payload[self::ANSWERS_STEP]['position'] ?? null) : null;
        $denied = array_column(array_filter(StoredAnswer::ofRow(MessageMapper::TYPE_TOOL_RESULT, $payload), static fn (array $answer): bool => ! $answer['approved']), 'approval_id');
        $text = static fn (mixed $value): string => is_string($value) ? $value : '';

        return array_values(array_map(static fn (array $entry): array => ['tool_call_id' => $text($entry['tool_call_id'] ?? null), 'tool_name' => $text($entry['tool_name'] ?? null), 'approval_id' => '', 'step' => is_int($step) ? $step : 0, 'denied' => $denied], $entries));
    }

    /**
     * Every mark of a row: its start entry, or one for each of its results
     * that cannot be read. The rest of such a row counts (see startedMark()).
     *
     * @return list<array{tool_call_id: string, tool_name: string, approval_id: string, step: int, denied: list<string>}>
     */
    private static function startedMarks(mixed $stored): array
    {
        $unread = self::unreadableResults($stored);
        $start = $unread === [] ? self::startedMark($stored) : null;

        return $start === null ? $unread : [$start];
    }

    /**
     * The calls of `$step` a started mark names: the one with its id and
     * tool and, when its approval was asked for another, that one too; else
     * those its approval was asked for. Where its id or its tool cannot be
     * read, those that what is left can mean.
     *
     * @param  array{tool_call_id: string, tool_name: string, approval_id: string, step: int, denied: list<string>}  $start
     * @return list<ToolCall>
     */
    private static function startedCalls(array $start, AssistantMessage $step): array
    {
        $approved = array_filter($step->toolApprovalRequests, static fn (ToolApprovalRequest $request): bool => $start['approval_id'] !== '' && $request->approvalId === $start['approval_id']);
        foreach ($step->toolCalls as $call) {
            if ($call->id === $start['tool_call_id'] && $call->name === $start['tool_name']) {
                $others = array_diff(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $approved), [$call->id]);

                return [$call, ...array_values(array_filter($step->toolCalls, static fn (ToolCall $other): bool => in_array($other->id, $others, true)))];
            }
        }
        if ($approved === [] && $start['tool_call_id'] !== '' && $start['tool_name'] !== '') {
            return [];
        }

        $refused = array_filter($step->toolApprovalRequests, static fn (ToolApprovalRequest $request): bool => in_array($request->approvalId, $start['denied'], true) || in_array('', $start['denied'], true));
        $refused = array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $refused);

        return array_values(array_filter(self::requestedCalls($approved === [] ? $step : new AssistantMessage('', [], [], $approved), $step->toolCalls), static fn (ToolCall $call): bool => ! in_array($call->id, $refused, true) && ($approved !== []
            || (in_array($start['tool_call_id'], ['', $call->id], true) && in_array($start['tool_name'], ['', $call->name], true)))));
    }

    private function interruptedResult(ToolCall $call): ToolResult
    {
        return new ToolResult(
            toolCallId: $call->id,
            toolName: $call->name,
            args: $call->argumentsForResult(),
            result: self::INTERRUPTED_RESULT,
            toolCallResultId: $this->ownCallId($call),
        );
    }

    /**
     * The step core resolves approvals for: the newest assistant row with
     * tool calls, not stopping at user, system or text-only assistant rows,
     * and every tool result recorded after it, in order.
     *
     * @return array{assistant: AssistantMessage, results: list<ToolResult>, position: int, unnamed: array<string, true>, started: array<string, true>, replied: ?int, asked: list<ToolApprovalRequest>, decided: array<string, int>, records: bool}|null
     */
    private function resolvableStep(?string $exceptStartedBy = null): ?array
    {
        foreach ($this->stepsNewestFirst($exceptStartedBy) as $step) {
            return $step;
        }

        return null;
    }

    /**
     * Every stored step with calls, the newest first, each with the tool
     * results that answer it. `unnamed` holds the call ids of results that do
     * not name their step, `started` those of the calls that started,
     * `replied` the position of the last reply after the step, `asked` the
     * questions stored after it in rows without calls, `decided` where each
     * approval id was first decided after it, and `records` whether the step
     * was stored by a version that records starts.
     *
     * @return Generator<int, array{assistant: AssistantMessage, results: list<ToolResult>, position: int, unnamed: array<string, true>, started: array<string, true>, replied: ?int, asked: list<ToolApprovalRequest>, decided: array<string, int>, records: bool}>
     */
    private function stepsNewestFirst(?string $exceptStartedBy = null): Generator
    {
        $omit = $this->unreplayableRows()['omit'];
        $rows = $started = $asked = $decided = [];
        $replied = null;
        foreach ($this->rows(newestFirst: true) as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            $message = self::storedMessage($stored);
            if ($message instanceof AssistantMessage && ($message->additionalContent[self::HOST_ROW] ?? null) !== true) {
                // Only the calls its raw blocks give it (see FallbackCalls).
                $message = FallbackCalls::served($message) ?? $message;
            }
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $position = (int) $stored->position;
                $results = $others = $unnamed = $begun = [];
                foreach (array_reverse($rows) as [$row, $mark, $at]) {
                    // A harness row naming another step answers that step,
                    // not this one, when its mark is valid.
                    if ($mark !== null && $mark !== $position && $this->answersStep($row, $mark, $at, $omit)) {
                        $others[] = [$row, $mark, $at];

                        continue;
                    }
                    $results = [...$results, ...$row->toolResults];
                    foreach ($mark === $position ? [] : $row->toolResults as $result) {
                        $unnamed[$result->toolCallId] = true;
                    }
                }
                // A call this step's run started is answered: in
                // progress, or interrupted when it has no result of its own.
                foreach ($started as $index => $start) {
                    $started[$index]['step'] = $start['step'] ?: $position;
                }
                foreach (array_reverse($started) as $start) {
                    foreach ($start['step'] === $position ? self::startedCalls($start, $message) : [] as $named) {
                        $begun[$named->id] = true;
                        foreach (self::callsWithoutResult($message->toolCalls, $results) as $call) {
                            if ($call->id === $named->id && $call->name === $named->name) {
                                $results[] = $this->interruptedResult($call);

                                break;
                            }
                        }
                    }
                }

                yield ['assistant' => $message, 'results' => $results, 'position' => $position, 'unnamed' => $unnamed, 'started' => $begun,
                    'replied' => $replied, 'asked' => $asked, 'decided' => $decided, 'records' => ($stored->payload[self::RECORDS_STARTS] ?? null) === true];
                $rows = array_reverse($others);
                $asked = $decided = [];
                $replied = null;

                continue;
            }
            if ($message instanceof AssistantMessage) {
                $asked = [...array_values($message->toolApprovalRequests), ...$asked];
                // A row that holds a question and nothing the model said is no reply.
                $replied ??= ReplyAfterApproval::isReply($message) ? (int) $stored->position : null;
            }
            if (($stored->type ?? null) === MessageMapper::TYPE_TOOL_RESULT) {
                if ($exceptStartedBy === null || $stored->run_id !== $exceptStartedBy) {
                    array_push($started, ...self::startedMarks($stored));
                }
                if (self::startedMark($stored) !== null) {
                    // A started row the harness wrote carries no result. On any
                    // other row the key is read as if it were absent.
                    continue;
                }
            }
            if ($message instanceof ToolResultMessage) {
                $mark = is_array($stored->payload ?? null) ? ($stored->payload[self::ANSWERS_STEP]['position'] ?? null) : null;
                $rows[] = [$message, is_int($mark) ? $mark : null, (int) $stored->position];
                foreach ($message->toolApprovalResponses as $response) {
                    $decided[$response->approvalId] = (int) $stored->position;
                }
            }
        }
    }

    /**
     * The approval ids the paused step asked for, answered or not: the only
     * approvals a decision can name.
     *
     * @internal Read when decisions are recorded.
     *
     * @return list<string>
     */
    public function requestedApprovalIds(): array
    {
        $step = $this->resolvableStep();

        return $step === null ? [] : array_values(array_unique(array_map(
            static fn (ToolApprovalRequest $request): string => $request->approvalId,
            $step['assistant']->toolApprovalRequests,
        )));
    }

    /**
     * The approvals a recovery row denied: their step was recovered, and no
     * decision for them can be recorded.
     *
     * @return list<string>
     */
    public function recoveredApprovalIds(): array
    {
        $ids = [];
        $recovery = $this->unreplayableRows()['recovery'];
        if ($recovery === []) {
            return [];
        }
        foreach ($this->storedMessages()->whereIn('position', array_keys($recovery))->cursor() as $stored) {
            foreach (is_array($stored->payload['tool_approval_responses'] ?? null) ? $stored->payload['tool_approval_responses'] : [] as $response) {
                if (is_array($response) && is_string($response['approval_id'] ?? null)) {
                    $ids[$response['approval_id']] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * The payload key of a step that asks for approval, or of a decision,
     * written by a version that records when an approved call starts. A host
     * may rewrite or delete such a row, as it may any other.
     */
    public const RECORDS_STARTS = 'harness_records_starts';

    /**
     * Whether the step asks for approval, and no stored step asked for any of
     * its approvals before. One that names an approval asked for before asks
     * for nothing new, so it says nothing about whether the calls of the
     * earlier step ran.
     */
    private function asksFirst(AssistantMessage $step): bool
    {
        if ($step->toolApprovalRequests === []) {
            return false;
        }
        $asked = array_fill_keys(array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId, $step->toolApprovalRequests), true);
        foreach ($this->storedMessages()->where('type', MessageMapper::TYPE_ASSISTANT)->cursor() as $row) {
            foreach (is_array($row->payload['tool_approval_requests'] ?? null) ? $row->payload['tool_approval_requests'] : [] as $request) {
                if (is_array($request) && ($id = StoredAnswer::approvalId($request['approval_id'] ?? null)) !== null && isset($asked[$id])) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The approvals of the step at `$position` that stand and whose call may
     * have run without a trace. Versions before 0.26.10 recorded nothing
     * when an approved call started, and marked neither the step nor the
     * decision. When both are unmarked and the call has no result and no
     * started row (which the caller reads), it cannot be told from one that
     * ran, so it is not run. A person's new approval is marked, and runs it.
     *
     * @return array<string, true>
     */
    private function approvalsBeforeStartedRows(AssistantMessage $step, int $position): array
    {
        if ($step->toolApprovalRequests === []) {
            return [];
        }
        $stored = $this->rowAt($position);
        if (($stored->payload[self::RECORDS_STARTS] ?? null) === true) {
            return [];
        }
        $standing = array_filter($this->recordedDecisions());
        $approvals = [];
        foreach ($step->toolApprovalRequests as $request) {
            if (isset($standing[$request->approvalId])) {
                $approvals[$request->approvalId] = true;
            }
        }
        if ($approvals === []) {
            return [];
        }
        foreach ($this->storedMessages()->where('type', MessageMapper::TYPE_TOOL_RESULT)->where('position', '>', $position)->reorder('position')->cursor() as $row) {
            if (($row->payload[self::RECORDS_STARTS] ?? null) !== true) {
                continue;
            }
            foreach (is_array($row->payload['tool_approval_responses'] ?? null) ? $row->payload['tool_approval_responses'] : [] as $decision) {
                if (is_array($decision) && ($id = StoredAnswer::approvalId($decision['approval_id'] ?? null)) !== null) {
                    unset($approvals[$id]);
                }
            }
        }

        return $approvals;
    }

    /**
     * The calls of every stored step whose approval an earlier version
     * recorded with no record of the call's start, each read as possibly run (see
     * approvalsBeforeStartedRows()), by the step's position: approval id =>
     * call id. A denial recorded since says nothing about whether the call
     * ran before it.
     *
     * @return array<int, array<string, string>>
     */
    private function approvalsBeforeStartedRowsByStep(): array
    {
        $steps = [];
        $marked = [];
        $approved = [];
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT, MessageMapper::TYPE_TOOL_RESULT]) as $row) {
            $payload = is_array($row->payload) ? $row->payload : [];
            $records = ($payload[self::RECORDS_STARTS] ?? null) === true;
            $requests = is_array($payload['tool_approval_requests'] ?? null) ? $payload['tool_approval_requests'] : [];
            if (! $records && $requests !== []) {
                $steps[(int) $row->position] = $requests;
            }
            foreach (is_array($payload['tool_approval_responses'] ?? null) ? $payload['tool_approval_responses'] : [] as $decision) {
                $id = is_array($decision) ? StoredAnswer::approvalId($decision['approval_id'] ?? null) : null;
                if ($id === null || ! StoredAnswer::isYes($decision['approved'] ?? null)) {
                    continue;
                }
                if ($records) {
                    $marked[$id] = (int) $row->position;
                } else {
                    $approved[$id] = (int) $row->position;
                }
            }
        }
        $calls = [];
        foreach ($steps as $position => $requests) {
            foreach ($requests as $request) {
                $id = is_array($request) ? StoredAnswer::approvalId($request['approval_id'] ?? null) : null;
                if ($id !== null && is_string($request['tool_call_id'] ?? null)
                    && ($approved[$id] ?? 0) > $position && ($marked[$id] ?? 0) <= $position) {
                    $calls[$position][$id] = $request['tool_call_id'];
                }
            }
        }

        return $calls;
    }

    /**
     * The approvals an earlier version recorded that cannot be given again:
     * the conversation went on after their step, which has told the model
     * that the call may have run.
     *
     * @internal Read when decisions are recorded.
     *
     * @return list<string>
     */
    public function approvalsNoLongerPending(): array
    {
        $calls = $this->approvalsBeforeStartedRowsByStep();
        if ($calls === []) {
            return [];
        }
        $step = $this->resolvableStep();
        $paused = $step['position'] ?? 0;
        if ($step !== null && isset($calls[$paused])
            && ! $this->storedMessages()->where('position', '>', $paused)->where('type', '!=', MessageMapper::TYPE_TOOL_RESULT)->exists()) {
            unset($calls[$paused]);
        }

        return array_values(array_unique(array_merge(...array_values(array_map(array_keys(...), $calls)))));
    }

    /**
     * The approval ids whose call may have run: a run started it, or an
     * earlier version recorded its approval and nothing about its start.
     *
     * @internal Read when decisions are recorded.
     *
     * @return list<string>
     */
    public function approvalsThatMayHaveRun(): array
    {
        $ids = array_merge(...array_values(array_map(array_keys(...), $this->approvalsBeforeStartedRowsByStep())));
        foreach ($this->rows([MessageMapper::TYPE_TOOL_RESULT]) as $row) {
            if (($start = self::startedMark($row)) !== null) {
                $ids[] = $start['approval_id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The paused step's approvals to be given again before their calls run
     * (see approvalsBeforeStartedRows()), by approval id, with the call id
     * each names.
     *
     * @internal Read when decisions are recorded and when a run reads the conversation.
     *
     * @return array<string, string>
     */
    public function approvalsToGiveAgain(): array
    {
        $step = $this->resolvableStep();
        if ($step === null) {
            return [];
        }
        $approvals = $this->approvalsBeforeStartedRows($step['assistant'], $step['position']);
        $open = array_fill_keys(array_map(static fn (ToolCall $call): string => $call->id,
            $approvals === [] ? [] : $this->callsWithoutResult($step['assistant']->toolCalls, $step['results'])), true);
        $again = [];
        foreach ($step['assistant']->toolApprovalRequests as $request) {
            if (isset($approvals[$request->approvalId], $open[$request->toolCallId])) {
                $again[$request->approvalId] = $request->toolCallId;
            }
        }

        return $again;
    }

    /**
     * The approval ids of the paused step whose call already has an outcome:
     * a result, or a started row. Each request is paired with its own call
     * as the unresolved reader pairs them (the first call with the request's
     * tool call id not taken by an earlier request), and an answered call's
     * approval is no longer pending, so no decision for it is recorded.
     *
     * @internal Read when decisions are recorded.
     *
     * @return list<string>
     */
    public function answeredApprovalIds(): array
    {
        $step = $this->resolvableStep();
        if ($step === null || $step['assistant']->toolApprovalRequests === []) {
            return [];
        }
        $open = self::callsWithoutResult($step['assistant']->toolCalls, $step['results']);
        $taken = [];
        $answered = [];
        foreach ($step['assistant']->toolApprovalRequests as $request) {
            foreach ($step['assistant']->toolCalls as $index => $call) {
                if (isset($taken[$index]) || $call->id !== $request->toolCallId) {
                    continue;
                }
                $taken[$index] = true;
                if (! in_array($call, $open, true)) {
                    $answered[] = $request->approvalId;
                }

                break;
            }
        }

        return array_values(array_unique($answered));
    }

    /**
     * Whether core, resolving the paused step, would append its results
     * after a row that is not a tool result: the step has a call a
     * request names with no result, and a user, assistant or system row follows it, or the
     * turn adds a new message (`$withPrompt`). Core puts the resolution at
     * the end of the request, so then the harness resolves the step itself
     * and places the results directly after it.
     *
     * @internal Read before a run hands its history to core.
     */
    public function resolutionWouldTrail(bool $withPrompt): bool
    {
        if (! $this->sharing()) {
            return $this->readOnce(fn (): bool => $this->resolutionWouldTrail($withPrompt));
        }
        $step = $this->resolvableStep();
        if ($step === null) {
            return false;
        }
        $requested = array_fill_keys(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $step['assistant']->toolApprovalRequests), true);
        if (array_filter($this->callsWithoutResult($step['assistant']->toolCalls, $step['results']), static fn (ToolCall $call): bool => isset($requested[$call->id])) === []) {
            return false;
        }

        return $withPrompt || $this->storedMessages()->where('position', '>', $step['position'])
            ->where('type', '!=', MessageMapper::TYPE_TOOL_RESULT)->exists();
    }

    /**
     * The tool names `$step`'s approval requests name, through the calls they
     * ask for. Names a stored offer cannot hold ('' and '*') are left out.
     *
     * @internal
     *
     * @return list<string>
     */
    public static function requestedToolNames(AssistantMessage $step): array
    {
        $requested = array_fill_keys(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $step->toolApprovalRequests), true);
        $names = [];
        foreach ($step->toolCalls as $call) {
            if (isset($requested[$call->id]) && $call->name !== '' && $call->name !== '*') {
                $names[] = $call->name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Give each call of the paused step that a request names and no result
     * answers the outcome `$outcome` names for its tool, as its one stored
     * outcome: a tool the run cannot offer, or one that takes no
     * approval. No resolution answers such a call (core resolves a requested
     * call only for a tool it is offered that asks for approval), so every
     * later request would send it unanswered. A person who denied the call
     * and gave a reason is quoted instead, and a call of the application's
     * step that a person denied without one reads that it was denied. A call
     * the run asked about itself (see askedByRun()) is left to its answer.
     * Returns whether a row was written.
     *
     * @internal Called before a run reads the conversation.
     *
     * @param  Closure(string): ?string  $outcome  the outcome a requested call of this tool name gets, or null to leave it to the resolution
     */
    public function endRequestedCallsNotOffered(Closure $outcome, ?string $runId = null, bool $locked = false): bool
    {
        $step = $this->resolvableStep();
        if ($step === null || $step['assistant']->toolApprovalRequests === []) {
            return false;
        }
        $requested = array_diff_key(
            array_fill_keys(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $step['assistant']->toolApprovalRequests), true),
            array_flip($this->approvalsToGiveAgain()),
        );
        $denials = null;
        $results = [];
        foreach (self::callsWithoutResult($step['assistant']->toolCalls, $step['results']) as $call) {
            $reason = isset($requested[$call->id]) ? $named[$call->name] = $outcome($call->name) : null;
            if ($reason === self::NOT_GATED_RESULT && $this->askedByRun($step['assistant'], $step['position'], $call)) {
                // The run asked for this approval itself: the answer decides the call.
                continue;
            }
            if ($reason === self::NOT_GATED_RESULT && self::recordedByHost($step['assistant'])) {
                // The application recorded the step: it may have run the call,
                // unless a person refused it. What is stored is what is sent.
                $reason = $this->settledCalls($this->unreplayableRows()['omit'], [])['texts'][$step['position']][$call->id] ?? self::INTERRUPTED_RESULT;
            }
            if ($reason !== null) {
                $denials ??= $this->denialReasons($step['assistant']);
                $reason = $denials[$call->id] ?? $reason;
                $results[] = new ToolResult(
                    toolCallId: $call->id,
                    toolName: $call->name,
                    args: $call->argumentsForResult(),
                    result: $reason,
                    toolCallResultId: $call->resultId,
                );
            }
        }
        if ($results === []) {
            return false;
        }

        if (! $locked) {
            return $this->deciding(fn (): bool => $this->endRequestedCallsNotOffered(static fn (string $name): ?string => $named[$name] ?? null, $runId, true));
        }
        $this->writeRows([new ToolResultMessage($results)], $runId, null, false, $step['position'], false, true);

        return true;
    }

    /** What a requested call is answered with that nobody decided before a run read the conversation. */
    public const NO_ANSWER_RESULT = 'No approval response provided';

    /**
     * Store the result of each requested call of the paused step that nobody
     * decided, for a tool `$asks` names. Decided and written under the lock
     * the session's decisions take: a decision stored before counts, and a
     * later one is refused with an error. A call whose approval has to be
     * given again (see approvalsToGiveAgain()) may have run, and its result
     * says so. A call whose question is not clear is left to the resolution,
     * unless only a question that names no call of the step makes it so.
     * Before that, under the same lock, each call `$outcome` gives a text for
     * is ended with it (see endRequestedCallsNotOffered()).
     *
     * @internal Called by a run before it reads the conversation.
     *
     * @param  Closure(string): bool  $asks
     * @param  Closure(string): ?string  $outcome
     * @return list<ToolResult> the results of the calls nobody decided
     */
    public function endUnansweredCalls(Closure $asks, Closure $outcome, string $runId): array
    {
        return $this->deciding(function () use ($asks, $outcome, $runId): array {
            $this->endRequestedCallsNotOffered($outcome, $runId, true);
            $step = $this->resolvableStep();
            $open = $step === null || $step['assistant']->toolApprovalRequests === [] ? [] : $this->callsWithoutResult($step['assistant']->toolCalls, $step['results']);
            if ($step === null || $open === []) {
                return [];
            }
            $standing = $this->recordedDecisions();
            $again = $this->approvalsToGiveAgain();
            $states = $this->approvalStates();
            $results = $unconfirmed = [];
            foreach ($open as $call) {
                foreach ($step['assistant']->toolApprovalRequests as $request) {
                    $asked = $states[$request->approvalId] ?? [];
                    if ($request->toolCallId === $call->id && isset($again[$request->approvalId])) {
                        $unconfirmed[] = $this->interruptedResult($call);

                        break;
                    }
                    if ($request->toolCallId === $call->id && ! isset($standing[$request->approvalId]) && count($asked) === 1 && $asks($call->name)
                        && (! $asked[0]['several'] || $this->askedElsewhere($step, $request->approvalId, $call->id) === UnclearQuestion::NAMES_NO_CALL)) {
                        $results[] = new ToolResult($call->id, $call->name, $call->argumentsForResult(), self::NO_ANSWER_RESULT, $call->resultId);

                        break;
                    }
                }
            }
            if ($results !== [] || $unconfirmed !== []) {
                $this->writeRows([new ToolResultMessage([...$results, ...$unconfirmed])], $runId, null, false, $step['position'], false, true);
            }

            return $results;
        });
    }

    /**
     * The reasons people gave when they denied calls of this step, by call id.
     * The first denial of an approval stands. Where the call may have run, that
     * is said too (see settledCalls()).
     *
     * @return array<string, string>
     */
    private function denialReasons(AssistantMessage $step): array
    {
        $omit = $this->unreplayableRows()['omit'];
        $denied = [];
        foreach ($this->rows([MessageMapper::TYPE_TOOL_RESULT]) as $stored) {
            $row = isset($omit[(int) $stored->position]) ? null : self::storedMessage($stored);
            foreach ($row instanceof ToolResultMessage ? $row->toolApprovalResponses : [] as $decision) {
                if (! $decision->approved) {
                    $denied[$decision->approvalId] ??= (string) $decision->reason;
                }
            }
        }
        $denied = $this->settledCalls($omit, [])['denials'] + $denied;
        $reasons = [];
        foreach ($step->toolApprovalRequests as $request) {
            if (($denied[$request->approvalId] ?? '') !== '') {
                $reasons[$request->toolCallId] = $denied[$request->approvalId];
            }
        }

        return $reasons;
    }

    /** What a requested call of a tool the run does not offer is answered with. */
    public const NOT_OFFERED_RESULT = 'Tool call was not run because its tool is not offered';

    /** What a requested call of a tool that takes no approval is answered with. */
    public const NOT_GATED_RESULT = 'Tool call was not run because its tool does not take approval requests';

    private const NOTHING_ASKED = ['now' => [], 'before' => [], 'answered' => [], 'calls' => [], 'earlier' => []];

    /**
     * `$asked` with the questions and answers of a stored row. `now` holds the
     * newest step's questions, each with the call it is about, or an empty
     * text where the step has no such call; `before` the ids asked or answered
     * under before that step, whose answers count for nothing else; `answered`
     * those answered under since; `calls` that step's calls, each id with its
     * call id; `earlier` both ids of the calls of the steps before it, which a
     * question can name too. An answer from before the step under an id of its
     * calls counts for none. A row that is left out asks nothing now.
     *
     * @param  array{now: array<array-key, string>, before: array<array-key, mixed>, answered: array<array-key, true>, calls: array<array-key, string>, earlier: array<array-key, string>}  $asked
     * @return array{now: array<array-key, string>, before: array<array-key, mixed>, answered: array<array-key, true>, calls: array<array-key, string>, earlier: array<array-key, string>}
     */
    private static function askedWith(array $asked, mixed $stored, bool $leftOut): array
    {
        $payload = is_object($stored) && is_array($stored->payload ?? null) ? $stored->payload : [];
        $type = is_object($stored) ? (string) ($stored->type ?? '') : '';
        $questions = $type === MessageMapper::TYPE_ASSISTANT ? array_column(StoredAnswer::questions($payload['tool_approval_requests'] ?? null), 'tool_call_id', 'approval_id') : [];
        if ($leftOut) {
            return ['before' => $asked['before'] + $questions] + $asked;
        }
        if ($type === MessageMapper::TYPE_ASSISTANT && ($payload['tool_calls'] ?? []) !== []) {
            $calls = [];
            foreach ((array) $payload['tool_calls'] as $call) {
                if (is_array($call) && is_string($call['id'] ?? null)) {
                    $calls[$call['id']] = self::idText($call['result_id'] ?? null);
                }
            }
            $ids = self::bothIds($calls);
            $asked['earlier'] += self::bothIds($asked['calls']);
            $asked['before'] = array_filter($asked['before'] + $asked['now'] + $asked['answered'],
                static fn (mixed $about, int|string $id): bool => $about !== true || ! isset($ids[$id]), ARRAY_FILTER_USE_BOTH);
            // One that names no call here and was asked before is the earlier one.
            $questions = array_filter($questions, static fn (string $call, int|string $id): bool => isset($ids[$call]) || ! isset($asked['before'][$id]), ARRAY_FILTER_USE_BOTH);
            $asked = ['now' => [], 'answered' => [], 'calls' => $calls] + $asked;
        } else {
            $questions = array_diff_key($questions, $asked['before']);
        }
        $known = $asked['calls'] + $asked['earlier'];
        $asked['now'] += array_map(static function (string $call) use ($asked, $known): string {
            // The call id of one call of the step says the same as its own id.
            $named = $call === '' || isset($asked['calls'][$call]) ? [] : array_keys($asked['calls'], $call, true);

            return $named === [] ? (isset($known[$call]) ? $call : '') : (count($named) === 1 ? (string) $named[0] : '');
        }, $questions);
        $asked['answered'] += array_fill_keys(array_column(StoredAnswer::ofRow($type, $payload), 'approval_id'), true);

        return $asked;
    }

    /**
     * @param  array<array-key, string>  $calls  the call ids, by id
     * @return array<array-key, string> with each call id as a key too
     */
    private static function bothIds(array $calls): array
    {
        return $calls + array_fill_keys(array_filter($calls, static fn (string $id): bool => $id !== ''), '');
    }

    /** @return array<array-key, string> the call each question of `$row` is about, by approval id */
    private static function questionsOf(AssistantMessage $row): array
    {
        return array_column(array_map(static fn (ToolApprovalRequest $request): array => [$request->approvalId, $request->toolCallId], $row->toolApprovalRequests), 1, 0);
    }

    /**
     * What each question reads that a denial of `$id` counts for: the one it
     * names, else those of a call it names, and every one of the newest step
     * when it names nothing or a question about no call of the step. Then it
     * reads that the answer was not clear, or the person's reason when the
     * denial has no id. So does the question of a call that has the own id of
     * the named one as its call id. An id that no call of the step has as its
     * own names the call that has it as its call id. When several questions
     * can be meant then, each reads that the answer was not clear.
     *
     * @param  array{now: array<array-key, string>, before: array<array-key, mixed>, answered: array<array-key, true>, calls: array<array-key, string>, earlier: array<array-key, string>}  $asked  see askedWith()
     * @return array<array-key, ?string> by approval id
     */
    private static function denied(string $id, ?string $reason, array $asked): array
    {
        $about = $asked['now'][$id] ?? (isset($asked['before'][$id]) ? $id : '');
        $named = $id === '' ? array_keys($asked['now']) : ($about === '' ? array_keys($asked['now'], $id, true) : [$id]);

        if ($id !== '' && $named === []) {
            $byCallId = isset($asked['now'][$id]) || isset($asked['calls'][$id]) ? [] : array_filter($asked['now'], static fn (string $call): bool => ($asked['calls'][$call] ?? '') === $id);
            if ($byCallId !== []) {
                return array_fill_keys(array_keys($byCallId), count($byCallId) === 1 ? $reason : StoredAnswer::UNCLEAR) + array_fill_keys(array_keys(self::alikeAsNumbers($id, $asked['now'])), StoredAnswer::UNCLEAR);
            }

            return [$id => $reason] + array_fill_keys(array_keys($asked['now']), StoredAnswer::UNCLEAR);
        }
        $also = $id === '' || $about !== '' ? [] : array_filter($asked['now'], static fn (string $call): bool => ($asked['calls'][$call] ?? '') === $id);

        return array_fill_keys($named, $reason) + array_fill_keys(array_keys($also + self::alikeAsNumbers($id, $asked['now'])), StoredAnswer::UNCLEAR);
    }

    /**
     * @param  array<array-key, string>  $questions  by approval id
     * @return array<array-key, string> those whose id is `$id` (see alike())
     */
    private static function alikeAsNumbers(string $id, array $questions): array
    {
        return array_filter($questions, static fn (int|string $asked): bool => self::alike($id, (string) $asked), ARRAY_FILTER_USE_KEY);
    }

    /** Whether two approval ids can be one, also once one of them was stored as a number. */
    private static function alike(string $one, string $other): bool
    {
        return $one === $other || StoredEntries::rounded($one) === $other || $one === StoredEntries::rounded($other);
    }

    /**
     * The answers a row that holds no results has (see StoredAnswer::ofRow()).
     *
     * @return list<ToolApprovalResponse>
     */
    private static function answersOf(mixed $stored): array
    {
        return array_map(static fn (array $answer): ToolApprovalResponse => new ToolApprovalResponse($answer['approval_id'], false, $answer['reason']), is_object($stored) ? StoredAnswer::ofRow((string) ($stored->type ?? ''), $stored->payload ?? null) : []);
    }

    /**
     * `$row` with each denial given to the questions it counts for (see denied()).
     *
     * @param  array{now: array<array-key, string>, before: array<array-key, mixed>, answered: array<array-key, true>, calls: array<array-key, string>, earlier: array<array-key, string>}  $asked  see askedWith()
     */
    private static function withDenialsNamed(ToolResultMessage $row, array $asked): ToolResultMessage
    {
        $named = [];
        foreach ($row->toolApprovalResponses as $response) {
            foreach ($response->approved ? [$response->approvalId => null] : self::denied($response->approvalId, $response->reason, $asked) as $id => $reason) {
                $named[] = (string) $id === $response->approvalId ? $response : new ToolApprovalResponse((string) $id, false, $reason);
            }
        }

        return $named === array_values($row->toolApprovalResponses) ? $row : new ToolResultMessage($row->toolResults, $named);
    }

    /** The texts Prism gives a call it did not run. */
    private const NOT_RUN = '/\A(?:Not run: |Tool call was not run |No approval response provided\z|Not approved: the stored answer|Tool call arguments for tool \S+ (?:are not|cannot be used))/';

    /** What a denied call reads when the person gave no reason, as core says it. */
    public const DENIED_RESULT = 'User denied tool execution';

    /** What a call reads that a person's Stop kept from starting. */
    public const CANCELLED_RESULT = 'Not run: the run was cancelled.';

    /** What a call reads whose plan was cancelled before it started. */
    public const PLAN_CANCELLED_RESULT = 'Not run: the plan this call was proposed under was cancelled.';

    /** What a call reads whose plan was replaced or gone before it started. */
    public const PLAN_ENDED_RESULT = 'Not run: the plan this call was proposed under is no longer active.';

    /** What an approved call reads when a message was stored after its step before it started. */
    public const PASSED_RESULT = 'Tool call was not run because a message followed its approval';

    /**
     * Run `$decide` with this thread's row locked, in one transaction: a
     * call's started row takes the same lock (see recordStarted()), so what
     * `$decide` reads still holds when it writes.
     *
     * @internal The session's decisions only.
     *
     * @template T
     *
     * @param  Closure(): T  $decide
     * @return T
     */
    public function deciding(Closure $decide): mixed
    {
        return $this->getConnection()->transaction(function () use ($decide): mixed {
            // Locks the thread ROW so a concurrent recorder waits instead of
            // reading the same max. A no-op on SQLite, which is why the suite
            // cannot exercise this and why the guarantee lives in the database.
            $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->first();
            try {
                return $this->withReading($decide);
            } finally {
                self::$written++;
            }
        });
    }

    /**
     * How far each approval's call is, by approval id, in the order of the
     * steps that asked for it. `state` is:
     *  - `open`: a call it can mean has no result, and none has started;
     *  - `partly_started`: one it can mean has started, and one has not;
     *  - `started`: every call it can mean has started;
     *  - `answered`: they have a result, and no start is recorded;
     *  - `ended`: the same, and the result is one the harness gave.
     * `passed` says a reply without calls follows the step, `last` that no
     * later step with calls does, and `several` that a question stored in a
     * row of its own can mean the same call, or holds the same approval id
     * (see askedElsewhere()): then no approval runs it. `named` says that the
     * question names a call of its step, and `copied` that an earlier row
     * holds that call (see copiedCallsIn()): then no approval runs it either. A
     * result the application recorded under an id an earlier step used too is
     * not counted: it can be the earlier call's.
     *
     * @internal The session's decisions only.
     *
     * @return array<string, non-empty-list<array{state: string, passed: bool, last: bool, several: bool, named: bool, copied: bool}>>
     */
    public function approvalStates(): array
    {
        $states = $seen = [];
        $steps = array_reverse(iterator_to_array($this->stepsNewestFirst(), false));
        // Read once, not for each step.
        $copies = $this->copiedCalls();
        foreach ($steps as $index => $step) {
            ['assistant' => $assistant, 'asked' => $asked, 'started' => $started] = $step;
            $open = array_fill_keys(array_map(static fn (ToolCall $call): string => $call->id, $this->callsWithoutResult($assistant->toolCalls, $step['results'])), true);
            $open += array_diff_key(array_intersect_key($step['unnamed'], $seen), $started);
            $named = array_fill_keys(array_map(static fn (ToolCall $call): string => $call->id, $assistant->toolCalls), true);
            $seen += $named;
            $ended = [];
            foreach ($step['results'] as $result) {
                if (in_array($result->result, [self::NOT_OFFERED_RESULT, self::NOT_GATED_RESULT, self::REPLACED_REASON, self::PASSED_RESULT, self::INTERRUPTED_RESULT, self::EARLIER_INTERRUPTED_RESULT], true)) {
                    $ended[$result->toolCallId] = true;
                }
                // A call the current mode stopped right before it ran did not
                // start, though its started row is written.
                if (in_array($result->result, [self::NOT_OFFERED_RESULT, sprintf(CurrentModeTool::ASKS_NOW, $result->toolName)], true)) {
                    $ended[$result->toolCallId] = true;
                    unset($started[$result->toolCallId]);
                }
            }
            $questions = [...$assistant->toolApprovalRequests, ...$asked];
            $copied = $copies[$step['position']] ?? [];
            $own = array_column(array_map(static fn (ToolApprovalRequest $request): array => [$request->approvalId, $request->toolCallId], $assistant->toolApprovalRequests), 1, 0);
            $elsewhere = array_filter($own, fn (string $call, int|string $approval): bool => $index === count($steps) - 1 && $this->askedElsewhere($step, (string) $approval, $call) !== null, ARRAY_FILTER_USE_BOTH);
            foreach ($questions as $request) {
                $id = $request->toolCallId;
                $apart = in_array($request, $asked, true);
                $states[$request->approvalId][] = [
                    'state' => match (true) {
                        ! isset($named[$id]) || isset($open[$id]) => isset($started[$id]) ? 'partly_started' : 'open',
                        isset($started[$id]) => 'started',
                        isset($ended[$id]) => 'ended',
                        default => 'answered',
                    },
                    'passed' => $step['replied'] !== null,
                    'last' => $index === count($steps) - 1,
                    'named' => isset($named[$id]),
                    'copied' => in_array($id, $copied, true),
                    'several' => isset($elsewhere[$request->approvalId]) || array_filter($questions, static fn (ToolApprovalRequest $other): bool => $other->approvalId !== $request->approvalId
                        && ($apart || in_array($other, $asked, true))
                        && ($other->toolCallId === $id || EmptyCallId::is($other->toolCallId))) !== [],
                ];
            }
        }

        return $states;
    }

    /**
     * Whether a question in a row without calls leaves open what an answer to
     * `$approvalId` means for this call of `$step`. Behind the step it holds
     * the same approval id for another call, or another approval id for this
     * call, by either of its ids, or for no call of the step. Before the
     * step it holds the same approval id, in a row without calls or in a step
     * that is left out. No approval starts the call then; a denial stands. The
     * table is read, so a history shortened for the request hides no question.
     * Two approval ids that can be one count as the same here (see alike()).
     *
     * A question of the step itself that names none of its calls does the
     * same. Neither does when an earlier step asked under its approval id, and
     * one about a call of an earlier step only until it is answered, or when a
     * user message stands between the step and that answer.
     *
     * @param  array{assistant: AssistantMessage, position: int, asked: list<ToolApprovalRequest>, decided: array<string, int>, ...}  $step
     * @return ?string what the call reads then, or null when nothing leaves it open
     */
    private function askedElsewhere(array $step, string $approvalId, string $callId): ?string
    {
        $calls = $step['assistant']->toolCalls;
        $names = static fn (ToolApprovalRequest $question, ToolCall $call): bool => in_array($question->toolCallId, [$call->id, $call->resultId], true);
        foreach ($step['asked'] as $other) {
            if (($other->toolCallId !== $callId && self::alike($other->approvalId, $approvalId))
                || ($other->approvalId !== $approvalId && (EmptyCallId::is($other->toolCallId) || array_filter($calls, static fn (ToolCall $call): bool => $call->id === $callId && $names($other, $call)) !== []))) {
                return UnclearQuestion::TEXT;
            }
        }
        $own = array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId, $step['assistant']->toolApprovalRequests);
        $before = null;
        foreach ([[false, $step['assistant']->toolApprovalRequests], [true, $step['asked']]] as [$later, $questions]) {
            foreach ($questions as $other) {
                $id = $other->approvalId;
                if (($later ? in_array($id, $own, true) : $id === $approvalId) || array_filter($calls, static fn (ToolCall $call): bool => $names($other, $call)) !== []) {
                    continue;
                }
                $before ??= $this->standsBefore($step['position']);
                $answered = $step['decided'][$id] ?? null;
                $holds = match (true) {
                    ! isset($before['calls'][$other->toolCallId]) => ! isset($before['asked'][$id]),
                    $answered === null => ! isset($before['answered'][$id]),
                    default => $this->storedMessages()->where('type', MessageMapper::TYPE_USER)->where('position', '>', $step['position'])->where('position', '<', $answered)->exists(),
                };
                if ($holds) {
                    return UnclearQuestion::NAMES_NO_CALL;
                }
            }
        }
        $omit = $this->unreplayableRows()['omit'];
        foreach ($this->storedMessages()->where('type', MessageMapper::TYPE_ASSISTANT)->where('position', '<', $step['position'])->cursor() as $stored) {
            $payload = is_array($stored->payload ?? null) ? $stored->payload : [];
            if ((($payload['tool_calls'] ?? []) === [] || isset($omit[(int) $stored->position]))
                && array_filter(array_column(StoredAnswer::questions($payload['tool_approval_requests'] ?? null), 'approval_id'), static fn (string $id): bool => self::alike($id, $approvalId)) !== []) {
                return UnclearQuestion::TEXT;
            }
        }

        return null;
    }

    /**
     * What is stored before the step at `$position`: both ids of each call,
     * the approval ids a step asked under, and those that were answered.
     *
     * @return array{calls: array<array-key, true>, asked: array<array-key, true>, answered: array<array-key, true>}
     */
    private function standsBefore(int $position): array
    {
        $before = ['calls' => [], 'asked' => [], 'answered' => []];
        foreach ($this->rows() as $stored) {
            if ((int) $stored->position >= $position) {
                break;
            }
            $payload = is_array($stored->payload ?? null) ? $stored->payload : [];
            $calls = is_array($payload['tool_calls'] ?? null) ? array_filter($payload['tool_calls'], is_array(...)) : [];
            $ids = array_filter([...array_column($calls, 'id'), ...array_column($calls, 'result_id')], static fn (mixed $id): bool => is_string($id) && ! EmptyCallId::is($id));
            $before['calls'] += array_fill_keys($ids, true);
            if ($calls !== []) {
                $before['asked'] += array_fill_keys(array_column(StoredAnswer::questions($payload['tool_approval_requests'] ?? null), 'approval_id'), true);
            }
            $before['answered'] += array_fill_keys(array_column(StoredAnswer::ofRow((string) $stored->type, $payload), 'approval_id'), true);
        }

        return $before;
    }

    /**
     * Ends the open calls of the paused step that a person's Stop, or their
     * plan being replaced, kept from starting, before a turn reads the conversation:
     * the model reads the text `$stopped` gives. Left to the outcomes that say so: a call
     * whose start is stored, or that an earlier version or the application
     * may have run, and one a person refused.
     *
     * @internal
     *
     * @param  Closure(string): ?string  $stopped  what the call of the approval with this id reads, or null when nothing stopped it
     */
    public function endCancelledCalls(Closure $stopped, string $runId, bool $locked = false): void
    {
        [$position, $results] = $this->cancelledCalls($stopped);
        if ($results === []) {
            return;
        }
        if (! $locked) {
            $this->deciding(function () use ($stopped, $runId): void {
                $this->endCancelledCalls($stopped, $runId, true);
            });

            return;
        }
        $this->writeRows([new ToolResultMessage($results)], $runId, null, false, $position, false, true);
    }

    /**
     * What each open call reads that {@see self::endCancelledCalls()} ends, as
     * its result, and the position of its step. Reads only.
     *
     * @internal
     *
     * @param  Closure(string): ?string  $stopped  as endCancelledCalls() takes it
     * @return array{int, list<ToolResult>}
     */
    public function cancelledCalls(Closure $stopped): array
    {
        return $this->readOnce(function () use ($stopped): array {
            $step = $this->resolvableStep();
            $results = [];
            foreach ($step === null || $step['assistant']->toolApprovalRequests === [] ? [] : $this->callsWithoutResult($step['assistant']->toolCalls, $step['results']) as $call) {
                if (isset($step['started'][$call->id]) || $this->hostCallMayHaveRun($step['assistant'], $call, forWrite: false)) {
                    continue;
                }
                foreach ($step['assistant']->toolApprovalRequests as $request) {
                    if ($request->toolCallId === $call->id && ! isset($this->approvalsToGiveAgain()[$request->approvalId])
                        && ($this->recordedDecisions()[$request->approvalId] ?? null) !== false && ($stop = $stopped($request->approvalId)) !== null) {
                        $results[] = new ToolResult($call->id, $call->name, $call->argumentsForResult(), $stop, $call->resultId);

                        break;
                    }
                }
            }

            return [$step['position'] ?? 0, $results];
        });
    }

    /**
     * Give each approved call of the paused step that an assistant message
     * followed before it started its one stored outcome: it does not run. It
     * reads PASSED_RESULT where the reply stands after the approval and this
     * thread records starts and shows none, and INTERRUPTED_RESULT elsewhere.
     *
     * @internal Called by every turn before it reads the conversation.
     *
     * @return list<array{approval_id: string, tool_call_id: string, result: string}>
     */
    public function endCallsAMessageFollowed(string $runId, bool $locked = false): array
    {
        $step = $this->resolvableStep();
        if ($step === null || $step['replied'] === null) {
            return [];
        }
        $records = $step['records'] && ! self::recordedByHost($step['assistant']);
        // endUnansweredCalls() closes a call whose approval has to be given again.
        $standing = array_diff_key($this->recordedDecisions(), $this->approvalsToGiveAgain());
        $ended = $results = [];
        foreach ($this->callsWithoutResult($step['assistant']->toolCalls, $step['results']) as $call) {
            foreach ($step['assistant']->toolApprovalRequests as $request) {
                if ($request->toolCallId === $call->id && ($standing[$request->approvalId] ?? false)) {
                    $text = $records && ($step['decided'][$request->approvalId] ?? $step['replied']) < $step['replied'] ? self::PASSED_RESULT : self::INTERRUPTED_RESULT;
                    $results[] = new ToolResult($call->id, $call->name, $call->argumentsForResult(), $text, $call->resultId);
                    $ended[] = ['approval_id' => $request->approvalId, 'tool_call_id' => $call->id, 'result' => $text];

                    break;
                }
            }
        }
        if ($results !== [] && ! $locked) {
            return $this->deciding(fn (): array => $this->endCallsAMessageFollowed($runId, true));
        }
        if ($results !== []) {
            $this->writeRows([new ToolResultMessage($results)], $runId, null, false, $step['position'], false, true);
        }

        return $ended;
    }

    /** The position of the step a run would resolve, or null. @internal */
    public function pausedStepPosition(): ?int
    {
        return $this->resolvableStep()['position'] ?? null;
    }

    /** The payload key marking a harness row of new outcomes only: it restates no earlier result. */
    public const NEW_OUTCOMES = 'harness_new_outcomes';

    /** The payload key naming the step a harness result row answers. */
    public const ANSWERS_STEP = 'harness_answers_step';

    /**
     * Whether `$row`, stored at `$at`, validly answers the step at `$position`:
     * an earlier tool-call step with a call of each result's id and tool name,
     * and not one of the rows left out.
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     */
    private function answersStep(ToolResultMessage $row, int $position, int $at, array $omit): bool
    {
        if ($position >= $at || isset($omit[$position])) {
            return false;
        }
        $stored = $this->rowAt($position);
        $step = $stored === null ? null : self::storedMessage($stored);
        if (! $step instanceof AssistantMessage || $step->toolCalls === []) {
            return false;
        }
        $calls = array_map(static fn (ToolCall $call): string => $call->id."\0".$call->name, $step->toolCalls);
        foreach ($row->toolResults as $result) {
            if (! in_array($result->toolCallId."\0".$result->toolName, $calls, true)) {
                return false;
            }
        }

        return true;
    }

    /** The position of the newest tool-call step `$runId` recorded, or null. */
    private function newestStepOf(?string $runId): ?int
    {
        $omit = $this->unreplayableRows()['omit'];
        if ($runId === null) {
            return null;
        }
        foreach ($this->storedMessages()->where('type', MessageMapper::TYPE_ASSISTANT)->where('run_id', $runId)->reorder('position', 'desc')->cursor() as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            $message = self::storedMessage($stored);
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                return (int) $stored->position;
            }
        }

        return null;
    }

    /** A stored row as a Prism message, or null when the row cannot be read. */
    private static function storedMessage(mixed $stored): ?Message
    {
        $type = is_object($stored) ? ($stored->type ?? null) : null;
        $payload = is_object($stored) ? ($stored->payload ?? null) : null;

        if (! is_object($stored) || ! is_string($type) || ! is_array($payload)) {
            return null;
        }
        if (self::$reading === null) {
            return MessageMapper::fromArray($type, $payload);
        }
        /** @var \WeakMap<object, Message> $messages */
        $messages = self::$reading['messages'] ??= new \WeakMap;

        return $messages[$stored] ??= MessageMapper::fromArray($type, $payload);
    }

    /**
     * The steps not left out, by position, each with the rows that matter to
     * it (see rowsOfSteps()) among the assistant rows, read once.
     *
     * @return array<int, array{AssistantMessage, array<int, mixed>}>
     */
    private function stepsWithRows(): array
    {
        $omit = $this->unreplayableRows()['omit'];
        $rows = $steps = [];
        foreach ($this->rows([MessageMapper::TYPE_ASSISTANT]) as $stored) {
            $position = (int) $stored->position;
            if (isset($omit[$position])) {
                continue;
            }
            $rows[$position] = $stored;
            $message = self::storedMessage($stored);
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $steps[$position] = $message;
            }
        }
        $of = $this->rowsOfSteps($steps, $rows);

        $with = [];
        foreach ($steps as $position => $step) {
            $with[$position] = [$step, $of[$position]];
        }

        return $with;
    }

    /**
     * For each step, the rows stepReason(), misPairedRows() and
     * rowsAnswering() can find something in: the rows up to the next step,
     * the tool result rows that name it, and the first row using each of its
     * calls' ids. Asked with these instead of all rows, a conversation does
     * not cost the square of its length.
     *
     * @param  array<int, AssistantMessage>  $steps  by position
     * @param  array<int, mixed>  $rows  stored rows by position, ascending
     * @return array<int, array<int, mixed>> by the step's position
     */
    private function rowsOfSteps(array $steps, array $rows): array
    {
        $across = PairingFormat::byCallIdAcrossRequest($this->replayProvider());
        $of = $first = [];
        $current = null;
        foreach ($rows as $at => $row) {
            $type = $row->type ?? null;
            foreach ($type === MessageMapper::TYPE_ASSISTANT ? self::sentCalls($row) : [] as $call) {
                $first[$across ? ($call->resultId ?? $call->id) : $call->id] ??= $at;
            }
            $current = isset($steps[$at]) ? $at : $current;
            $payload = $type === MessageMapper::TYPE_TOOL_RESULT ? ($row->payload ?? null) : null;
            $named = is_array($payload) ? ($payload[self::ANSWERS_STEP]['position'] ?? null) : null;
            foreach ([$current, $named] as $step) {
                if (is_int($step) && isset($steps[$step])) {
                    $of[$step][$at] = $row;
                }
            }
        }
        foreach ($steps as $position => $step) {
            foreach ($step->toolCalls as $call) {
                $at = $first[$across ? ($call->resultId ?? $call->id) : $call->id] ?? $position;
                $of[$position][$at] = $rows[$at];
            }
        }

        return $of;
    }

    /**
     * Whether a step repeats an id within the step (a call's id, a call's
     * result id, the call id a request names, or a request's approval id,
     * {@see StepCallIds::repeat()}), has a call with an empty id, or, given
     * its position, reuses the call id of a step stored before it
     * ({@see reusesEarlierCallId()}). An empty id is an id.
     */
    private function stepRepeatsCallIds(AssistantMessage $step, ?int $position = null): bool
    {
        return StepCallIds::repeat($step) || $this->stepHasEmptyCallId($step)
            || ($position !== null && $this->reusesEarlierCallId($step, $position, null));
    }

    /**
     * Whether a call of the step reuses the call id of a step stored before
     * it, on a format that pairs results by call id (see pairingKey()): the
     * later step is not sent with the earlier one. The earlier step stays as stored.
     *
     * @param  array<int, mixed>|null  $rows  stored rows by position, or null to read the rows not left out
     */
    private function reusesEarlierCallId(AssistantMessage $step, int $position, ?array $rows): bool
    {
        if (PairingFormat::byName($this->replayProvider())) {
            return false;
        }
        $across = PairingFormat::byCallIdAcrossRequest($this->replayProvider());
        $mine = [];
        foreach ($step->toolCalls as $call) {
            $mine[$across ? ($call->resultId ?? $call->id) : $call->id] = true;
        }
        if ($rows === null) {
            $omit = $this->unreplayableRows()['omit'];
            $rows = [];
            foreach ($this->storedMessages()->where('type', MessageMapper::TYPE_ASSISTANT)->where('position', '<', $position)->reorder('position')->cursor() as $stored) {
                if (! isset($omit[(int) $stored->position])) {
                    $rows[(int) $stored->position] = $stored;
                }
            }
        }
        foreach ($rows as $at => $row) {
            if ($at >= $position || ($row->type ?? null) !== MessageMapper::TYPE_ASSISTANT) {
                continue;
            }
            foreach (self::sentCalls($row) as $call) {
                if (isset($mine[$across ? ($call->resultId ?? $call->id) : $call->id])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The calls of a stored assistant row as replay sends it, read once per
     * row: every later step of a conversation asks for them.
     *
     * @return array<array-key, ToolCall>
     */
    private static function sentCalls(object $row): array
    {
        /** @var \WeakMap<object, array<array-key, ToolCall>>|null $read */
        static $read = null;
        $read ??= new \WeakMap;
        if (! isset($read[$row])) {
            $message = self::storedMessage($row);
            $read[$row] = $message instanceof AssistantMessage ? self::sentForm($message)->toolCalls : [];
        }

        return $read[$row];
    }

    /**
     * Whether a call of the step has an empty id (see EmptyCallId), on a
     * format that pairs results by call id: no result can name such a call,
     * so its step is ended as one whose ids repeat is.
     */
    private function stepHasEmptyCallId(AssistantMessage $step): bool
    {
        if (PairingFormat::byName($this->replayProvider())) {
            return false;
        }
        foreach ($step->toolCalls as $call) {
            if (EmptyCallId::is($call->id)) {
                return true;
            }
        }

        return false;
    }

    /** The payload key of a recovery row naming the step it marks unreplayable (see recoverRepeatedIdSteps()). */
    public const UNREPLAYABLE = 'unreplayable';

    /** The payload key carrying the code of a denial recovery recorded. */
    public const RECOVERY_DENIAL = 'recovery_denial';

    /** The payload key marking a row the harness itself wrote. */
    public const HARNESS = 'harness';

    /** The code recovery records on each call it ends and each request it denies. */
    public const RECOVERED_CODE = 'recovered_unreplayable';

    /** The code recovery records on a call that may have run: one a run started, or one no request asked approval for, with no result. */
    public const UNCONFIRMED_CODE = 'prior_run_unconfirmed';

    /** The result and denial reason of a call whose step was marked unreplayable because two of its calls shared an id. */
    public const RECOVERED_REASON = 'Tool call was not run because its step cannot be replayed: two of its calls shared an id';

    /** The result and denial reason of a call whose step was marked unreplayable because a call of it reuses an id of an earlier step's call. */
    public const RECOVERED_REUSED_REASON = 'Tool call was not run because its step cannot be replayed: it reuses an id of an earlier step\'s call';

    /** The result and denial reason of a call whose step was marked unreplayable because core refuses its stored content. */
    public const RECOVERED_MISMATCH_REASON = 'Tool call was not run because its step cannot be replayed: its stored content does not match its calls';

    /** The result and denial reason of a call whose step was marked unreplayable because it holds an empty id. */
    public const RECOVERED_EMPTY_ID_REASON = 'Tool call was not run because its step cannot be replayed: it holds an empty tool call id';

    /** @var array<string, string> */
    private const RECOVERY_REASONS = [
        'repeated_call_id' => self::RECOVERED_REASON,
        'stored_content_mismatch' => self::RECOVERED_MISMATCH_REASON,
        'empty_call_id' => self::RECOVERED_EMPTY_ID_REASON,
    ];

    /**
     * Why a stored step cannot be replayed, asked as a received step is
     * ({@see StepCallIds::unreplayable()}), for the provider this thread's
     * session sends to, of the step as replay sends it (see sentForm()).
     * Null when it can be.
     */
    private function unreplayableReason(AssistantMessage $step): ?string
    {
        if (($step->additionalContent[self::HOST_ROW] ?? null) !== true && FallbackCalls::served($step) === null) {
            return 'stored_content_mismatch';
        }

        return StepCallIds::unreplayable(self::sentForm($step), $this->replayProvider());
    }

    /**
     * A stored step as replay sends it: a row the harness recorded as
     * stored, a row a host recorded from its own text and calls (see
     * withOwnProviderContent()).
     */
    private static function sentForm(AssistantMessage $step): AssistantMessage
    {
        if (($step->additionalContent[self::HOST_ROW] ?? null) !== true) {
            return FallbackCalls::served($step) ?? $step;
        }
        $sent = self::withOwnProviderContent($step);

        return $sent instanceof AssistantMessage ? $sent : $step;
    }

    /**
     * Why the stored step at `$position` cannot be replayed with the rows
     * answering it (before `$next`): its own reason, else a result row
     * answering one of its calls under another key than core pairs that
     * call's result by (`stored_content_mismatch`). Null when it can be.
     *
     * @param  array<int, mixed>  $rows  stored rows by position
     */
    private function stepReason(AssistantMessage $step, int $position, int $next, array $rows): ?string
    {
        return $this->unreplayableReason($step)
            ?? ($this->reusesEarlierCallId($step, $position, $rows) ? 'repeated_call_id' : null)
            ?? ($this->misPairedRows($step, $position, $next, $rows) !== [] ? 'stored_content_mismatch' : null);
    }

    /**
     * The stored results a request leaves out because their call already has
     * another result, by row position: the index of each result left out and
     * the key of the call it names (its result id, else its id). A call has one
     * outcome. Of the results naming a call (see resultNamesCall()) whose
     * content differs, one is sent: a result the harness wrote for the step
     * (its answers-step mark) over a host's, and between results of the same
     * kind the first in store order. The others stay stored, unchanged, and
     * recoverRepeatedIdSteps() reports them. The same result stored again is
     * one result. Formats that pair results by tool name cannot tell such
     * results apart and are not judged, nor is a step whose calls share an
     * id or hold an empty one, or that recovery would mark: those are judged
     * by stepReason().
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     * @param  array<int, array<int, ToolResult|false>>|null  $replacedOutcomes  the results of replacedOpenOutcomes()
     * @return array<int, array<int, string>>
     */
    private function leftOutResults(array $omit, ?array $replacedOutcomes = null): array
    {
        if (PairingFormat::byName($this->replayProvider())) {
            return [];
        }
        $rows = [];
        $steps = [];
        foreach ($this->rows() as $stored) {
            $position = (int) $stored->position;
            if (isset($omit[$position])) {
                continue;
            }
            $rows[$position] = $stored;
            $message = ($stored->type ?? null) === MessageMapper::TYPE_ASSISTANT ? self::storedMessage($stored) : null;
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $steps[$position] = $message;
            }
        }
        $byResultCallId = $this->pairsByResultCallId();
        $positions = array_keys($steps);
        $replacedOutcomes ??= $this->replacedOpenOutcomes($omit)['results'];
        $left = [];
        $of = $this->rowsOfSteps($steps, $rows);
        foreach ($positions as $number => $position) {
            $step = $steps[$position];
            $next = $positions[$number + 1] ?? PHP_INT_MAX;
            if ($this->stepReason($step, $position, $next, $of[$position]) !== null) {
                continue;
            }
            $ids = [];
            foreach ($step->toolCalls as $call) {
                $key = $byResultCallId ? ($call->resultId ?? $call->id) : $call->id;
                if (EmptyCallId::is($call->id) || EmptyCallId::is($key) || isset($ids[$key])) {
                    continue 2;
                }
                $ids[$key] = true;
            }
            /** @var array<int, list<array{int, int, string, bool}>> $named */
            $named = [];
            foreach ($this->rowsAnswering($step, $position, $next, $of[$position]) as $at) {
                if (self::startedMark($rows[$at]) !== null) {
                    continue;
                }
                $message = self::storedMessage($rows[$at]);
                if (! $message instanceof ToolResultMessage) {
                    continue;
                }
                $payload = $rows[$at]->payload;
                $harness = is_array($payload) && is_int($payload[self::ANSWERS_STEP]['position'] ?? null);
                foreach (array_values($message->toolResults) as $index => $result) {
                    if (isset($replacedOutcomes[$at][$index]) && (self::writtenByHarness($rows[$at]) || $result->result === self::EARLIER_INTERRUPTED_RESULT)) {
                        continue;
                    }
                    foreach (array_values($step->toolCalls) as $callIndex => $call) {
                        if (self::resultNamesCall($result, $call, $byResultCallId)) {
                            $content = (string) json_encode([$result->result, $result->artifacts], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
                            $named[$callIndex][] = [$at, $index, $content, $harness];

                            break;
                        }
                    }
                }
            }
            $calls = array_values($step->toolCalls);
            foreach ($named as $callIndex => $results) {
                $kept = array_values(array_filter($results, static fn (array $one): bool => ($replacedOutcomes[$one[0]][$one[1]] ?? null) !== false))[0] ?? $results[0];
                foreach ($results as $result) {
                    if ($result[3]) {
                        $kept = $result;

                        break;
                    }
                }
                foreach ($results as [$at, $index, $content]) {
                    if ($content !== $kept[2]) {
                        $left[$at][$index] = $calls[$callIndex]->resultId ?? $calls[$callIndex]->id;
                    }
                }
            }
        }
        ksort($left);

        return $left;
    }

    /**
     * Each stored row holding a result a request leaves out because its call
     * already has another (see leftOutResults()), with the calls it names.
     * Nothing is written for them.
     *
     * @return list<array{position: int, call_ids: list<string>, reason: string}>
     */
    private function leftOutResultReport(): array
    {
        $report = [];
        foreach ($this->leftOutResults($this->unreplayableRows()['omit']) as $at => $calls) {
            $report[] = ['position' => $at, 'call_ids' => array_values(array_unique($calls)), 'reason' => 'duplicate_tool_result'];
        }

        return $report;
    }

    /**
     * The rows that keep a call of the step from pairing with its result on
     * OpenAI's Responses format, by position: the step's own when it sends a
     * call with no call id, answered or not, else each result row naming
     * another call id. The step is read as replay sends it (see
     * sentForm()). There a call is sent with its call id (with output
     * items, the item's call id, which core requires to be the call's call
     * id, else its id) and its result with the result's call id, so the two
     * pair only when those are the same and not null. Chat Completions and
     * other providers pair a result by the call's id, as the rows answering
     * the step already do.
     *
     * @param  array<int, mixed>  $rows  stored rows by position
     * @return list<int>
     */
    private function misPairedRows(AssistantMessage $step, int $position, int $next, array $rows): array
    {
        if ($step->toolCalls === [] || $this->replayProvider() !== 'openai'
            || (config('prism.providers.openai.api_format') ?? 'responses') !== 'responses') {
            return [];
        }
        $sent = self::sentForm($step);
        $items = $sent->additionalContent['output_items'] ?? null;
        $sentAsItems = is_array($items) && $items !== [];
        $keys = [];
        $culprits = [];
        foreach ($sent->toolCalls as $call) {
            $keys[$call->id] = $sentAsItems ? ($call->resultId ?? $call->id) : $call->resultId;
            if ($keys[$call->id] === null) {
                $culprits[] = $position;
            }
        }
        // Replay places a result row by its answers-step key wherever it
        // sits, so a row after the next step naming this one answers it too.
        $answering = $this->rowsAnswering($step, $position, $next, $rows);
        foreach ($rows as $at => $row) {
            $payload = $row->payload ?? null;
            if ($at >= $next && $row->type === MessageMapper::TYPE_TOOL_RESULT && is_array($payload)
                && ! array_key_exists(self::UNREPLAYABLE, $payload) && ! array_key_exists(self::RECOVERY_DENIAL, $payload)
                && ($payload[self::ANSWERS_STEP]['position'] ?? null) === $position) {
                $answering[] = $at;
            }
        }
        foreach ($answering as $at) {
            $message = self::storedMessage($rows[$at]);
            foreach ($message instanceof ToolResultMessage ? $message->toolResults : [] as $result) {
                $key = $keys[$result->toolCallId] ?? null;
                if ($key !== null && $result->toolCallResultId !== $key) {
                    $culprits[] = $at;
                }
            }
        }

        return array_values(array_unique($culprits));
    }

    /**
     * Every stored row the replay check refuses, by position, with why: an
     * assistant row that cannot be replayed (see unreplayableReason()), and a
     * row keeping a result from pairing with its call (see misPairedRows()).
     * Rows a recovery leaves out are not checked.
     *
     * @internal The suite's check that every row the harness writes passes
     *     its own replay check.
     *
     * @return array<int, string>
     */
    public function replayRefusedRows(): array
    {
        $omit = $this->unreplayableRows()['omit'];
        $rows = [];
        $steps = [];
        foreach ($this->rows() as $stored) {
            $position = (int) $stored->position;
            if (isset($omit[$position])) {
                continue;
            }
            $rows[$position] = $stored;
            $message = ($stored->type ?? null) === MessageMapper::TYPE_ASSISTANT ? self::storedMessage($stored) : null;
            if ($message instanceof AssistantMessage && ($message->toolCalls !== [] || self::carriesProviderContent($message))) {
                $steps[$position] = $message;
            }
        }
        $refused = [];
        $positions = array_keys(array_filter($steps, static fn (AssistantMessage $step): bool => $step->toolCalls !== []));
        foreach ($steps as $position => $step) {
            $reason = $this->unreplayableReason($step);
            if ($reason !== null) {
                $refused[$position] = $reason;

                continue;
            }
            foreach ($this->misPairedRows($step, $position, self::nextStep($positions, $position), $rows) as $at) {
                $refused[$at] = 'stored_content_mismatch';
            }
        }
        ksort($refused);

        return $refused;
    }

    /** Whether a stored assistant row carries any provider content beside the harness's own marks. */
    private static function carriesProviderContent(AssistantMessage $message): bool
    {
        // Any stored provider content at all: replay asks every row whether
        // it can be sent, so recovery asks the same rows.
        return array_diff_key($message->additionalContent, [self::HOST_ROW => true, LeftOutContent::MARK => true]) !== [];
    }

    /**
     * The provider this thread's session sends to: what the run that holds it
     * sends to, else what its next turn would (see Session::providerAt()).
     * Null when none is configured.
     */
    private function replayProvider(): ?string
    {
        return $this->once('provider', $this->configuredProvider(...));
    }

    private function configuredProvider(): ?string
    {
        $key = $this->sessionKeyOrNull();
        // A run that holds the session says itself what it sends to.
        if ($key !== null && ($sending = Session::sendingTo($key)) !== null) {
            return $sending;
        }
        $agents = config('prism-harness.agents', []);
        $agent = is_string($this->agent_id) && is_array($agents) ? ($agents[$this->agent_id] ?? null) : null;
        $provider = is_array($agent) && array_key_exists('provider', $agent) ? $agent['provider'] : config('prism-harness.agent.provider');
        $provider = is_string($provider) && $provider !== '' ? $provider : null;
        if ($key === null) {
            return $provider;
        }
        $stores = app(SessionStoreManager::class);

        return Session::providerAt($key, app(ModeRegistry::class)->forAgent($this->agent_id), $stores->ephemeral(), $stores->durable(), $provider,
            fn (string $run): bool => $this->storedMessages()->where('type', MessageMapper::TYPE_USER)->where('run_id', $run)->exists());
    }

    /**
     * The stored rows no request replays, by position (`omit`), and the
     * recovery rows whose denials stand (`recovery`).
     *
     * A row carrying a recovery key stands as a denial when it is a tool
     * result row the harness wrote (`harness: true`) that names one earlier
     * step, at the same position in its mark and in its answers-step key,
     * and no earlier recovery row named that step. Its denials then count
     * wherever it sits and whatever the thread is later sent with: a call
     * recovery recorded as denied never runs.
     *
     * Its marking is honoured only while that step still cannot be replayed
     * (see stepReason()). Then the step, the tool result rows answering its
     * calls (after it and before the next step with tool calls, naming it,
     * or naming only its calls and approvals) and the row itself are left
     * out. So is a row of results behind a later step that names this one and
     * holds results of its calls only; a denial in it still counts (`ignored`).
     * When the step can be replayed, the row is replayed as the step's
     * results, with its calls still denied, and with `$report` a
     * {@see RecoveryRowIgnored} says its marking was not honoured. Any other
     * such row is left out, only a denial in it counts (`ignored`), and with `$report` a
     * {@see RecoveryRowIgnored} says so.
     * A result row that does not say which call it is for is left out too
     * (see withoutUnplacedResults()), and so is a step that only asks again
     * for calls that wait (see copiesSetAside()).
     *
     * @return array{omit: array<int, true>, recovery: array<int, true>, ignored: array<int, true>}
     */
    private function unreplayableRows(bool $report = false): array
    {
        return $report ? $this->readUnreplayableRows(true) : $this->once('left out', $this->readUnreplayableRows(...));
    }

    /** @return array{omit: array<int, true>, recovery: array<int, true>, ignored: array<int, true>} */
    private function readUnreplayableRows(bool $report = false): array
    {
        $rows = [];
        $candidates = [];
        foreach ($this->rows() as $stored) {
            $rows[(int) $stored->position] = $stored;
            $payload = $stored->payload ?? null;
            if (is_array($payload) && (array_key_exists(self::UNREPLAYABLE, $payload) || array_key_exists(self::RECOVERY_DENIAL, $payload))) {
                $candidates[] = (int) $stored->position;
            }
        }
        if ($candidates === []) {
            return ['omit' => $this->withoutUnplacedResults($rows, $this->copiesSetAside($rows, []), $report), 'recovery' => [], 'ignored' => []];
        }
        $steps = [];
        $answers = [];
        foreach ($rows as $position => $stored) {
            if (($stored->type ?? null) === MessageMapper::TYPE_ASSISTANT) {
                $message = self::storedMessage($stored);
                if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                    $steps[$position] = $message;
                } elseif ($message instanceof AssistantMessage && self::carriesProviderContent($message)) {
                    $answers[$position] = $message;
                }
            }
        }
        $omit = $ignored = [];
        $recovery = [];
        $honoured = [];
        $named = [];
        foreach ($candidates as $at) {
            $payload = $rows[$at]->payload;
            $claimed = is_array($payload[self::UNREPLAYABLE] ?? null) ? ($payload[self::UNREPLAYABLE]['position'] ?? null) : null;
            $claimed = is_int($claimed) ? $claimed : null;
            $stands = $claimed !== null
                && $rows[$at]->type === MessageMapper::TYPE_TOOL_RESULT
                && ($payload[self::HARNESS] ?? null) === true
                && ($payload[self::ANSWERS_STEP]['position'] ?? null) === $claimed
                && isset(self::RECOVERY_REASONS[$payload[self::UNREPLAYABLE]['reason'] ?? ''])
                && $claimed < $at
                && (isset($steps[$claimed]) || isset($answers[$claimed]))
                && ! isset($named[$claimed]);
            if (! $stands) {
                $omit[$at] = $ignored[$at] = true;
                if ($report) {
                    event(new RecoveryRowIgnored($this->sessionKeyOrNull(), $at, $claimed));
                }

                continue;
            }
            // Its denials stand from here on, whatever the step reads as now.
            $named[$claimed] = true;
            $recovery[$at] = true;
            $unreplayable = (isset($steps[$claimed])
                ? $this->stepReason($steps[$claimed], $claimed, self::nextStep(array_keys($steps), $claimed), $rows)
                : $this->unreplayableReason($answers[$claimed])) !== null;
            if ($unreplayable) {
                $honoured[$claimed] = true;
            }
            if ($unreplayable || ! isset($steps[$claimed])) {
                // A row with no calls has no results to replay this with.
                $omit[$at] = true;
            }
            if (! $unreplayable && $report) {
                event(new RecoveryRowIgnored($this->sessionKeyOrNull(), $at, $claimed));
            }
        }
        $positions = array_keys($steps);
        foreach (array_keys($honoured) as $position) {
            $omit[$position] = true;
            if (! isset($steps[$position])) {
                // A row with no calls has no rows answering it.
                continue;
            }
            foreach ($this->rowsAnswering($steps[$position], $position, self::nextStep($positions, $position), $rows) as $at) {
                $omit[$at] = true;
            }
        }
        // The results of such a step are of no other one, also behind a later step.
        foreach ($honoured === [] ? [] : $rows as $at => $stored) {
            $payload = $stored->type === MessageMapper::TYPE_TOOL_RESULT && is_array($stored->payload) ? $stored->payload : [];
            $of = $payload[self::ANSWERS_STEP]['position'] ?? null;
            if (isset($omit[$at]) || ! is_int($of) || $of >= $at || ! isset($honoured[$of], $steps[$of])) {
                continue;
            }
            // Under a step the application stored with the id of the run that
            // wrote the row, it can be of the step before (see newestStepOf()).
            // Then it stays only for calls that are sent, by the ids it was stored with.
            $unsure = ! isset($payload[self::ANSWERS_STEP]['read']) && self::recordedByHost($steps[$of]) && isset($stored->run_id) && $stored->run_id === ($rows[$of]->run_id ?? null);
            $key = static fn (string $id, string $name, ?string $callId): string => $id."\0".$name.($unsure ? "\0".($callId ?? $id) : '');
            $calls = [];
            foreach ($unsure ? array_diff_key($steps, $omit) : [$of => $steps[$of]] as $before => $step) {
                foreach ($before < $at ? $step->toolCalls : [] as $call) {
                    $calls[$key($call->id, $call->name, $call->resultId)] = true;
                }
            }
            $row = $unsure ? MessageMapper::fromArray($stored->type, [...$payload, 'tool_results' => $payload[self::AS_STORED] ?? $payload['tool_results'] ?? []]) : self::storedMessage($stored);
            $results = $row instanceof ToolResultMessage ? $row->toolResults : [];
            $fits = array_filter($results, static fn (ToolResult $result): bool => ! isset($calls[$key($result->toolCallId, $result->toolName, $result->toolCallResultId)])) === [];
            if ($results !== [] && $fits !== $unsure) {
                // A denial in it still counts for its question.
                $omit[$at] = $ignored[$at] = true;
            }
        }

        return ['omit' => $this->withoutUnplacedResults($rows, $omit + $this->copiesSetAside($rows, $omit), $report), 'recovery' => $recovery, 'ignored' => $ignored];
    }

    /**
     * The calls of each step the application recorded that an earlier row
     * holds already (see {@see CopiedCalls::same()}), by the step's position.
     * Every earlier row counts, whoever wrote it and whether its call has a
     * result. Two such calls in one row are not each other's copy.
     *
     * @param  iterable<int, mixed>  $rows  stored rows, ascending
     * @return array<int, list<string>> the ids of those calls, one for each call
     */
    private static function copiedCallsIn(iterable $rows): array
    {
        $earlier = $copied = [];
        foreach ($rows as $stored) {
            $step = is_object($stored) && ($stored->type ?? null) === MessageMapper::TYPE_ASSISTANT ? self::storedMessage($stored) : null;
            if (! $step instanceof AssistantMessage) {
                continue;
            }
            foreach (self::recordedByHost($step) ? $step->toolCalls : [] as $call) {
                foreach ($earlier['id:'.$call->id] ?? [] as $one) {
                    if (CopiedCalls::same($call, $one)) {
                        $copied[(int) $stored->position][] = $call->id;

                        break;
                    }
                }
            }
            foreach ($step->toolCalls as $call) {
                $earlier['id:'.$call->id][] = $call;
            }
        }

        return $copied;
    }

    /** @return array<int, list<string>> see copiedCallsIn() */
    private function copiedCalls(): array
    {
        return $this->once('copied calls', fn (): array => self::copiedCallsIn($this->rows([MessageMapper::TYPE_ASSISTANT])));
    }

    /**
     * The steps that ask again for calls the step before them asks for: every
     * call of theirs is a copy with a question of its own, and one it copies
     * still waited for its answer when they were stored. The first question
     * stands, and such a step is not sent and asks nothing. It is read as any
     * other step once its own question is denied, or once a result or a start
     * of its call that names no other step is stored behind it. Where a step
     * that uses an id again is refused as such, that stands.
     *
     * @param  array<int, mixed>  $rows  stored rows by position, ascending
     * @param  array<int, true>  $omit
     * @return array<int, true>
     */
    private function copiesSetAside(array $rows, array $omit): array
    {
        $aside = $before = $since = [];
        $copied = self::copiedCallsIn($rows);
        $asking = null;
        foreach ($copied === [] ? [] : $rows as $at => $stored) {
            if (isset($omit[$at])) {
                continue;
            }
            $message = $stored->type === MessageMapper::TYPE_ASSISTANT ? self::storedMessage($stored) : null;
            if ($stored->type === MessageMapper::TYPE_USER || ($message instanceof AssistantMessage && $message->toolCalls === [])) {
                $asking = null;
            } elseif ($message instanceof AssistantMessage) {
                if ($asking instanceof AssistantMessage && count($copied[$at] ?? []) === count($message->toolCalls)
                    && ! $this->reusesEarlierCallId($message, $at, $before) && self::asksAgain($message, $asking, $since)
                    && ! self::tookOver($message, $asking, $at, $rows)) {
                    $aside[$at] = true;

                    continue;
                }
                $before[$at] = $stored;
                $asking = $message;
                $since = [];
            }
            $since[] = $stored;
        }

        return $aside;
    }

    /**
     * Whether each call of `$copy` has a question, and one of the calls it
     * copies was asked about in `$step` and has no answer, start or result in
     * `$since`, the rows stored between them.
     *
     * @param  list<mixed>  $since
     */
    private static function asksAgain(AssistantMessage $copy, AssistantMessage $step, array $since): bool
    {
        $asked = self::questionsOf($copy);
        $ids = array_map(static fn (ToolCall $call): string => $call->id, $copy->toolCalls);
        if (array_diff($ids, $asked) !== []) {
            return false;
        }
        $settled = [];
        foreach ($since as $stored) {
            $row = $stored->type === MessageMapper::TYPE_TOOL_RESULT ? self::storedMessage($stored) : null;
            foreach ($row instanceof ToolResultMessage ? $row->toolResults : [] as $result) {
                $settled[] = $result->toolCallId;
            }
            $started = array_column(self::startedMarks($stored), 'tool_call_id');
            if (in_array('', $started, true)) {
                // It does not say which call it is about.
                return false;
            }
            array_push($settled, ...$started,
                ...array_column(StoredAnswer::ofRow((string) $stored->type, $stored->payload), 'approval_id'));
        }
        foreach ($step->toolCalls as $call) {
            $questions = array_map(strval(...), array_keys(self::questionsOf($step), $call->id, true));
            if (in_array($call->id, $ids, true) && $questions !== [] && array_intersect([$call->id, (string) $call->resultId, ...$questions], $settled) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a row behind the copy at `$position` denies a question that is
     * its own and not that of `$step`, or holds a start or a result of its
     * call and is for no other step.
     *
     * @param  array<int, mixed>  $rows  stored rows by position, ascending
     */
    private static function tookOver(AssistantMessage $copy, AssistantMessage $step, int $position, array $rows): bool
    {
        $own = array_diff_key(self::questionsOf($copy), self::questionsOf($step));
        $ids = array_map(static fn (ToolCall $call): string => $call->id, $copy->toolCalls);
        foreach ($rows as $at => $stored) {
            if ($at <= $position) {
                continue;
            }
            foreach (StoredAnswer::ofRow((string) $stored->type, $stored->payload) as $answer) {
                if (! $answer['approved'] && isset($own[$answer['approval_id']])) {
                    return true;
                }
            }
            if ($stored->type !== MessageMapper::TYPE_TOOL_RESULT) {
                continue;
            }
            foreach (self::startedMarks($stored) as $start) {
                if ($start['step'] === $position || ($start['step'] === 0 && in_array($start['tool_call_id'], [...$ids, ''], true))) {
                    return true;
                }
            }
            $payload = is_array($stored->payload ?? null) ? $stored->payload : [];
            $of = $payload[self::ANSWERS_STEP]['position'] ?? null;
            $ended = $payload[self::REPLACED_MARK]['approval_ids'] ?? null;
            // One that ended a replaced step can name it by its questions only.
            if (is_int($of) ? $of !== $position : (is_array($ended) && array_intersect_key(array_flip(array_filter($ended, is_string(...))), $own) === [])) {
                continue;
            }
            $row = self::storedMessage($stored);
            foreach ($row instanceof ToolResultMessage ? $row->toolResults : [] as $result) {
                if (in_array($result->toolCallId, $ids, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Give each approved call of the paused step that an earlier row holds
     * already (see copiedCallsIn()) its one stored outcome: it does not run.
     * The application recorded the step, so it reads that it may have run.
     *
     * @internal Called by every turn before it reads the conversation.
     *
     * @return list<array{approval_id: string, tool_call_id: string, result: string}>
     */
    public function endCopiedCalls(string $runId, bool $locked = false): array
    {
        $step = $this->resolvableStep();
        // Only a step the application recorded can hold such a call.
        $copied = $step === null || ! self::recordedByHost($step['assistant']) ? [] : ($this->copiedCalls()[$step['position']] ?? []);
        if ($step === null || $copied === []) {
            return [];
        }
        $standing = $this->recordedDecisions();
        $ended = $results = [];
        foreach ($this->callsWithoutResult($step['assistant']->toolCalls, $step['results']) as $call) {
            foreach (in_array($call->id, $copied, true) ? $step['assistant']->toolApprovalRequests : [] as $request) {
                if ($request->toolCallId === $call->id && ($standing[$request->approvalId] ?? false)) {
                    $results[] = new ToolResult($call->id, $call->name, $call->argumentsForResult(), self::INTERRUPTED_RESULT, $call->resultId);
                    $ended[] = ['approval_id' => $request->approvalId, 'tool_call_id' => $call->id, 'result' => self::INTERRUPTED_RESULT];

                    break;
                }
            }
        }
        if ($results !== [] && ! $locked) {
            return $this->deciding(fn (): array => $this->endCopiedCalls($runId, true));
        }
        if ($results !== []) {
            $this->writeRows([new ToolResultMessage($results)], $runId, null, false, $step['position'], false, true);
        }

        return $ended;
    }

    /**
     * `$omit` with each result row the application recorded behind a later
     * step that does not say which call it is for (see stepTaking()). With
     * `$report` a {@see ResultRowIgnored} says so.
     *
     * @param  array<int, mixed>  $rows  stored rows by position, ascending
     * @param  array<int, true>  $omit
     * @return array<int, true>
     */
    private function withoutUnplacedResults(array $rows, array $omit, bool $report): array
    {
        $steps = $given = [];
        foreach ($rows as $at => $stored) {
            foreach ($stored->type === MessageMapper::TYPE_ASSISTANT ? self::sentCalls($stored) : [] as $call) {
                $steps[$at][$call->id."\0".$call->name][] = $call;
            }
            $row = $stored->type !== MessageMapper::TYPE_TOOL_RESULT || isset($omit[$at]) || self::writtenByHarness($stored) ? null : self::storedMessage($stored);
            if (! $row instanceof ToolResultMessage || $row->toolResults === []) {
                continue;
            }
            $of = self::stepTaking($row->toolResults, $steps, $given, $omit);
            if ($of === null && StoredAnswer::ofRow($stored->type, $stored->payload) === [] && self::startedMarks($stored) === []) {
                $omit[$at] = true;
                if ($report) {
                    event(new ResultRowIgnored($this->sessionKeyOrNull(), $at));
                }
            }
            foreach ($of === null ? [] : $row->toolResults as $result) {
                $key = $result->toolCallId."\0".$result->toolName;
                $given[$of][$key] = ($given[$of][$key] ?? 0) + 1;
            }
        }

        return $omit;
    }

    /**
     * The step whose calls `$results`, one row of the application, are for.
     * Directly behind a step with one of the calls it is that step. Behind a
     * later one, when two or more steps have a call with the id and tool, the
     * arguments have to fit one alone, and that has to be the newest that is
     * sent. Null when no one step can be told, when it is left out, or when
     * its call has a result of such a row already.
     *
     * @param  array<array-key, ToolResult>  $results
     * @param  array<int, array<string, non-empty-list<ToolCall>>>  $steps  those before the row, by position and by id and tool
     * @param  array<int, array<string, int>>  $given  how many results of such rows each call has
     * @param  array<int, true>  $omit  the rows left out
     */
    private static function stepTaking(array $results, array $steps, array $given, array $omit): ?int
    {
        $key = static fn (ToolResult $result): string => $result->toolCallId."\0".$result->toolName;
        $last = array_key_last($steps) ?? 0;
        $here = array_filter($results, static fn (ToolResult $result): bool => isset($steps[$last][$key($result)]));
        if ($here !== [] && (! isset($omit[$last]) || count($here) === count($results))) {
            return isset($omit[$last]) ? null : $last;
        }
        $asStored = static fn (array $arguments): string => StoredStepCheck::canonical(json_decode((string) json_encode($arguments), true));
        $of = [];
        foreach ($results as $result) {
            $holding = array_filter($steps, static fn (array $calls): bool => isset($calls[$key($result)]));
            $newest = array_key_last(array_diff_key($holding, $omit)) ?? 0;
            $fits = count($holding) < 2 ? $holding : array_filter($holding, static fn (array $calls): bool => $result->args !== []
                && array_filter($calls[$key($result)], static fn (ToolCall $call): bool => $asStored($call->argumentsForResult()) === $asStored($result->args)) !== []);
            $open = array_keys($fits) === [$newest] && ($given[$newest][$key($result)] ?? 0) < count($steps[$newest][$key($result)]);
            $of[$holding === [] ? 'unknown' : ($open ? $newest : 'none')] = true;
        }
        $one = count($of) === 1 ? array_key_first($of) : null;

        // Under an id no call has, it stays where it is.
        return $one === 'unknown' ? $last : (is_int($one) ? $one : null);
    }

    /**
     * Refuse to send the thread while a stored step has a result row
     * answering one of its calls under another key than core pairs it by
     * (see misPairedRows()), until the thread is recovered.
     *
     * @param  array<int, true>  $omit  the rows left out (see unreplayableRows())
     *
     * @throws UnreplayableStoredContent
     */
    private function refuseMisPairedAnswers(array $omit): void
    {
        if ($this->replayProvider() !== 'openai') {
            return;
        }
        $rows = [];
        $steps = [];
        foreach ($this->rows() as $stored) {
            $position = (int) $stored->position;
            if (isset($omit[$position])) {
                continue;
            }
            $rows[$position] = $stored;
            $message = ($stored->type ?? null) === MessageMapper::TYPE_ASSISTANT ? self::storedMessage($stored) : null;
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $steps[$position] = $message;
            }
        }
        $positions = array_keys($steps);
        $of = $this->rowsOfSteps($steps, $rows);
        foreach ($positions as $number => $position) {
            if ($this->misPairedRows($steps[$position], $position, $positions[$number + 1] ?? PHP_INT_MAX, $of[$position]) !== []) {
                throw UnreplayableStoredContent::stored();
            }
        }
    }

    /**
     * The first of `$positions` after `$position`, or PHP_INT_MAX.
     *
     * @param  list<int>  $positions  ascending
     */
    private static function nextStep(array $positions, int $position): int
    {
        foreach ($positions as $candidate) {
            if ($candidate > $position) {
                return $candidate;
            }
        }

        return PHP_INT_MAX;
    }

    /**
     * The positions of the tool result rows answering the calls of the step
     * at `$position`: after it and before `$next`, naming it in their
     * answers-step key, or (with no such key) naming only its calls and
     * approvals.
     *
     * @param  array<int, mixed>  $rows  stored rows by position
     * @return list<int>
     */
    private function rowsAnswering(AssistantMessage $step, int $position, int $next, array $rows): array
    {
        $callIds = [];
        foreach ($step->toolCalls as $call) {
            $callIds[$call->id] = true;
            if ($call->resultId !== null) {
                $callIds[$call->resultId] = true;
            }
        }
        $approvalIds = array_fill_keys(array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId, $step->toolApprovalRequests), true);
        $own = [];
        foreach ($rows as $at => $row) {
            if ($at <= $position || $at >= $next || $row->type !== MessageMapper::TYPE_TOOL_RESULT) {
                continue;
            }
            $payload = $row->payload;
            if (! is_array($payload) || array_key_exists(self::UNREPLAYABLE, $payload) || array_key_exists(self::RECOVERY_DENIAL, $payload)) {
                continue;
            }
            $mark = $payload[self::ANSWERS_STEP]['position'] ?? null;
            if (is_int($mark)) {
                if ($mark === $position) {
                    $own[] = $at;
                }

                continue;
            }
            $message = self::storedMessage($row);
            if (! $message instanceof ToolResultMessage || ($message->toolResults === [] && $message->toolApprovalResponses === [])) {
                continue;
            }
            $named = array_filter($message->toolResults, static fn (ToolResult $result): bool => ! isset($callIds[$result->toolCallId])
                && ($result->toolCallResultId === null || ! isset($callIds[$result->toolCallResultId]))) === []
                && array_filter($message->toolApprovalResponses, static fn (ToolApprovalResponse $response): bool => ! isset($approvalIds[$response->approvalId])) === [];
            if ($named) {
                $own[] = $at;
            }
        }

        return $own;
    }

    /**
     * Mark every stored step that cannot be replayed unreplayable: a step
     * whose tool calls repeat an id within the step ({@see StepCallIds}: an
     * id, a result id, a request's call id or an approval id; reason
     * `repeated_call_id`), or one whose stored content core refuses to send
     * back (reason `stored_content_mismatch`).
     *
     * No stored row is rewritten. For each step ONE tool result row is
     * appended, written by the harness (`harness: true`) and naming the step
     * (`unreplayable: {reason, recovered_at, position}`, the answers-step key
     * at the same position, `recovery_denial: {code}`). It ends each call of
     * the step that no result answers as not run, and denies each request of
     * the step whose call has none, each with the reason and the code
     * `recovered_unreplayable`. A request a person has answered already is
     * not denied: the answer stays as stored. The step, the rows answering its calls and
     * this row are never replayed, and nothing in the row answers a call in
     * any later request: it is a record. When the steps marked were the only
     * ones after an earlier step that asked for approval, that step's calls
     * without a result are ended as replaced, as a later step ends them,
     * so none of them runs.
     *
     * Holds the session as a turn does: throws SessionLocked, having changed
     * nothing, while a run holds it or has begun and not finished. The rows
     * are written in one transaction. A dry run returns the same list and
     * writes nothing. A step already marked is not marked again.
     *
     * A stored result a request leaves out because its call already has
     * another (see leftOutResults()) is reported too, by its row's position,
     * with the calls it names and the reason `duplicate_tool_result`. Nothing
     * is written for it: the store is unchanged, and it is reported again
     * while it stays stored.
     *
     * @internal Called through {@see PrismHarness::recoverRepeatedIdSteps()}.
     *
     * @param  list<array{approval_id: string, tool_call_id: string, result: string}>|null  $approved
     *
     * @param-out  list<array{approval_id: string, tool_call_id: string, result: string}>  $approved  the approved calls that had no result and were ended
     *
     * @return list<array{position: int, call_ids: list<string>, reason?: string}> the steps marked (or that would be) and the results left out, by position
     */
    public function recoverRepeatedIdSteps(bool $dryRun = false, ?array &$approved = null): array
    {
        $marked = $this->markUnreplayableSteps($dryRun, $approved);
        $report = [...$marked, ...$this->leftOutResultReport()];
        usort($report, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return $report;
    }

    /**
     * @param  list<array{approval_id: string, tool_call_id: string, result: string}>|null  $approved
     *
     * @param-out  list<array{approval_id: string, tool_call_id: string, result: string}>  $approved
     *
     * @return list<array{position: int, call_ids: list<string>}>
     */
    private function markUnreplayableSteps(bool $dryRun, ?array &$approved): array
    {
        $approved = [];
        $key = $this->sessionKeyOrNull();
        if ($key === null || $dryRun) {
            return $this->recoverSteps($dryRun, $approved);
        }
        $wait = max(0, (int) config('prism-harness.agent.lock_wait', 0));
        if (Session::holdsLock($key)) {
            throw SessionLocked::forKey($key, $wait);
        }
        $store = app(SessionStoreManager::class)->ephemeral();
        if (! $store instanceof FencedSessionStore) {
            throw new \LogicException('Recovering a session thread requires the ephemeral store to implement FencedSessionStore.');
        }

        return $store->withFencedLock($key, function (Closure $owned) use ($store, $key, $wait, &$approved): array {
            $owned();
            if (self::runInFlight($store, $key)) {
                throw SessionLocked::forKey($key, $wait);
            }

            return $this->recoverSteps(false, $approved);
        }, max(1, (int) config('prism-harness.agent.lock_ttl', 300)), $wait);
    }

    /**
     * Mark, as recoverRepeatedIdSteps() does, each stored step whose calls
     * share an id, from inside a run that already holds the session: such a
     * step is no longer sent, and the conversation continues without it.
     *
     * @internal Called before a turn reads the conversation.
     *
     * @param  list<array{approval_id: string, tool_call_id: string, result: string}>|null  $approved
     *
     * @param-out  list<array{approval_id: string, tool_call_id: string, result: string}>  $approved
     *
     * @return list<array{position: int, call_ids: list<string>}> the steps marked, oldest first
     */
    public function recoverRepeatedIdStepsInRun(?array &$approved = null): array
    {
        return $this->recoverSteps(false, $approved, ['repeated_call_id']);
    }

    /**
     * The steps recovery marks, oldest first; the newest step that is kept,
     * with its calls to end, when only marked steps follow it; and the calls
     * of the marked steps that are calls of that kept step carried again (see
     * carriedAgain()).
     *
     * @param  list<string>|null  $only  the reasons to mark; null marks every one
     * @return array{marked: list<array{started: array<string, true>, position: int, call_ids: list<string>, reason: string, text: string, step: AssistantMessage, open: list<ToolCall>, results: list<ToolResult>}>, replaced: array{int, AssistantMessage, list<ToolCall>, array<string, true>}|null, again: array<int, int>, may_have_run: array<int, true>}
     */
    private function stepsToRecover(?array $only): array
    {
        $omit = $this->unreplayableRows()['omit'];
        $rows = [];
        foreach ($this->rows() as $row) {
            if (! isset($omit[(int) $row->position])) {
                $rows[(int) $row->position] = $row;
            }
        }
        $steps = [];
        foreach ($rows as $position => $row) {
            $message = $row->type === MessageMapper::TYPE_ASSISTANT ? self::storedMessage($row) : null;
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $steps[] = [$position, $message];
            }
        }
        $of = $this->rowsOfSteps(array_column($steps, 1, 0), $rows);
        $marked = [];
        $kept = null;
        $unmarked = [];
        foreach ($steps as $index => [$position, $step]) {
            $reason = $this->stepReason($step, $position, $steps[$index + 1][0] ?? PHP_INT_MAX, $of[$position]);
            if ($reason === null) {
                $kept = [$position, $step, $steps[$index + 1][0] ?? PHP_INT_MAX];

                continue;
            }
            if ($only !== null && ! in_array($reason, $only, true)) {
                $unmarked[$position] = true;

                continue;
            }
            $results = [];
            $started = [];
            foreach ($this->rowsAnswering($step, $position, $steps[$index + 1][0] ?? PHP_INT_MAX, $rows) as $at) {
                $message = self::storedMessage($rows[$at]);
                $results = [...$results, ...($message instanceof ToolResultMessage ? $message->toolResults : [])];
                // Any started mark counts, however it was written: a call it
                // names may have run.
                $mark = is_array($rows[$at]->payload) ? ($rows[$at]->payload[self::STARTED] ?? null) : null;
                if (is_array($mark) && is_string($mark['approval_id'] ?? null)) {
                    $started[$mark['approval_id']] = true;
                }
            }
            $marked[] = [
                'started' => $started + $this->approvalsBeforeStartedRows($step, $position),
                'position' => $position,
                'call_ids' => array_map(static fn (ToolCall $call): string => $call->resultId ?? $call->id, array_values($step->toolCalls)),
                'reason' => $reason,
                // The one code names both cases; the text says which.
                'text' => $reason === 'repeated_call_id' && $this->unreplayableReason($step) !== 'repeated_call_id' ? self::RECOVERED_REUSED_REASON : self::RECOVERY_REASONS[$reason],
                'step' => $step,
                'open' => self::callsWithoutResult($step->toolCalls, $results),
                'results' => $results,
            ];
        }
        // A row with no calls whose provider content cannot be replayed is
        // marked too, with no calls to end.
        foreach ($rows as $position => $row) {
            $message = $row->type === MessageMapper::TYPE_ASSISTANT ? self::storedMessage($row) : null;
            if ($message instanceof AssistantMessage && $message->toolCalls === [] && self::carriesProviderContent($message)
                && ($reason = $this->unreplayableReason($message)) !== null && ($only === null || in_array($reason, $only, true))) {
                $marked[] = ['started' => [], 'position' => $position, 'call_ids' => [], 'reason' => $reason, 'text' => self::RECOVERY_REASONS[$reason], 'step' => $message, 'open' => [], 'results' => []];
            }
        }
        usort($marked, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        // The newest step that can be replayed, when every step after it is
        // one marked now: those were what ended it, and once they are left
        // out nothing does. Its calls without a result end as replaced.
        $replaced = null;
        $again = $mayHaveRun = [];
        if ($kept !== null && $kept[1]->toolApprovalRequests !== [] && $kept[2] !== PHP_INT_MAX
            && array_filter($steps, static fn (array $step): bool => $step[0] > $kept[0]) !== []
            && array_filter($steps, static fn (array $step): bool => $step[0] > $kept[0] && isset($unmarked[$step[0]])) === []) {
            $results = [];
            foreach ($this->rowsAnswering($kept[1], $kept[0], $kept[2], $rows) as $at) {
                $message = self::storedMessage($rows[$at]);
                $results = [...$results, ...($message instanceof ToolResultMessage ? $message->toolResults : [])];
            }
            // Results recorded after the steps marked still answer it.
            foreach ($rows as $at => $row) {
                $mark = is_array($row->payload) ? ($row->payload[self::ANSWERS_STEP]['position'] ?? null) : null;
                if ($at > $kept[2] && $mark === $kept[0]) {
                    $message = self::storedMessage($row);
                    $results = [...$results, ...($message instanceof ToolResultMessage ? $message->toolResults : [])];
                }
            }
            // Only the calls an approval was asked for: any other is the
            // application's, which can still record its result.
            $open = self::requestedCalls($kept[1], $this->callsWithoutResult($kept[1]->toolCalls, $results));
            // Any started mark counts, however it was written: a call it
            // names may have run.
            $started = [];
            foreach ($rows as $row) {
                $mark = is_array($row->payload) ? ($row->payload[self::STARTED] ?? null) : null;
                if (is_array($mark) && is_string($mark['approval_id'] ?? null)) {
                    $started[$mark['approval_id']] = true;
                }
            }
            if ($open !== []) {
                $replaced = [$kept[0], $kept[1], $open, $started + $this->approvalsBeforeStartedRows($kept[1], $kept[0])];
            }
            foreach ($marked as $step) {
                if ($step['position'] < $kept[0]) {
                    continue;
                }
                foreach ($this->carriedAgain($kept[1], $open, $step['step']) as [$call, $of]) {
                    if (in_array($call, $step['open'], true)) {
                        $again[spl_object_id($call)] = spl_object_id($of);
                    } elseif (array_filter($step['results'], static fn (ToolResult $result): bool => $result->toolCallId === $call->id && $result->toolName === $call->name && $result->result === self::INTERRUPTED_RESULT) !== []) {
                        $mayHaveRun[spl_object_id($of)] = true;
                    }
                }
            }
        }

        return ['marked' => $marked, 'replaced' => $replaced, 'again' => $again, 'may_have_run' => $mayHaveRun];
    }

    /**
     * The calls of `$step`, a step to be marked, that are calls of `$kept`
     * carried again, each with the call it is: the same id, tool and
     * arguments, and no question of its own. The id of its approval request
     * is the one the kept call was asked under, or it has none and the kept
     * call is in `$open`. Such a call and the kept one are one call, and one
     * outcome stands for both. Each call of `$kept` is taken once.
     *
     * @param  list<ToolCall>  $open  the calls of `$kept` without a result
     * @return list<array{ToolCall, ToolCall}>
     */
    private function carriedAgain(AssistantMessage $kept, array $open, AssistantMessage $step): array
    {
        $asked = static fn (AssistantMessage $of, ToolCall $call): array => array_map(static fn (ToolApprovalRequest $request): string => $request->approvalId,
            array_filter($of->toolApprovalRequests, static fn (ToolApprovalRequest $request): bool => $request->toolCallId === $call->id));
        $content = static fn (ToolCall $call): string => StoredStepCheck::canonical(json_decode((string) json_encode($call->argumentsForResult()), true));
        $taken = $again = [];
        foreach ($step->toolCalls as $call) {
            $questions = $asked($step, $call);
            foreach ($kept->toolCalls as $index => $of) {
                if (isset($taken[$index]) || $of->id !== $call->id || $of->name !== $call->name
                    || ($of->resultId !== null && $call->resultId !== null && $of->resultId !== $call->resultId)
                    || array_diff($questions, $asked($kept, $of)) !== [] || ($questions === [] && ! in_array($of, $open, true))
                    || $content($of) !== $content($call)) {
                    continue;
                }
                $taken[$index] = true;
                $again[] = [$call, $of];

                break;
            }
        }

        return $again;
    }

    /**
     * @param  list<array{approval_id: string, tool_call_id: string, result: string}>|null  $approved
     * @param  list<string>|null  $only  the reasons to mark; null marks every one
     *
     * @param-out  list<array{approval_id: string, tool_call_id: string, result: string}>  $approved
     *
     * @return list<array{position: int, call_ids: list<string>}>
     */
    private function recoverSteps(bool $dryRun, ?array &$approved, ?array $only = null, bool $locked = false): array
    {
        $approved = [];
        ['marked' => $marked, 'replaced' => $replaced, 'again' => $again, 'may_have_run' => $keptMayHaveRun] = $this->stepsToRecover($only);
        $list = array_map(static fn (array $step): array => ['position' => $step['position'], 'call_ids' => $step['call_ids']], $marked);
        if ($dryRun || $marked === []) {
            return $list;
        }
        if (! $locked) {
            return $this->deciding(function () use (&$approved, $only): array {
                return $this->recoverSteps(false, $approved, $only, true);
            });
        }

        $at = Carbon::now('UTC')->toIso8601ZuluString('microsecond');
        $decided = $this->recordedDecisions();
        $approved = DB::connection($this->getConnectionName())->transaction(function () use ($marked, $replaced, $again, $keptMayHaveRun, $at, $decided): array {
            $approved = [];
            $position = (int) $this->storedMessages()->max('position');
            foreach ($marked as $step) {
                $reason = $step['text'];
                // Each call is matched to its own request by position, so
                // calls that share an id keep their own requests.
                $requests = array_values($step['step']->toolApprovalRequests);
                $asked = self::askedCalls($step['step'], $step['open']);
                $results = [];
                $denied = [];
                $ended = [];
                foreach ($step['open'] as $call) {
                    $request = null;
                    foreach ($requests as $i => $candidate) {
                        if ($candidate->toolCallId === $call->id) {
                            $request = $candidate;
                            unset($requests[$i]);

                            break;
                        }
                    }
                    // A call a run started, or one no request asked
                    // approval for, may have run: it is never recorded
                    // as not run, and its approval is not denied.
                    $unconfirmed = $request === null || isset($step['started'][$request->approvalId]);
                    // A step the application recorded that reuses an earlier
                    // step's call id: the application may have run its call.
                    $hostCopy = $step['text'] === self::RECOVERED_REUSED_REASON && self::recordedByHost($step['step']);
                    // Nor one the application may have run, its tool taking no approval now.
                    $hostCopy = $hostCopy || $this->hostCallMayHaveRun($step['step'], $call);
                    $mayHaveRun = $unconfirmed || $hostCopy || ! in_array($call, $asked, true);
                    // A call of the kept step carried again ends there, once.
                    if (isset($again[spl_object_id($call)])) {
                        $keptMayHaveRun += $mayHaveRun ? [$again[spl_object_id($call)] => true] : [];

                        continue;
                    }
                    $results[] = [...(new ToolResult(
                        toolCallId: $call->id,
                        toolName: $call->name,
                        args: $call->argumentsForResult(),
                        result: $mayHaveRun ? self::INTERRUPTED_RESULT : $reason,
                        toolCallResultId: $call->resultId,
                    ))->toArray(), 'code' => $mayHaveRun ? self::UNCONFIRMED_CODE : self::RECOVERED_CODE];
                    // The person's own answer stays the one stored.
                    if (! $unconfirmed && ! isset($decided[$request->approvalId])) {
                        $denied[] = [...(new ToolApprovalResponse($request->approvalId, false, $hostCopy ? self::INTERRUPTED_RESULT : $reason))->toArray(), 'code' => self::RECOVERED_CODE];
                    }
                    $ended[spl_object_id($call)] = $mayHaveRun ? self::INTERRUPTED_RESULT : $reason;
                }
                $approved = [...$approved, ...self::approvedCalls($step['step'], $ended, $decided)];
                ThreadMessage::createRecoveryRow($this, [
                    'position' => ++$position,
                    'type' => MessageMapper::TYPE_TOOL_RESULT,
                    'payload' => [
                        'tool_results' => $results,
                        'tool_approval_responses' => $denied,
                        self::ANSWERS_STEP => ['position' => $step['position']],
                        self::RECOVERY_DENIAL => ['code' => self::RECOVERED_CODE],
                        self::UNREPLAYABLE => ['reason' => $step['reason'], 'recovered_at' => $at, 'position' => $step['position']],
                        self::HARNESS => true,
                    ],
                ]);
            }
            if ($replaced !== null) {
                [$stepAt, $step, $open, $started] = $replaced;
                $requests = array_values($step->toolApprovalRequests);
                $asked = self::askedCalls($step, $open);
                $results = [];
                $ended = [];
                foreach ($open as $call) {
                    $request = null;
                    foreach ($requests as $i => $candidate) {
                        if ($candidate->toolCallId === $call->id) {
                            $request = $candidate;
                            unset($requests[$i]);

                            break;
                        }
                    }
                    // As for a marked step: a call a run started may have
                    // run, so it is never recorded as not run, nor is one a
                    // marked step carried again that may have run there.
                    $unconfirmed = $request === null || isset($keptMayHaveRun[spl_object_id($call)]) || isset($started[$request->approvalId]) || ! in_array($call, $asked, true) || $this->hostCallMayHaveRun($step, $call) || ($this->resultsKept()[$stepAt][$call->id."\0".$call->name] ?? false);
                    $result = (new ToolResult(
                        toolCallId: $call->id,
                        toolName: $call->name,
                        args: $call->argumentsForResult(),
                        result: $unconfirmed ? self::INTERRUPTED_RESULT : self::REPLACED_REASON,
                        toolCallResultId: $this->ownCallId($call),
                    ))->toArray();
                    $results[] = $unconfirmed ? [...$result, 'code' => self::UNCONFIRMED_CODE] : $result;
                    $ended[spl_object_id($call)] = $unconfirmed ? self::INTERRUPTED_RESULT : self::REPLACED_REASON;
                }
                $approved = [...$approved, ...self::approvedCalls($step, $ended, $decided)];
                $this->storedMessages()->create([
                    'position' => ++$position,
                    'type' => MessageMapper::TYPE_TOOL_RESULT,
                    'payload' => [
                        'tool_results' => $results,
                        'tool_approval_responses' => [],
                        self::REPLACED_MARK => ['approval_ids' => array_values(array_unique(array_map(
                            static fn (ToolApprovalRequest $request): string => $request->approvalId, $step->toolApprovalRequests)))],
                        self::ANSWERS_STEP => ['position' => $stepAt],
                    ],
                ]);
            }

            return $approved;
        });
        $this->afterRecording();

        return $list;
    }

    /**
     * Whether the paused step is one recovery marks and carries again a call
     * of the step before it. That call ends once, with its own step, so
     * nothing else gives it a result first.
     *
     * @internal Called by a turn before it ends the calls of the paused step.
     */
    public function pausedStepCarriesACallAgain(): bool
    {
        $step = $this->resolvableStep();

        return $step !== null && $this->reusesEarlierCallId($step['assistant'], $step['position'], null)
            && $this->stepsToRecover(['repeated_call_id'])['again'] !== [];
    }

    /**
     * The approval ids of every step that asked for approval and was
     * SUPERSEDED: a later assistant row with tool calls was recorded after
     * it, or a text or user row recorded outside its run ended it (the
     * {@see self::REPLACED_MARK} on the row that did). An approval of one of
     * them is refused, so it runs nothing.
     *
     * @internal Read when decisions are recorded.
     *
     * @return list<string>
     */
    public function replacedApprovalIds(): array
    {
        $omit = $this->unreplayableRows()['omit'];
        $ids = [];
        $steps = [];
        foreach ($this->rows() as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            $payload = $stored->payload ?? null;
            $mark = is_array($payload) ? ($payload[self::REPLACED_MARK]['approval_ids'] ?? null) : null;
            if (is_array($mark)) {
                $ids = [...$ids, ...array_filter($mark, 'is_string')];
            }
            $message = ($stored->type ?? null) === MessageMapper::TYPE_ASSISTANT ? self::storedMessage($stored) : null;
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $steps[] = $message;
            }
        }
        array_pop($steps);
        foreach ($steps as $step) {
            foreach ($step->toolApprovalRequests as $request) {
                $ids[] = $request->approvalId;
            }
        }

        return array_values(array_unique($ids));
    }

    /** The payload key marking a row that ended a superseded step's calls. */
    public const REPLACED_MARK = 'harness_replaced';

    /**
     * `$messages`, with a result row ending the calls of a step that is
     * superseded before it was resolved, and those rows' approval ids.
     *
     * A later assistant row WITH TOOL CALLS always supersedes the step that
     * asked for approval: core resolves only the newest. A later assistant
     * text row or user row supersedes it when written outside the run that
     * owns it (`$outside`): a host's note, or the user's follow-up. A call of
     * that step with no result of its own gets the denial
     * {@see self::REPLACED_REASON}, recorded immediately before the row that
     * supersedes it, and so exactly once; a result for it later in the same
     * write counts as its result. Results are matched to calls by position,
     * as in endRepeatedIdStep(). System and tool result rows supersede
     * nothing, and neither does a step that only asks again for calls that
     * wait (see copiesSetAside()).
     *
     * @param  iterable<Message>  $messages
     * @return array{0: list<Message>, 1: \WeakMap<ToolResultMessage, list<string>>, 2: ?int}
     */
    private function withReplacedStepsEnded(iterable $messages, bool $outside): array
    {
        $messages = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        /** @var \WeakMap<ToolResultMessage, list<string>> $marks */
        $marks = new \WeakMap;
        $supersedes = static fn (Message $message): bool => ($message instanceof AssistantMessage && $message->toolCalls !== [])
            || ($outside && ($message instanceof AssistantMessage || $message instanceof UserMessage));
        if (array_filter($messages, $supersedes) === []) {
            return [$messages, $marks, null];
        }

        $step = $this->resolvableStep();
        $current = $step['assistant'] ?? null;
        $results = $step['results'] ?? [];
        $replacedStep = $step['position'] ?? null;
        $out = [];
        $aside = $this->copiesAmong($messages);
        foreach ($messages as $index => $message) {
            if (isset($aside[$index])) {
                // It asks again for what the step before it asks: that one still waits.
                $out[] = $message;

                continue;
            }
            if ($supersedes($message) && $current instanceof AssistantMessage && $current->toolApprovalRequests !== []) {
                // Results this write records for the step, after this row.
                $ahead = [];
                for ($i = $index + 1, $n = count($messages); $i < $n; $i++) {
                    if ($messages[$i] instanceof AssistantMessage && $messages[$i]->toolCalls !== []) {
                        break;
                    }
                    if ($messages[$i] instanceof ToolResultMessage) {
                        $ahead = [...$ahead, ...$messages[$i]->toolResults];
                    }
                }
                // Only the calls an approval was asked for: any other is the
                // application's, which can still record its result.
                $open = self::requestedCalls($current, $this->callsWithoutResult($current->toolCalls, [...$results, ...$ahead]));
                if ($open !== []) {
                    // One that may have run is never recorded as not run.
                    $mayHaveRun = $current === ($step['assistant'] ?? null) ? array_flip($this->approvalsToGiveAgain()) : [];
                    $asked = self::askedCalls($current, $open);
                    // Nor one the application may have run, its tool taking no
                    // approval now: decided before anything is written.
                    $hostMayHaveRun = [];
                    foreach ($open as $call) {
                        if ($this->hostCallMayHaveRun($current, $call)) {
                            $hostMayHaveRun[spl_object_id($call)] = true;
                        }
                    }
                    $ended = array_map(
                        static fn (ToolCall $call): ToolResult => new ToolResult(
                            toolCallId: $call->id,
                            toolName: $call->name,
                            args: $call->argumentsForResult(),
                            result: isset($mayHaveRun[$call->id]) || ! in_array($call, $asked, true) || isset($hostMayHaveRun[spl_object_id($call)]) ? self::INTERRUPTED_RESULT : self::REPLACED_REASON,
                            toolCallResultId: $call->resultId,
                        ),
                        $open,
                    );
                    $row = new ToolResultMessage($ended);
                    $marks[$row] = array_values(array_unique(array_map(
                        static fn (ToolApprovalRequest $request): string => $request->approvalId,
                        $current->toolApprovalRequests,
                    )));
                    $out[] = $row;
                    $results = [...$results, ...$ended];
                }
            }
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $current = $message;
                $results = [];
            } elseif ($message instanceof ToolResultMessage) {
                $results = [...$results, ...$message->toolResults];
            }
            $out[] = $message;
        }

        return [$out, $marks, $replacedStep];
    }

    /**
     * Which of `$messages` are set aside once they are stored (see
     * copiesSetAside()), by their index.
     *
     * @param  list<Message>  $messages
     * @return array<int, true>
     */
    private function copiesAmong(array $messages): array
    {
        if (array_filter($messages, static fn (Message $message): bool => $message instanceof AssistantMessage && $message->toolCalls !== [] && self::recordedByHost($message)) === []) {
            return [];
        }
        $rows = [];
        foreach ($this->rows() as $stored) {
            $rows[(int) $stored->position] = $stored;
        }
        $first = (array_key_last($rows) ?? 0) + 1;
        foreach ($messages as $index => $message) {
            $rows[$first + $index] = (object) ['position' => $first + $index, 'type' => MessageMapper::typeOf($message), 'run_id' => null,
                'payload' => json_decode(json_encode(MessageMapper::toArray($message), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true)];
        }
        $aside = [];
        foreach (array_keys($this->copiesSetAside($rows, $this->unreplayableRows()['omit'])) as $position) {
            if ($position >= $first) {
                $aside[$position - $first] = true;
            }
        }

        return $aside;
    }

    /**
     * Those of `$open`, the calls of `$step` without a result, that a person
     * was certainly asked about. A request names its call by id only. When
     * calls share an id, a call nobody was asked about ran at once and has
     * its result. With more open calls under an id than requests for it,
     * nothing tells which of them ran and lost its result, so none of them
     * is one.
     *
     * @param  list<ToolCall>  $open
     * @return list<ToolCall>
     */
    private static function askedCalls(AssistantMessage $step, array $open): array
    {
        $requests = array_count_values(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $step->toolApprovalRequests));
        $calls = array_count_values(array_map(static fn (ToolCall $call): string => $call->id, $open));

        return array_values(array_filter($open, static fn (ToolCall $call): bool => ($requests[$call->id] ?? 0) >= $calls[$call->id]));
    }

    /**
     * Those of `$calls` that an approval request of `$step` names.
     *
     * @param  list<ToolCall>  $calls
     * @return list<ToolCall>
     */
    private static function requestedCalls(AssistantMessage $step, array $calls): array
    {
        $requested = array_fill_keys(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $step->toolApprovalRequests), true);

        return array_values(array_filter($calls, static fn (ToolCall $call): bool => isset($requested[$call->id])));
    }

    /**
     * The calls no result answers, results matched to calls by position: a
     * result is used once, by the first call with its id, name and arguments,
     * then by the first with its id and name.
     *
     * @param  list<ToolCall>  $calls
     * @param  list<ToolResult>  $results
     * @return list<ToolCall>
     */
    private function callsWithoutResult(array $calls, array $results): array
    {
        $byResultCallId = $this->pairsByResultCallId();
        // As the database gives them back: 1.0 is 1 there, and "1" is not "01".
        $asStored = static fn (array $arguments): string => StoredStepCheck::canonical(json_decode((string) json_encode($arguments), true));
        $answered = [];
        foreach ([true, false] as $exact) {
            foreach ($calls as $index => $call) {
                if (isset($answered[$index])) {
                    continue;
                }
                foreach ($results as $position => $result) {
                    if (self::resultNamesCall($result, $call, $byResultCallId) && $result->toolName === $call->name
                        && (! $exact || $asStored($result->args) === $asStored($call->argumentsForResult()))) {
                        $answered[$index] = true;
                        unset($results[$position]);

                        break;
                    }
                }
            }
        }

        return array_values(array_filter($calls, static fn (int $index): bool => ! isset($answered[$index]), ARRAY_FILTER_USE_KEY));
    }

    /**
     * Whether `$result` answers `$call`. On OpenAI's Responses format a
     * result answers a call only when both its ids name that call: its call
     * id is the call's pairing key, and its id is the call's id or empty or
     * invisible (the wire pairs it by its call id). A result whose two ids
     * name different calls, or that has no call id, answers no call.
     * Elsewhere a result answers the call its id names.
     */
    private static function resultNamesCall(ToolResult $result, ToolCall $call, bool $byResultCallId): bool
    {
        if (! $byResultCallId) {
            return $result->toolCallId === $call->id;
        }

        return $result->toolCallResultId !== null && $result->toolCallResultId === ($call->resultId ?? $call->id)
            && ($result->toolCallId === $call->id || EmptyCallId::is($result->toolCallId));
    }

    /**
     * `$row` with each result whose call id is blank given the id of the
     * call of `$calls` its result id names (see resultNamesCall()), so the
     * replay pairs it with that call. Only the replayed form changes;
     * nothing is stored.
     *
     * @param  list<ToolCall>  $calls  the calls of the step the row follows
     */
    private static function withBlankIdsNamed(ToolResultMessage $row, array $calls): ToolResultMessage
    {
        $changed = false;
        $results = [];
        foreach ($row->toolResults as $result) {
            if (EmptyCallId::is($result->toolCallId) && $result->toolCallResultId !== null) {
                foreach ($calls as $call) {
                    if ($result->toolCallResultId === ($call->resultId ?? $call->id)) {
                        $result = new ToolResult($call->id, $result->toolName, $result->args, $result->result, $result->toolCallResultId, $result->artifacts);
                        $changed = true;

                        break;
                    }
                }
            }
            $results[] = $result;
        }

        return $changed ? new ToolResultMessage($results, $row->toolApprovalResponses) : $row;
    }

    /** Whether this thread's results pair with their calls by call id (OpenAI's Responses format). */
    private function pairsByResultCallId(): bool
    {
        return $this->replayProvider() === 'openai'
            && (config('prism.providers.openai.api_format') ?? 'responses') === 'responses';
    }

    /**
     * Scope of the approval at the transcript tail, including decisions that
     * decide() just recorded. Read raw rows so compaction cannot erase it.
     * A later assistant answer or user turn ends this approval's scope.
     *
     * @return list<string>|null null means there is no approval to resume
     */
    public function approvalToolNames(): ?array
    {
        $omit = $this->unreplayableRows()['omit'];
        $decisions = [];
        foreach ($this->rows(newestFirst: true) as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            $payload = $stored->payload;
            if ($stored->type === MessageMapper::TYPE_TOOL_RESULT) {
                foreach (StoredAnswer::answers($payload['tool_approval_responses'] ?? null) as $response) {
                    $decisions[$response['approval_id']] ??= $response['approved'];
                }

                continue;
            }
            if ($stored->type === MessageMapper::TYPE_USER) {
                return null;
            }
            if ($stored->type !== MessageMapper::TYPE_ASSISTANT) {
                continue;
            }
            $requests = $payload['tool_approval_requests'] ?? [];
            if (! is_array($requests) || $requests === []) {
                return null;
            }
            if (($payload['tool_calls'] ?? []) === []) {
                // A question in a row of its own offers nothing: the step
                // whose call it asks about holds the offer.
                continue;
            }
            $scope = $payload['harness_tool_names'] ?? null;
            if (is_array($scope) && array_is_list($scope) && array_filter($scope, static fn (mixed $name): bool => ! is_string($name) || $name === '' || $name === '*') === []) {
                /** @var list<string> $scope */
                $scope = array_values(array_unique($scope));
                $step = self::storedMessage($stored);
                if ($step instanceof AssistantMessage && self::recordedByHost($step)) {
                    // The application wrote this list: it adds no tool to those its step asks about.
                    $asked = array_values(array_intersect($scope, self::requestedToolNames($step)));

                    return $asked === [] ? $scope : $asked;
                }

                return $scope;
            }

            // Older workers did not persist the offer. Never reconstruct the
            // whole mode: only approved requests on this record are knowable.
            // Constant diagnostic: no arguments, tool names or participant ids.
            Log::warning('Pending approval has no valid stored tool scope; offering approved requests only.');
            $names = [];
            foreach ($requests as $request) {
                if (is_array($request) && ($id = StoredAnswer::approvalId($request['approval_id'] ?? null)) !== null
                    && ($decisions[$id] ?? false)
                    && is_string($request['tool_call_id'] ?? null)) {
                    foreach ($payload['tool_calls'] ?? [] as $call) {
                        if (is_array($call) && ($call['id'] ?? null) === $request['tool_call_id']
                            && is_string($call['name'] ?? null) && $call['name'] !== '' && $call['name'] !== '*') {
                            $names[] = $call['name'];
                        }
                    }
                }
            }

            return array_values(array_unique($names));
        }

        return null;
    }

    /**
     * The model steps the run paused at the transcript tail has already
     * taken, or null when nothing at the tail is waiting on an approval.
     *
     * A run that pauses for a person and is resumed is the SAME run, so its
     * step limit continues rather than starting again. Counted from the raw
     * stored rows (one assistant row per model step since the turn's user
     * row), so the count survives a reload, another worker and a deploy, and
     * compaction cannot erase it.
     */
    public function approvalRunSteps(): ?int
    {
        $omit = $this->unreplayableRows()['omit'];
        $paused = null;
        $steps = 0;
        foreach ($this->rows(newestFirst: true) as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            if ($stored->type === MessageMapper::TYPE_USER) {
                break;
            }
            if ($stored->type !== MessageMapper::TYPE_ASSISTANT) {
                continue;
            }
            if ($paused === null) {
                $requests = $stored->payload['tool_approval_requests'] ?? [];
                $paused = is_array($requests) && $requests !== [];
                if (! $paused) {
                    return null;
                }
            }
            $steps++;
        }

        return $paused === true ? $steps : null;
    }

    /**
     * The model steps the turn at the transcript tail has taken: one
     * assistant row per step since the turn's user row, read from the raw
     * stored rows like {@see self::approvalRunSteps()}.
     *
     * An empty prompt records no user row, so it continues this turn whether
     * or not an approval is waiting, and its step count must too.
     */
    public function turnSteps(): int
    {
        $omit = $this->unreplayableRows()['omit'];
        $steps = 0;
        foreach ($this->rows(newestFirst: true) as $stored) {
            if (isset($omit[(int) $stored->position])) {
                continue;
            }
            if ($stored->type === MessageMapper::TYPE_USER) {
                break;
            }
            $steps += $stored->type === MessageMapper::TYPE_ASSISTANT ? 1 : 0;
        }

        return $steps;
    }

    private function afterRecording(): self
    {

        // The relation may already be loaded; without this a caller that reads
        // messages() after record() in the same request sees the stale set.
        $this->unsetRelation('storedMessages');
        self::$written++;

        return $this;
    }
}
