<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Prism\Harness\Support\StoredStepCheck;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * What core's approval resolution would have written back, when it stopped
 * before writing it.
 *
 * Core resolves a resumed run's approved calls one by one and merges their
 * results into the history only once every call is resolved. When a turn ends
 * part-way (a tool that throws its own exception, a stream the consumer
 * abandons), the calls already run have no result in the record, and the next
 * resume runs them again. merged() builds the message core would have built
 * for the results resolved so far, so the harness can record it.
 *
 * Only what is new is added: a tool result message holding the results that
 * were missing, and no decision. The messages already there are left as they
 * are, so nothing stored is repeated. Core reads every tool result message
 * after an assistant step as one, and the thread replays consecutive tool
 * result rows as one message, so every call is still answered.
 *
 * @internal
 */
final class ResolvedApprovals
{
    /**
     * The messages with one tool result message added at the end, holding
     * the results in $resolved for the last assistant step's own tool calls
     * that have no result yet, and only when decisions were recorded after
     * it; null when there is nothing to add.
     *
     * @param  list<Message>  $messages
     * @param  list<ToolResult>  $resolved
     * @return list<Message>|null
     */
    public static function merged(array $messages, array $resolved): ?array
    {
        $assistant = null;
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i] instanceof AssistantMessage && $messages[$i]->toolCalls !== []) {
                $assistant = $i;

                break;
            }
        }
        if ($resolved === [] || $assistant === null) {
            return null;
        }
        $results = [];
        $responses = [];
        foreach ($messages as $index => $message) {
            if ($index > $assistant && $message instanceof ToolResultMessage) {
                $results = [...$results, ...$message->toolResults];
                $responses = [...$responses, ...$message->toolApprovalResponses];
            }
        }
        // Only what core's resolution produces: results for this assistant
        // step's own calls that had no result yet, after decisions were made
        // on it. Anything else (a tool result of a later step that arrived
        // early, a call of another turn) is not a resolution.
        if ($responses === []) {
            return null;
        }
        $known = [];
        foreach ($results as $result) {
            $known[$result->toolCallId] = true;
        }
        $own = [];
        $last = $messages[$assistant];
        if ($last instanceof AssistantMessage) {
            foreach ($last->toolCalls as $call) {
                $own[$call->id] = true;
            }
        }
        $new = array_values(array_filter($resolved, fn (ToolResult $result): bool => isset($own[$result->toolCallId]) && ! isset($known[$result->toolCallId])));
        if ($new === []) {
            return null;
        }

        return [...$messages, new ToolResultMessage($new)];
    }

    /**
     * Whether a call of the last assistant step with calls can still start:
     * its approval is stored behind the step, no denial of it is, and it has
     * no result, neither there nor in $resolved.
     *
     * @param  list<Message>  $messages
     * @param  list<ToolResult>  $resolved
     */
    public static function anotherCanStart(array $messages, array $resolved): bool
    {
        $step = null;
        $done = [];
        $answers = [];
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                [$step, $done, $answers] = [$message, [], []];
            } elseif ($message instanceof ToolResultMessage) {
                $done = [...$done, ...$message->toolResults];
                foreach ($message->toolApprovalResponses as $response) {
                    $answers[$response->approvalId] = $response->approved && ($answers[$response->approvalId] ?? true);
                }
            }
        }
        if ($step === null) {
            return false;
        }
        $approved = [];
        foreach ($step->toolApprovalRequests as $request) {
            if ($answers[$request->approvalId] ?? false) {
                $approved[$request->toolCallId] = true;
            }
        }
        $done = array_count_values(array_map(static fn (ToolResult $result): string => $result->toolCallId, [...$done, ...$resolved]));
        foreach ($step->toolCalls as $call) {
            if (($done[$call->id] ?? 0) > 0) {
                $done[$call->id]--;
            } elseif (isset($approved[$call->id])) {
                return true;
            }
        }

        return false;
    }

    /**
     * $messages with only what is new in their result messages: without the
     * results in $stored, and without what those result messages of $history
     * hold that core replaced by its merged one. One stored result stands for
     * one result: a second one with the same text is new. So is one with other
     * arguments: calls of one step can share an id, and only their arguments
     * tell whose result it is.
     *
     * @param  list<Message>  $messages  what the history does not hold
     * @param  list<ToolResult>  $stored
     * @param  list<Message>  $history
     * @param  list<Message>  $sent  the messages as core left them
     * @return list<Message>
     */
    public static function withoutStored(array $messages, array $stored, array $history, array $sent): array
    {
        $answers = [];
        $there = array_fill_keys(array_map(spl_object_id(...), $sent), true);
        foreach ($history as $message) {
            if ($message instanceof ToolResultMessage && ! isset($there[spl_object_id($message)])) {
                $stored = [...$stored, ...$message->toolResults];
                $answers = [...$answers, ...$message->toolApprovalResponses];
            }
        }
        if ($stored === [] && $answers === []) {
            return $messages;
        }
        // Through JSON, as they are stored: 1.0 is read back as 1.
        $arguments = static fn (ToolResult $result): string => StoredStepCheck::canonical(json_decode((string) json_encode($result->args), true));
        $rest = [];
        foreach ($messages as $message) {
            if (! $message instanceof ToolResultMessage) {
                $rest[] = $message;

                continue;
            }
            $new = [];
            foreach ($message->toolResults as $result) {
                foreach ($stored as $at => $one) {
                    if ([$one->toolCallId, $one->toolName, $one->toolCallResultId, $one->result]
                        === [$result->toolCallId, $result->toolName, $result->toolCallResultId, $result->result]
                        && $arguments($one) === $arguments($result)) {
                        unset($stored[$at]);

                        continue 2;
                    }
                }
                $new[] = $result;
            }
            $given = array_values(array_filter($message->toolApprovalResponses, static fn (ToolApprovalResponse $answer): bool => ! in_array($answer, $answers, true)));
            if ($new !== [] || $given !== []) {
                $rest[] = new ToolResultMessage($new, $given);
            }
        }

        return $rest;
    }
}
