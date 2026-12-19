<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Sessions\Session;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Throwable;

/**
 * Stored rows as a release that kept a provider step whose calls repeat an id
 * stored them.
 *
 * The harness now refuses such a step when it receives it, so a test that
 * needs one stored reaches it the way an upgraded application does: from the
 * rows an earlier release wrote. The step is sent with distinct ids, then
 * every id the map names is renamed in the stored rows and the session state,
 * which gives the bytes the earlier release wrote for the step as the
 * provider sent it (that release stored every id as given, and treated
 * distinct and repeated ids alike when it stored them). Nothing else in a row
 * changes.
 */
final class ReleasedSteps
{
    /** The keys holding a call id, a provider call id or a provider item id. */
    private const ID_KEYS = ['id', 'result_id', 'call_id', 'tool_call_id', 'tool_call_result_id', 'tool_use_id'];

    /** @var array<string, string> each id a fake reply was sent with => the id the provider gave */
    private static array $given = [];

    private static bool $asGiven = false;

    /**
     * Run `$turn` with every fake reply carrying the ids as the provider gave
     * them, as the harness receives such a step today.
     *
     * @param  Closure(): mixed  $turn
     */
    public static function asGiven(Closure $turn): mixed
    {
        $was = self::$asGiven;
        self::$asGiven = true;
        try {
            return $turn();
        } finally {
            self::$asGiven = $was;
        }
    }

    /** The error code `$turn` ended with, or the class of a failure without one, or null. */
    public static function failure(Closure $turn): ?string
    {
        try {
            $turn();
        } catch (Throwable $failure) {
            return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
        }

        return null;
    }

    /** A distinct id for a fake reply to carry in place of `$id`, renamed back by stored(). */
    public static function sent(string $id): string
    {
        if (self::$asGiven) {
            return $id;
        }
        $sent = 'released-'.count(self::$given).'-'.$id;
        self::$given[$sent] = $id;

        return $sent;
    }

    /**
     * `$value` with every id sent() handed out renamed back, as the request
     * or event the earlier release produced carried it.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    public static function restore(array $value): array
    {
        return self::walk($value, self::$given);
    }

    /** The id the provider gave for an id sent() handed out (any other id as it is). */
    public static function given(string $id): string
    {
        return self::$given[$id] ?? $id;
    }

    /** Rename every id sent() handed out back to the id the provider gave. */
    public static function stored(): void
    {
        self::rename(self::$given);
    }

    /**
     * Rename ids in every stored row and every session state entry.
     *
     * @param  array<string, string>  $map  the id each step was sent with => the id the provider gave it
     */
    public static function rename(array $map): void
    {
        foreach (['harness_thread_messages' => 'id', 'harness_session_state' => 'key'] as $table => $key) {
            foreach (DB::table($table)->get() as $row) {
                $payload = json_decode((string) $row->payload, true);
                if (! is_array($payload)) {
                    continue;
                }
                $renamed = self::walk($payload, $map);
                if ($renamed !== $payload) {
                    DB::table($table)->where($key, $row->{$key})->update(['payload' => json_encode($renamed, JSON_THROW_ON_ERROR)]);
                }
            }
        }
    }

    /**
     * Run a turn on a session holding such a step. A core that refuses to
     * send such a step back (0.156.2 on) ends the turn with the code
     * `unreplayable_stored_content` until the host recovers the thread; that
     * refusal, and only on such a core, is let through (null). Anything the
     * turn ran or stored before it is still there to be asserted.
     *
     * @param  Closure(): mixed  $turn
     */
    public static function turn(Closure $turn): mixed
    {
        try {
            return $turn();
        } catch (Throwable $failure) {
            if ($failure instanceof HasErrorCode && $failure->code() === 'unreplayable_stored_content' && self::coreRefusesRepeatedIds()) {
                return null;
            }

            throw $failure;
        }
    }

    /** Whether the installed core refuses to send back a step whose calls share an id (it does from 0.156.2). */
    public static function coreRefusesRepeatedIds(): bool
    {
        return InstalledVersions::satisfies(new VersionParser, 'particle-academy/prism', '>=0.156.2');
    }

    /**
     * The approval requests of the newest stored step, as the session reads them.
     *
     * @return list<ToolApprovalRequest>
     */
    public static function pending(Session $session): array
    {
        $row = $session->thread()->storedMessages()->where('type', 'assistant')->reorder('position', 'desc')->get()
            ->first(fn ($row): bool => ($row->payload['tool_approval_requests'] ?? []) !== []);

        return $row === null ? [] : array_map(
            fn (array $request): ToolApprovalRequest => new ToolApprovalRequest($request['approval_id'], $request['tool_call_id'], $request['arguments_format'] ?? null),
            array_values($row->payload['tool_approval_requests']),
        );
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  array<string, string>  $map
     * @return array<array-key, mixed>
     */
    private static function walk(array $value, array $map): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::walk($item, $map);
            } elseif (is_string($key) && in_array($key, self::ID_KEYS, true) && is_string($item) && isset($map[$item])) {
                $value[$key] = $map[$item];
            }
        }

        return $value;
    }
}
