<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use Generator;
use Prism\Harness\Models\Thread;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * Consecutive tool result rows, replayed as ONE message.
 *
 * An approval leaves several: the results of the tools the stopped step did
 * run, the decision recorded by approve(), and the merged message Prism builds
 * when the run resumes. Rows are never rewritten, so all of them stay stored.
 * Replayed as they are, a provider receives the same tool output twice, and
 * Anthropic receives an empty user turn for the decision-only row, which it
 * refuses. Folded, the model sees each call's result once, as it did live.
 *
 * A later row's result for the same call replaces an earlier one, in the
 * earlier one's position. The same call is the same tool call id, tool name
 * AND arguments (the n-th such result of a row replacing the n-th of an
 * earlier row), never the call id alone: a provider may give two calls of one
 * step the same id, and each keeps its own result. A decision is keyed by its
 * approval id, and the one that stands is the same in every row: a denial,
 * when any decision recorded for that approval is one, and otherwise the first
 * approval. A later approval never replaces a denial, and a denial
 * revokes an approval no run has acted on yet.
 */
class ToolResultRuns
{
    /**
     * @param  iterable<int, Message>  $messages
     * @param  array<int, int>  $answers  message index => index of the step that
     *                                    harness result row answers
     * @param  array<int, true>  $additive  the rows of new outcomes, by object id: they restate no earlier result
     * @param  array<int, list<string>>  $mayHaveRun  by message index of a step: its requested calls that may have run without a trace (see Thread::approvalsToGiveAgain())
     * @param  bool  $toSend  answer the last step's calls that no result answers and no request names too
     * @param  array<int, array<array-key, string>>  $texts  by message index of a step: what its refused calls without a result read, by call id
     * @param  bool  $byOrder  the format sends no ids: a result is read for the call at its place
     * @return Generator<int, Message>
     */
    public static function fold(iterable $messages, array $answers = [], array $additive = [], bool $toSend = false, array $mayHaveRun = [], array $texts = [], bool $byOrder = false): Generator
    {
        $messages = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        /** @var \SplObjectStorage<Message, list<string>> $unknown */
        $unknown = new \SplObjectStorage;
        foreach ($mayHaveRun as $index => $callIds) {
            $unknown[$messages[$index]] = $callIds;
        }
        /** @var \SplObjectStorage<Message, array<array-key, string>> $read */
        $read = new \SplObjectStorage;
        foreach ($texts as $index => $ofCalls) {
            $read[$messages[$index]] = $ofCalls;
        }
        $final = self::finalDecisions($messages);

        yield from self::oncePerSegment(array_map(
            static fn (Message $message): Message => $message instanceof ToolResultMessage ? self::withFinalDecisions($message, $final) : $message,
            self::earlierStepsAnswered(iterator_to_array(self::foldRuns(self::resultsAfterTheirStep(self::withAnswersInPlace($messages, $answers)), $additive), false), $toSend, $unknown, $read, $byOrder),
        ));
    }

    /** What a call with no stored result that no approval request names is sent with. Never stored. */
    public const NO_RESULT = 'Tool call has no stored result, it may have run';

    /**
     * The results no run stores: those made for a request, and those storedOnce() names.
     *
     * @var \WeakMap<ToolResult, true>|null
     */
    private static ?\WeakMap $unstored = null;

    /**
     * `$messages` without the results made for a request (see NO_RESULT):
     * core hands them back beside the results it resolved. Nor is that text
     * ever stored for a run, whatever result holds it, nor the one stored
     * already when a message followed an approval (see
     * Thread::recordStarted()). A row left with nothing is dropped.
     *
     * @param  iterable<Message>  $messages
     * @return list<Message>
     */
    public static function withoutUnstored(iterable $messages): array
    {
        $out = [];
        foreach ($messages as $message) {
            if ($message instanceof ToolResultMessage) {
                $unstored = self::$unstored ??= new \WeakMap;
                $kept = array_values(array_filter($message->toolResults, static fn (ToolResult $result): bool => ! isset($unstored[$result]) && ! in_array($result->result, [self::NO_RESULT, Thread::PASSED_RESULT], true)));
                if (count($kept) !== count($message->toolResults)) {
                    if ($kept === [] && $message->toolApprovalResponses === []) {
                        continue;
                    }
                    $message = new ToolResultMessage($kept, $message->toolApprovalResponses);
                }
            }
            $out[] = $message;
        }

        return $out;
    }

