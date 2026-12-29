<?php

declare(strict_types=1);

namespace Prism\Harness\Tools;

use Closure;
use Illuminate\Support\Carbon;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\CallPairing;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\RunHooks;
use Prism\Harness\Support\StepRows;
use Prism\Harness\Support\StoredAnswer;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolResult;
use Throwable;

/**
 * Tools that outlast their turn (G-391.6 A): the pending record, the
 * completion capability, and the in-process marks a model step carries.
 *
 * THE CAPABILITY. 32 random bytes, `phc_` + 64 hex. The raw value exists
 * once, as the argument of the tool's `$start`; the store keeps only its
 * SHA-256, compared in constant time. It is never put in an event, a log,
 * telemetry, the thread, the store, an exception message or a tool result.
 * Whoever holds it can write a tool result the model will trust, so it is
 * scoped to one call of one run of one session, and used once.
 *
 * RECORDED BEFORE ANY SIDE EFFECT. The call's entry is durable before
 * `$start` runs, so a worker that dies after starting the job leaves a
 * record behind rather than a job nobody knows about.
 *
 * The durable record lives at `<sessionKey>:pending-tools`; see
 * {@see self::record()} for its shape.
 */
final class PendingTools
{
    public const MARKER = 'harness-pending:';

    public const PENDING_TEXT = 'Pending: this tool is still running; its result will follow when it completes.';

    public const NOT_HERE = 'Not run: this tool can go pending only inside a harness model step.';

    public const BAD_DEADLINE = "Not run: a pending tool's deadline must be between 1 and 86400 seconds.";

    public const BAD_HANDLE = "Not run: a pending tool's handle is malformed.";

    /**
     * A start that threw (review round 3): it may have dispatched the job
     * before it threw, so it may have run. Never "Not run".
     */
    public const START_FAILED = StepRows::INTERRUPTED_RESULT;

    public const EXPIRED_TEXT = 'Error: the tool did not complete before its deadline.';

    /**
     * A cancelled pending call. Every held call STARTED (its start returned
     * before the step was held), so it may have run: the standard
     * interrupted text, never "Not run". A call a cancel reaches before its
     * tool runs never starts, and reads {@see CancelGuardedTool::REFUSAL}.
     */
    public const CANCELLED_TEXT = StepRows::INTERRUPTED_RESULT;

    /**
     * Who completed a held call when the completing call named no actor, or
     * when nothing completed it (a cancel, expiry on a request): G-489. Never
     * the actor of the turn that went pending.
     */
    public const HOST_ACTOR = 'host';

    public const MIN_DEADLINE = 1;

    public const MAX_DEADLINE = 86400;

    private const HANDLE = '/^[A-Za-z0-9._:\/@+-]{1,128}$/D';

    private const CAPABILITY = '/^phc_[0-9a-f]{64}$/D';

    /** @var array<string, Session> the session of each run that may go pending, by run id */
    private array $sessions = [];

    /** @var array<string, string> run id by the nonce of each mark this process issued */
    private static array $marks = [];

    /** @var Closure(): int */
    private Closure $clock;

    public function __construct(?Closure $clock = null)
    {
        // Marks are forgotten per run when its reading ends ({@see self::forgetRun()}),
        // never wholesale here: another run of this process may still hold its own.
        $this->clock = $clock ?? static fn (): int => Carbon::now()->getTimestamp();
    }

