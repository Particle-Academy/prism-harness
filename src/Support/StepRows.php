<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

/**
 * What the harness writes on a thread row beside its messages, for the tools
 * a run starts, and how a stored step's calls are read.
 *
 * @internal
 */
final class StepRows
{
    /** What a started call that never got a result reads as (never "not run"). */
    public const INTERRUPTED_RESULT = 'Tool call was interrupted, it may have run';

    /**
     * The write-ahead journal row (PHP only): recorded before an UNGATED call
     * runs inside a model step, whose step is not stored yet, naming the
     * call's tool and arguments; removed by the write that stores the call.
     * One still standing is a call that ran, or may have, with no stored
     * outcome: the conversation answers it as interrupted.
     */
    public const JOURNAL = 'harness_journal';

    /** The ids such a call is sent under, each followed by its row's position. */
    public const JOURNAL_ITEM_ID = 'fc_harness_journal_';

    public const JOURNAL_CALL_ID = 'call_harness_journal_';

    /**
     * The calls of an assistant row: the OBJECT entries of its `tool_calls`
     * list, or null when there is none (the row is not a step, G-408).
     *
     * @return list<array<array-key, mixed>>|null
     */
    public static function objectCalls(mixed $calls): ?array
    {
        if (! is_array($calls) || $calls === [] || ! array_is_list($calls)) {
            return null;
        }
        $objects = array_values(array_filter($calls, 'is_array'));

        /** @var list<array<array-key, mixed>> $objects */
        return $objects === [] ? null : $objects;
    }
}