    /** A result of the application that is read from its own row only: no run stores it again. */
    public static function storedOnce(ToolResult $result): void
    {
        self::$unstored ??= new \WeakMap;
        self::$unstored[$result] = true;
    }

    /** What a call of an earlier step with no result of its own is replayed with, when an approval request names it. */
    public const REPLACED_RESULT = 'Tool call was not run because a later step replaced it';

    /**
     * `$messages` with every call of a step that is not the last tool-call
     * step, and that no result answers, given ONE result in the replay:
     * {@see self::REPLACED_RESULT} when an approval request names it, and
     * {@see self::NO_RESULT} when none does or it is one of
     * `$mayHaveRun`. A refused call reads its text in `$texts`. With `$toSend` so are
     * the last step's calls that no request names. No later turn resolves such a
     * call (core resolves only the newest step), and a provider rejects a
     * request with a tool call that is not answered in the very next
     * message. Nothing is stored. Results pair with calls by id and tool
     * name, in order.
     *
     * @param  list<Message>  $messages
     * @param  \SplObjectStorage<Message, list<string>>  $mayHaveRun
     * @param  \SplObjectStorage<Message, array<array-key, string>>  $texts
     * @param  bool  $byOrder  see fold()
     * @return list<Message>
     */
    private static function earlierStepsAnswered(array $messages, bool $toSend, \SplObjectStorage $mayHaveRun, \SplObjectStorage $texts, bool $byOrder): array
    {
        $last = null;
        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $last = $index;
            }
        }
        $out = [];
        foreach (array_keys($messages) as $index) {
            // Read here: a step's result row may have been completed below.
            $message = $messages[$index];
            $out[] = $message;
            if (! $message instanceof AssistantMessage || $message->toolCalls === [] || ($index === $last && ! $toSend)) {
                continue;
            }
            $requested = array_fill_keys(array_map(static fn (ToolApprovalRequest $request): string => $request->toolCallId, $message->toolApprovalRequests), true);
            if (isset($mayHaveRun[$message])) {
                $requested = array_diff_key($requested, array_fill_keys($mayHaveRun[$message], true));
            }
            $next = $messages[$index + 1] ?? null;
            $held = [];
            foreach ($next instanceof ToolResultMessage ? $next->toolResults : [] as $result) {
                $key = self::ownerKey($result->toolCallId, $result->toolName);
                $held[$key] = ($held[$key] ?? 0) + 1;
            }
            $missing = [];
            foreach ($message->toolCalls as $call) {
                $key = self::ownerKey($call->id, $call->name);
                if (($held[$key] ?? 0) > 0) {
                    $held[$key]--;

                    continue;
                }
                if ($index === $last && in_array($call->id, array_map(static fn (int|string $id): string => StepCallIds::callNamed((string) $id, $message->toolCalls), array_keys($requested)), true)) {
                    // Its approval decides it.
                    continue;
                }
                $text = isset($texts[$message]) ? ($texts[$message][$call->id] ?? null) : null;
                $made = new ToolResult($call->id, $call->name, $call->argumentsForResult(), $text ?? (isset($requested[$call->id]) ? self::REPLACED_RESULT : self::NO_RESULT), $call->resultId);
                self::$unstored ??= new \WeakMap;
                self::$unstored[$made] = true;
                $missing[] = $made;
            }
            if ($missing === []) {
                continue;
            }
            if ($next instanceof ToolResultMessage) {
                $results = [...$next->toolResults, ...$missing];
                $messages[$index + 1] = new ToolResultMessage($byOrder ? self::inOrderOfCalls($results, $message->toolCalls) : $results, $next->toolApprovalResponses);
            } else {
                $out[] = new ToolResultMessage($missing);
            }
        }

        return $out;
    }

    /**
     * `$results` with each one where its call stands in `$calls`, any other
     * behind them. The n-th with an id and a tool is for the n-th such call.
     *
     * @param  array<int, ToolResult>  $results
     * @param  array<int, ToolCall>  $calls
     * @return list<ToolResult>
     */
    private static function inOrderOfCalls(array $results, array $calls): array
    {
        $ordered = [];
        foreach ($calls as $call) {
            foreach ($results as $at => $result) {
                if (self::ownerKey($result->toolCallId, $result->toolName) === self::ownerKey($call->id, $call->name)) {
                    $ordered[] = $result;
                    unset($results[$at]);

                    break;
                }
            }
        }

        return [...$ordered, ...array_values($results)];
    }

    /**
     * `$messages` with each step's tool result rows moved directly after the
     * step, ahead of every other row of its segment. A provider
     * requires a tool call to be answered in the very next message, so a
     * user, assistant text or system row recorded between a step and its
     * results (a host's row while the call ran, or a new message before the
     * resolution) would otherwise leave the call unanswered in every later
     * request. Within each group the order is kept.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    public static function resultsAfterTheirStep(array $messages): array
    {
        $out = [];
        $others = null;
        foreach ($messages as $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                array_push($out, ...($others ?? []));
                $out[] = $message;
                $others = [];

                continue;
            }
            if ($others !== null && ! $message instanceof ToolResultMessage) {
                $others[] = $message;

                continue;
            }
            $out[] = $message;
        }

        return [...$out, ...($others ?? [])];
    }

    /**
     * `$messages` with each harness result row that names an earlier step
     * moved to the end of that step's rows, so it is read as that step's,
     * not as a later step's. A mark that does not name an earlier
     * tool-call step with a call of each of its results' ids and tool names
     * is ignored: the row stays where it is.
     *
     * @param  list<Message>  $messages
     * @param  array<int, int>  $answers
     * @return list<Message>
     */
    private static function withAnswersInPlace(array $messages, array $answers): array
    {
        $moved = [];
        foreach ($answers as $index => $target) {
            $row = $messages[$index] ?? null;
            $step = $messages[$target] ?? null;
            if (! $row instanceof ToolResultMessage || ! $step instanceof AssistantMessage || $step->toolCalls === [] || $target >= $index) {
                continue;
            }
            $calls = [];
            foreach ($step->toolCalls as $call) {
                $calls[self::ownerKey($call->id, $call->name)] = true;
            }
            foreach ($row->toolResults as $result) {
                if (! isset($calls[self::ownerKey($result->toolCallId, $result->toolName)])) {
                    continue 2;
                }
            }
            // The end of the step's rows: just before the next tool-call step.
            $end = null;
            for ($i = $target + 1; $i < $index; $i++) {
                if ($messages[$i] instanceof AssistantMessage && $messages[$i]->toolCalls !== []) {
                    $end = $i;

                    break;
                }
            }
            if ($end !== null) {
                $moved[$index] = $end;
            }
        }
        if ($moved === []) {
            return $messages;
        }

        $out = [];
        foreach ($messages as $index => $message) {
            foreach (array_keys($moved, $index, true) as $from) {
                $out[] = $messages[$from];
            }
            if (! isset($moved[$index])) {
                $out[] = $message;
            }
        }

        return $out;
    }

    /**
     * @param  iterable<int, Message>  $messages
     * @param  array<int, true>  $additive
     * @return Generator<int, Message>
     */
    private static function foldRuns(iterable $messages, array $additive = []): Generator
    {
        /** @var list<ToolResultMessage> $run */
        $run = [];

        foreach ($messages as $message) {
            if ($message instanceof ToolResultMessage) {
                $run[] = $message;

                continue;
            }

            if ($run !== []) {
                yield static::merge($run, $additive);
                $run = [];
            }

            yield $message;
        }

        if ($run !== []) {
            yield static::merge($run, $additive);
        }
    }

    /**
     * Each call's result EXACTLY ONCE in its step's segment (the rows after
     * an assistant step with tool calls, up to the next one), also across
     * result rows that other rows separate, such as a new message's user
     * row before core's resolution row. A later result for the same call
     * replaces the earlier one in the earlier one's position, as within a
     * run. A result that answers none of the step's calls (by id and tool
     * name) is not replayed: a result counts only for the step whose rows it
     * sits in. A row left with no result and no decision is dropped.
     *
     * @param  list<Message>  $messages
     * @return list<Message>
     */
    private static function oncePerSegment(array $messages): array
    {
        /** @var array<string, array{0: int, 1: int}> $placed  call key => [message index, result index] */
        $placed = [];
        /** @var array<int, list<ToolResult>> $results */
        $results = [];
        /** @var array<string, true>|null $owners  the segment's calls, by id and tool name */
        $owners = null;
        foreach ($messages as $index => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $placed = [];
                $owners = [];
                foreach ($message->toolCalls as $call) {
                    $owners[self::ownerKey($call->id, $call->name)] = true;
                }

                continue;
            }
            if (! $message instanceof ToolResultMessage) {
                continue;
            }
            $results[$index] = [];
            $seen = [];
            foreach ($message->toolResults as $result) {
                if ($owners !== null && ! isset($owners[self::ownerKey($result->toolCallId, $result->toolName)])) {
                    // Not a result of this step's calls: it is not replayed.
                    continue;
                }
                $same = self::callKey($result);
                $seen[$same] = ($seen[$same] ?? 0) + 1;
                $key = $same.'#'.$seen[$same];
                if (isset($placed[$key])) {
                    [$at, $position] = $placed[$key];
                    $results[$at][$position] = $result;

                    continue;
                }
                $placed[$key] = [$index, count($results[$index])];
                $results[$index][] = $result;
            }
        }

        $out = [];
        foreach ($messages as $index => $message) {
            if (! $message instanceof ToolResultMessage) {
                $out[] = $message;

                continue;
            }
            $kept = $results[$index];
            if ($kept === [] && $message->toolApprovalResponses === []) {
                continue;
            }
            $out[] = $kept === $message->toolResults ? $message : new ToolResultMessage($kept, $message->toolApprovalResponses);
        }

        return $out;
    }

    /**
     * The decision that stands for each approval across all of `$messages`
     *: a denial, when any decision recorded for it is one, and
     * otherwise the first approval.
     *
     * @param  list<Message>  $messages
     * @return array<string, ToolApprovalResponse>
     */
    private static function finalDecisions(array $messages): array
    {
        $final = [];
        foreach ($messages as $message) {
            if (! $message instanceof ToolResultMessage) {
                continue;
            }
            foreach ($message->toolApprovalResponses as $decision) {
                $standing = $final[$decision->approvalId] ?? null;
                if ($standing === null || ($standing->approved && ! $decision->approved)) {
                    $final[$decision->approvalId] = $decision;
                }
            }
        }

        return $final;
    }

    /**
     * `$message` with one decision per approval, the one that stands.
     *
     * @param  array<string, ToolApprovalResponse>  $final
     */
    private static function withFinalDecisions(ToolResultMessage $message, array $final): ToolResultMessage
    {
        $decisions = [];
        foreach ($message->toolApprovalResponses as $decision) {
            $decisions[$decision->approvalId] ??= $final[$decision->approvalId] ?? $decision;
        }
        $decisions = array_values($decisions);
        if ($decisions === $message->toolApprovalResponses) {
            return $message;
        }

        return new ToolResultMessage($message->toolResults, $decisions);
    }

    /**
     * @param  list<ToolResultMessage>  $run
     * @param  array<int, true>  $additive
     */
    protected static function merge(array $run, array $additive = []): ToolResultMessage
    {
        if (count($run) === 1) {
            return $run[0];
        }

        /** @var array<string, ToolResult> $results */
        $results = [];
        /** @var array<string, ToolApprovalResponse> $decisions */
        $decisions = [];

        foreach ($run as $message) {
            $seen = [];
            $adds = isset($additive[spl_object_id($message)]);
            foreach ($message->toolResults as $result) {
                // The same call is the same id, tool name and arguments, the
                // n-th such result of a row replacing the n-th of an earlier
                // row; never the id alone. A row of new outcomes
                // restates nothing: its results come after those held.
                $same = self::callKey($result);
                $seen[$same] = ($seen[$same] ?? ($adds ? count(array_filter(array_keys($results), static fn (string $key): bool => str_starts_with($key, $same.'#'))) : 0)) + 1;
                $results[$same.'#'.$seen[$same]] = $result;
            }

            foreach ($message->toolApprovalResponses as $decision) {
                $decisions[$decision->approvalId] = $decision;
            }
        }

        return new ToolResultMessage(array_values($results), array_values($decisions));
    }

    /** A call's id and tool name, length-prefixed. */
    private static function ownerKey(string $id, string $name): string
    {
        return strlen($id).':'.$id.'|'.strlen($name).':'.$name;
    }

    /**
     * A result's call, as an unambiguous key: its id and tool name, each
     * length-prefixed, and a digest of its arguments in canonical form.
     */
    private static function callKey(ToolResult $result): string
    {
        return strlen($result->toolCallId).':'.$result->toolCallId
            .'|'.strlen($result->toolName).':'.$result->toolName
            .'|'.hash('sha256', (string) json_encode(self::canonical($result->args), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** `$value` with every string-keyed array's keys sorted, recursively. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
