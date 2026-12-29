<?php

declare(strict_types=1);

use Prism\Harness\Models\Thread;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\ToolResultRuns;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

/**
 * The cross-language thread-rows corpus from `prism-parity`.
 *
 * It proves the corpus has not drifted from the rows Thread::record() stores
 * and Thread::messages() replays. Without it, both ports would match a
 * snapshot of a shape this package had since changed, and a thread written in
 * one language would read differently in another.
 *
 * Some rows of the corpus describe how another version reads stored rows.
 * They are not run here: THREAD_ROWS_NOT_RUN names each with its reason, and
 * the tests below fail when a row is neither run nor named.
 */
const THREAD_ROWS_PLACED = 'places stored rows for the replay by rules this package does not use: it reads each result by the step it names';
const THREAD_ROWS_READER = 'asks a reader of stored rows this package does not have: it reads approvals and outcomes per question, in the session';

const THREAD_ROWS_NOT_RUN = [
    'thr-0009' => 'expects the first of two results and the decision that stood then; this package keeps the later result and the denial, pinned below',
    'thr-0014' => 'expects a mark on the row that ends the calls of a subagent; this package stores their fixed results without it',
    'thr-0015' => THREAD_ROWS_READER,
    'thr-0018' => THREAD_ROWS_PLACED,
    'thr-0019' => THREAD_ROWS_PLACED,
    'thr-0020' => THREAD_ROWS_PLACED,
    'thr-0021' => THREAD_ROWS_PLACED,
    'thr-0023' => 'expects a digest of the call on each stored question; this package stores the format of its arguments',
    'thr-0024' => THREAD_ROWS_PLACED,
    'thr-0025' => 'builds an answer row of its own from stored rows; this package stores the results of a resolution as they are',
    'thr-0026' => THREAD_ROWS_READER,
    'thr-0027' => THREAD_ROWS_READER,
    'thr-0028' => THREAD_ROWS_PLACED,
    'thr-0030' => THREAD_ROWS_PLACED,
    'thr-0031' => THREAD_ROWS_PLACED,
    'thr-0032' => THREAD_ROWS_PLACED,
    'thr-0033' => THREAD_ROWS_PLACED,
    'thr-0034' => THREAD_ROWS_READER,
    'thr-0035' => THREAD_ROWS_READER,
    'thr-0036' => THREAD_ROWS_PLACED,
    'thr-0037' => THREAD_ROWS_PLACED,
    'thr-0038' => THREAD_ROWS_PLACED,
    'thr-0039' => THREAD_ROWS_PLACED,
    'thr-0040' => THREAD_ROWS_PLACED,
    'thr-0041' => THREAD_ROWS_PLACED,
    'thr-0042' => THREAD_ROWS_PLACED,
    'thr-0043' => THREAD_ROWS_PLACED,
    'thr-0044' => THREAD_ROWS_PLACED,
    'thr-0045' => THREAD_ROWS_PLACED,
    'thr-0046' => THREAD_ROWS_PLACED,
    'thr-0047' => THREAD_ROWS_PLACED,
    'thr-0048' => THREAD_ROWS_PLACED,
    'thr-0049' => THREAD_ROWS_PLACED,
    'thr-0050' => THREAD_ROWS_PLACED,
    'thr-0051' => THREAD_ROWS_PLACED,
    'thr-0052' => THREAD_ROWS_PLACED,
    'thr-0053' => THREAD_ROWS_PLACED,
    'thr-0054' => THREAD_ROWS_PLACED,
    'thr-0055' => THREAD_ROWS_PLACED,
    'thr-0056' => THREAD_ROWS_PLACED,
    'thr-0065' => THREAD_ROWS_PLACED,
];

