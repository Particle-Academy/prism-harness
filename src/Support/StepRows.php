<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Prism\Harness\Tools\CanonicalJson;
use Prism\Prism\ValueObjects\ToolCall;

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

    /** What a stored question holds of the call the person is shown: its tool and the digest of its arguments. */
    public const SHOWN_CALL = 'harness_call';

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

    /**
     * An assistant row with each question tied to the call it was asked for,
     * as the row stores that call. A question that names no call of the row,
     * or several, is tied to none.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function withShownCalls(array $payload): array
    {
        $questions = is_array($payload['tool_approval_requests'] ?? null) ? $payload['tool_approval_requests'] : [];
        foreach ($questions as $at => $question) {
            $calls = is_array($question) ? self::callsNamed($payload, $question) : [];
            if (count($calls) === 1) {
                $questions[$at] = [...$question, self::SHOWN_CALL => self::shown($calls[0]['name'] ?? null, $calls[0]['arguments'] ?? null)];
            }
        }
        $payload['tool_approval_requests'] = $questions;

        return $payload;
    }

    /**
     * Whether `$call`, and the call the row stores now, are the one the
     * question under this approval was asked for. A question stored before
     * questions were tied to their call says nothing about it: true.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function isShownCall(array $payload, string $approvalId, ToolCall $call): bool
    {
        foreach (StoredAnswer::questions($payload['tool_approval_requests'] ?? null) as $question) {
            if ($question['approval_id'] !== $approvalId || $question['tool_call_id'] !== $call->id || ! array_key_exists(self::SHOWN_CALL, $question)) {
                continue;
            }
            // Read back from a database that can order the keys its own way.
            $link = $question[self::SHOWN_CALL];
            $is = static fn (array $shown): bool => is_array($link) && ($link['tool_name'] ?? null) === $shown['tool_name'] && ($link['args_digest'] ?? null) === $shown['args_digest'];
            $stored = array_filter(self::callsNamed($payload, $question), static fn (array $one): bool => $is(self::shown($one['name'] ?? null, $one['arguments'] ?? null)));
            if ($stored === [] || ! $is(self::shown($call->name, $call->arguments))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The calls of the row that a question names.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  array<array-key, mixed>  $question
     * @return list<array<array-key, mixed>>
     */
    private static function callsNamed(array $payload, array $question): array
    {
        return array_values(array_filter(self::objectCalls($payload['tool_calls'] ?? null) ?? [],
            static fn (array $call): bool => ($call['id'] ?? null) === ($question['tool_call_id'] ?? null)));
    }

    /**
     * What a question holds of a call. The digest is of the arguments the call
     * runs with, so it is the same for an object and for its text.
     *
     * @return array{tool_name: mixed, args_digest: string}
     */
    private static function shown(mixed $name, mixed $arguments): array
    {
        $arguments = (new ToolCall('', '', json_decode((string) json_encode($arguments), true)))->argumentsForResult();

        return ['tool_name' => $name, 'args_digest' => CanonicalJson::digest($arguments)];
    }
}
