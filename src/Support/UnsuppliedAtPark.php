<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Models\Thread;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * How a resume reads a paused step's supplied-at-park record (G-493): the
 * calls it names, by identity. Resolved from the container by the thread,
 * so the cross-language corpus's negative control can put a reader that
 * reads it by POSITION in its place and prove the rows catch one.
 *
 * @internal
 */
class UnsuppliedAtPark
{
    /**
     * Which of `$calls` (the paused step as read, its copies dropped) the
     * step's {@see Thread::UNSUPPLIED_AT_PARK} record names (G-493), by `true`
     * at each call's index. No record (a step an earlier build stored): none.
     * A record that is not a list of entries, or with an entry that names no
     * call of the step as read (or an approval that is not that call's),
     * fails closed: every call.
     *
     * @param  array<array-key, mixed>  $assistant  the paused step's payload as read
     * @param  list<ToolCall>  $calls
     * @param  int  $position  the step's stored position
     * @return array<int, bool>
     */
    public function named(array $assistant, array $calls, int $position): array
    {
        if (! array_key_exists(Thread::UNSUPPLIED_AT_PARK, $assistant)) {
            return array_fill(0, count($calls), false);
        }
        $record = $assistant[Thread::UNSUPPLIED_AT_PARK];
        $all = array_fill(0, count($calls), true);
        if (! is_array($record) || ! array_is_list($record)) {
            return $all;
        }
        $asked = [];
        foreach (is_array($assistant['tool_approval_requests'] ?? null) ? $assistant['tool_approval_requests'] : [] as $request) {
            if (is_array($request) && is_string($request['approval_id'] ?? null) && is_string($request['tool_call_id'] ?? null)) {
                $asked[$request['approval_id']][] = $request['tool_call_id'];
            }
        }
        $named = [];
        foreach ($record as $entry) {
            $id = is_array($entry) ? ($entry['tool_call_id'] ?? null) : null;
            $approval = is_array($entry) && array_key_exists('approval_id', $entry) ? $entry['approval_id'] : false;
            $resolves = is_string($id)
                && array_filter($calls, fn (ToolCall $call): bool => $call->id === $id) !== []
                && ($approval === null || (is_string($approval) && in_array($id, $asked[$approval] ?? [], true)));
            if (! $resolves) {
                return $all;
            }
            $named[$id] = true;
        }

        // Every call under a named id: a repeated id names them all.
        return array_map(fn (ToolCall $call): bool => isset($named[$call->id]), $calls);
    }
}