function threadRowsCorpus(): array
{
    return json_decode(
        (string) file_get_contents(__DIR__.'/../Fixtures/harness-thread-rows.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
}

/** @return array<string, mixed> */
function corpusRow(Message $message): array
{
    return ['type' => MessageMapper::typeOf($message), ...MessageMapper::toArray($message)];
}

/**
 * Whether corpusRows() can produce the row: a write or a fold, and none of the
 * shapes another version reads or stores.
 *
 * @param  array<string, mixed>  $case
 */
function corpusCanRun(array $case): bool
{
    if (isset($case['fold'])) {
        return ! isset($case['read']) && ! isset($case['place']);
    }

    return in_array($case['input']['write'] ?? null, ['assistant', 'tool_result', 'model_call', 'started'], true)
        && ($case['input']['bind'] ?? false) !== true;
}

/**
 * @param  array<string, mixed>  $case
 * @return list<array<string, mixed>>
 */
function corpusRows(array $case): array
{
    if (isset($case['fold'])) {
        $messages = array_map(function (array $stored): Message {
            $type = $stored['type'];
            unset($stored['type']);

            return MessageMapper::fromArray($type, $stored);
        }, $case['fold']);

        return array_map(corpusRow(...), iterator_to_array(ToolResultRuns::fold($messages), false));
    }

    $input = $case['input'];
    if ($input['write'] === 'model_call') {
        // A model's call with its raw arguments, as the provider sent them:
        // the row it is stored as, then core's own decision, whether it runs
        // and the object its handler gets.
        $call = new ToolCall($input['id'], $input['tool'], $input['arguments'], $input['result_id']);
        $step = new AssistantMessage('', [$call], ['output_items' => [[
            'id' => $input['id'], 'type' => 'function_call', 'status' => 'completed',
            'arguments' => $input['arguments'], 'call_id' => $input['result_id'], 'name' => $input['tool'],
        ]]]);
        $runs = ! $call->hasMalformedArguments();

        return [corpusRow($step), ['runs' => $runs, 'runs_with' => $runs ? $call->argumentsAsObject() : null]];
    }
    if ($input['write'] === 'started') {
        // The row stored before an approved call runs.
        return [['type' => MessageMapper::TYPE_TOOL_RESULT, ...Thread::startedPayload($input['tool_call_id'], $input['tool_name'], $input['approval_id'], $input['position'])]];
    }

    return [corpusRow(match ($input['write']) {
        'assistant' => new AssistantMessage(
            $input['content'],
            array_map(fn (array $call): ToolCall => new ToolCall(
                $call['id'],
                $call['name'],
                $call['arguments'],
                $call['result_id'] ?? null,
                $call['reasoning_id'] ?? null,
                $call['reasoning_summary'] ?? null,
            ), $input['tool_calls']),
            $input['additional_content'],
            array_map(fn (array $request): ToolApprovalRequest => new ToolApprovalRequest($request['approval_id'], $request['tool_call_id']), $input['approval_requests']),
        ),
        'tool_result' => new ToolResultMessage(
            array_map(fn (array $result): ToolResult => new ToolResult(
                $result['tool_call_id'],
                $result['tool_name'],
                $result['args'],
                $result['result'],
                $result['tool_call_result_id'] ?? null,
            ), $input['results']),
            array_map(fn (array $decision): ToolApprovalResponse => new ToolApprovalResponse($decision['approval_id'], $decision['approved'], $decision['reason']), $input['decisions']),
        ),
    })];
}

it('is the whole suite, not a subset someone trimmed to green', function (): void {
    expect(threadRowsCorpus()['cases'])->toHaveCount(69);
});

it('runs every row of the corpus or names it as not run', function (): void {
    $cases = array_column(threadRowsCorpus()['cases'], null, 'id');
    $named = array_keys(THREAD_ROWS_NOT_RUN);
    $run = array_keys(array_diff_key($cases, THREAD_ROWS_NOT_RUN));

    // A named row that is gone, and a row that is neither run nor named.
    expect(array_values(array_diff($named, array_keys($cases))))->toBe([])
        ->and(array_values(array_filter($run, fn (string $id): bool => ! corpusCanRun($cases[$id]))))->toBe([])
        // A row that could be run is named only for a rule this package decided otherwise.
        ->and(array_values(array_filter($named, fn (string $id): bool => corpusCanRun($cases[$id]))))->toBe(['thr-0009'])
        ->and(array_filter(THREAD_ROWS_NOT_RUN, fn (string $reason): bool => trim($reason) === ''))->toBe([])
        ->and($named)->toHaveCount(41)
        ->and($run)->toHaveCount(28);
});

it('stores and replays every row it runs as the corpus records for the reference', function (array $case): void {
    expect(json_encode(corpusRows($case), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
        ->toBe($case['rows']['php']);
})->with(fn (): array => array_map(fn (array $case): array => [$case],
    array_values(array_filter(threadRowsCorpus()['cases'], fn (array $case): bool => ! isset(THREAD_ROWS_NOT_RUN[$case['id']])))));

it('folds thr-0009 as decided: the later result replaces, the denial stands', function (): void {
    $case = array_values(array_filter(threadRowsCorpus()['cases'], fn (array $case): bool => $case['id'] === 'thr-0009'))[0];
    $expected = json_decode($case['rows']['php'], false, 512, JSON_THROW_ON_ERROR);
    // The corpus row with only its result and its decision set to the rule here.
    $expected[1]->tool_results[0]->result = 'second';
    $expected[1]->tool_approval_responses = [(object) ['approval_id' => 'apr_1', 'approved' => false, 'reason' => 'no']];
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    expect(json_encode(corpusRows($case), $flags))->toBe(json_encode($expected, $flags));
});

it('agrees with both ports on every row but the two it names', function (): void {
    // This package keeps the results of a step together, and replays a late decision as it is stored.
    $differ = ['thr-0017', 'thr-0029'];
    foreach (threadRowsCorpus()['cases'] as $case) {
        $php = $case['rows']['php'];
        expect([$case['rows']['ts'] === $php, $case['rows']['py'] === $php, $case['agrees']])
            ->toBe(array_fill(0, 3, ! in_array($case['id'], $differ, true)), $case['id']);
    }
});