    /** @param (Closure(): int)|null $clock unix seconds; null restores the system clock */
    public function useClock(?Closure $clock): void
    {
        $this->clock = $clock ?? static fn (): int => Carbon::now()->getTimestamp();
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /** @internal The runtime: run `$runId` of `$session` may go pending while it reads. */
    public function attach(string $runId, Session $session): void
    {
        $this->sessions[$runId] = $session;
    }

    /** @internal */
    public function detach(string $runId): void
    {
        unset($this->sessions[$runId]);
    }

    /**
     * A tool of run `$runId` returned `$pending`: record it, start it, and
     * give core the mark that stands in for its result until it completes.
     * Anything else is refused with a fixed text, and nothing starts; each
     * refusal is recorded as one ({@see ToolRefusals}), so the step stream
     * labels it refused.
     *
     * @internal Called by {@see CancelGuardedTool}.
     */
    public function open(?string $runId, string $toolName, PendingTool $pending): string
    {
        $session = $runId === null ? null : ($this->sessions[$runId] ?? null);
        if ($runId === null || $session === null || ! RunHooks::generatingRun($runId)) {
            return ToolRefusals::record($runId, $toolName, self::NOT_HERE);
        }
        $deadline = $pending->deadlineSeconds;
        if (! is_int($deadline) || $deadline < self::MIN_DEADLINE || $deadline > self::MAX_DEADLINE) {
            return ToolRefusals::record($runId, $toolName, self::BAD_DEADLINE);
        }
        $handle = $pending->handle;
        if ($handle !== null && (! is_string($handle) || preg_match(self::HANDLE, $handle) !== 1)) {
            return ToolRefusals::record($runId, $toolName, self::BAD_HANDLE);
        }
        $nonce = bin2hex(random_bytes(16));
        $capability = 'phc_'.bin2hex(random_bytes(32));
        $entry = [
            'id' => $nonce,
            'hash' => hash('sha256', $capability),
            'tool_call_id' => null,
            'tool_name' => $toolName,
            'deadline_at' => $this->now() + $deadline,
            'handle' => $handle,
            'status' => 'starting',
            'output' => null,
        ];
        // A cancel that landed while the tool decided to go pending (review
        // round 3): nothing is recorded and nothing starts.
        if ($session->cancelRequestedFor($runId)) {
            return ToolRefusals::record($runId, $toolName, CancelGuardedTool::REFUSAL);
        }
        $record = $session->pendingToolRecord() ?? ['run_id' => $runId, 'held' => [], 'journal' => [], 'tool_names' => [], 'calls' => []];
        if (($record['run_id'] ?? null) !== $runId) {
            return ToolRefusals::record($runId, $toolName, self::NOT_HERE);
        }
        $record['calls'][] = $entry;
        // DURABLE BEFORE THE JOB STARTS.
        $session->putPendingToolRecord($record);
        try {
            // And again once the record is durable, right before the job starts.
            if ($session->cancelRequestedFor($runId)) {
                $this->forgetEntry($session, $nonce);

                return ToolRefusals::record($runId, $toolName, CancelGuardedTool::REFUSAL);
            }
            ($pending->start)($capability);
        } catch (Throwable) {
            // The error's text is never read: it may carry the capability.
            $this->forgetEntry($session, $nonce);

            return self::START_FAILED;
        } finally {
            $capability = null;
        }
        self::$marks[$nonce] = $runId;

        return self::MARKER.$nonce;
    }

    /** The nonce of a mark this process issued (for `$runId`, when given), or null. */
    public static function markOf(mixed $result, ?string $runId = null): ?string
    {
        if (! is_string($result) || ! str_starts_with($result, self::MARKER)) {
            return null;
        }
        $nonce = substr($result, strlen(self::MARKER));
        $owner = self::$marks[$nonce] ?? null;

        return $owner !== null && ($runId === null || $owner === $runId) ? $nonce : null;
    }

    /** @param iterable<mixed> $results ToolResults of one step */
    public static function anyMarked(iterable $results): bool
    {
        foreach ($results as $result) {
            if (is_object($result) && property_exists($result, 'result') && self::markOf($result->result) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A stream event as a caller sees it: a pending call's result event
     * carries {@see self::PENDING_TEXT}, never the in-process mark.
     */
    public static function shown(StreamEvent $event): StreamEvent
    {
        if (! $event instanceof ToolResultEvent || self::markOf($event->toolResult->result) === null) {
            return $event;
        }
        $result = $event->toolResult;

        return new ToolResultEvent($event->id, $event->timestamp,
            new ToolResult($result->toolCallId, $result->toolName, $result->args, self::PENDING_TEXT, $result->toolCallResultId),
            $event->messageId, $event->success, $event->error);
    }

    /** @internal Forget the marks of a run that ended. */
    public static function forgetRun(string $runId): void
    {
        self::$marks = array_filter(self::$marks, static fn (string $owner): bool => $owner !== $runId);
    }

    /**
     * Whether `$capability` is shaped like one this package issues. Anything
     * else is `unknown` before any read.
     */
    public static function wellFormed(#[\SensitiveParameter] string $capability): bool
    {
        return preg_match(self::CAPABILITY, $capability) === 1;
    }

    /**
     * The index of the call `$capability` completes, compared in constant
     * time against every stored hash; null when none matches.
     *
     * @param  array<string, mixed>  $record
     */
    public static function callFor(array $record, #[\SensitiveParameter] string $capability): ?int
    {
        $hash = hash('sha256', $capability);
        $found = null;
        $calls = is_array($record['calls'] ?? null) ? $record['calls'] : [];
        foreach ($calls as $index => $call) {
            $stored = is_array($call) && is_string($call['hash'] ?? null) ? $call['hash'] : str_repeat('0', 64);
            if (hash_equals($stored, $hash) && $found === null) {
                $found = (int) $index;
            }
        }

        return $found;
    }

    /**
     * The view a host may read: never a hash, never a capability.
     *
     * @param  array<string, mixed>|null  $record
     * @return list<array{toolCallId: ?string, toolName: string, deadlineAt: int, handle: ?string, status: string}>
     */
    public static function view(?array $record): array
    {
        if (($record['cancelled'] ?? false) === true) {
            return [];
        }
        $view = [];
        foreach (is_array($record['calls'] ?? null) ? $record['calls'] : [] as $call) {
            if (! is_array($call)) {
                continue;
            }
            $view[] = [
                'toolCallId' => is_string($call['tool_call_id'] ?? null) ? $call['tool_call_id'] : null,
                'toolName' => is_string($call['tool_name'] ?? null) ? $call['tool_name'] : '',
                'deadlineAt' => is_int($call['deadline_at'] ?? null) ? $call['deadline_at'] : 0,
                'handle' => is_string($call['handle'] ?? null) ? $call['handle'] : null,
                'status' => is_string($call['status'] ?? null) ? $call['status'] : 'pending',
            ];
        }

        return $view;
    }

    /**
     * The approvals the held step asks for whose call has no result. The
     * thread does not know them yet: the step is stored once its pending
     * calls settle. Never fails: a cancel is stored whatever the held rows
     * hold. Where one of them cannot be read as a message, every approval
     * their stored text names counts as open.
     *
     * @internal Read when a person stops what the step asked for.
     *
     * @param  array<string, mixed>|null  $record
     * @return list<string>
     */
    public static function openApprovals(?array $record): array
    {
        try {
            return self::openApprovalsOf($record);
        } catch (Throwable) {
            $named = [];
            foreach (is_array($record['held'] ?? null) ? $record['held'] : [] as $row) {
                $payload = is_array($row) && is_array($row['payload'] ?? null) ? $row['payload'] : [];
                $named = [...$named, ...array_column(StoredAnswer::questions($payload['tool_approval_requests'] ?? null), 'approval_id')];
            }

            return array_values(array_filter($named, static fn (string $id): bool => $id !== ''));
        }
    }

    /**
     * @param  array<string, mixed>|null  $record
     * @return list<string>
     */
    private static function openApprovalsOf(?array $record): array
    {
        $messages = [];
        foreach (is_array($record['held'] ?? null) ? $record['held'] : [] as $row) {
            if (is_array($row) && is_string($row['type'] ?? null) && is_array($row['payload'] ?? null)) {
                /** @var array<string, mixed> $payload */
                $payload = $row['payload'];
                $messages[] = MessageMapper::fromArray($row['type'], $payload);
            }
        }
        $open = [];
        foreach ($messages as $at => $step) {
            if (! $step instanceof AssistantMessage || $step->toolApprovalRequests === []) {
                continue;
            }
            $results = [];
            foreach (array_slice($messages, $at + 1) as $later) {
                if ($later instanceof AssistantMessage) {
                    break;
                }
                if ($later instanceof ToolResultMessage) {
                    $results[] = CallPairing::ofResults($later->toolResults);
                }
            }
            $calls = CallPairing::ofCalls($step->toolCalls);
            $answered = CallPairing::answered($calls, $results);
            $requests = array_values($step->toolApprovalRequests);
            $paired = CallPairing::requests($calls, array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $requests), $answered);
            foreach ($requests as $i => $request) {
                // One that names no call of the step counts as open too.
                if ($paired[$i] === null || ! $answered[$paired[$i]]) {
                    $open[] = $request->approvalId;
                }
            }
        }

        return $open;
    }

    private function forgetEntry(Session $session, string $nonce): void
    {
        $record = $session->pendingToolRecord();
        if ($record === null) {
            return;
        }
        $record['calls'] = array_values(array_filter(is_array($record['calls'] ?? null) ? $record['calls'] : [],
            static fn (mixed $call): bool => ! is_array($call) || ($call['id'] ?? null) !== $nonce));
        $session->putPendingToolRecord($record['calls'] === [] && ($record['held'] ?? []) === [] ? null : $record);
    }
}
