<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\StepRows;
use Prism\Harness\Support\ToolResultRuns;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Support\G360;

/**
 * The cross-language thread-rows corpus from `prism-parity`.
 *
 * This package is the REFERENCE, so this file proves the corpus has not drifted
 * from the rows Thread::record() stores and Thread::messages() replays. Without
 * it, both ports would match a snapshot of a shape this package had since
 * changed, and a thread written in one language would read differently in
 * another.
 */
/**
 * The corpus as vendored, byte for byte: prism-parity fbbc168,
 * suites/harness-thread-rows/cases.json.
 */
const THREAD_ROWS_SHA256 = '47c14566f4a6026da6954042e1ed17fcef8b7adac1d5e2d5d6a49a1c0dd9e92b';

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
 * @param  list<array<string, mixed>>  $calls
 * @return list<ToolCall>
 */
function corpusToolCalls(array $calls): array
{
    return array_map(fn (array $call): ToolCall => new ToolCall(
        $call['id'],
        $call['name'],
        $call['arguments'],
        $call['result_id'] ?? null,
        $call['reasoning_id'] ?? null,
        $call['reasoning_summary'] ?? null,
    ), $calls);
}

/**
 * Rows AS STORED (0.5.1): each with its `type`, `harness: true` on a row the
 * harness wrote; a `run_id` on a corpus row is carried and read as nothing
 * (0.6.0: a run id is never a trust signal). Positions are 1-based.
 *
 * @param  list<array<string, mixed>>  $stored
 * @return list<array{position: int, type: string, run_id: ?string, harness: bool, payload: array<string, mixed>}>
 */
function corpusStoredRows(array $stored): array
{
    $rows = [];
    foreach ($stored as $index => $row) {
        $type = $row['type'];
        $harness = ($row['harness'] ?? false) === true;
        $runId = is_string($row['run_id'] ?? null) ? $row['run_id'] : null;
        unset($row['type'], $row['harness'], $row['run_id']);
        $rows[] = ['position' => $index + 1, 'type' => $type, 'run_id' => $runId, 'harness' => $harness, 'payload' => $row];
    }

    return $rows;
}

/**
 * @param  array<string, mixed>  $case
 * @return list<array<string, mixed>>
 */
function corpusRows(array $case): array
{
    if (($case['read'] ?? null) === 'call_outcomes') {
        // Whether each call of the step at `step` has an outcome (0.6.0,
        // G-387 round 16): the reader rule, one boolean per call.
        return Thread::callOutcomesIn(corpusStoredRows($case['stored']), $case['step']);
    }
    if (($case['read'] ?? null) === 'approval_reads') {
        // What each approval reads (0.6.0): pending, and the decision that stands.
        return Thread::approvalReadsIn(corpusStoredRows($case['stored']), $case['approvals']);
    }
    if (($case['read'] ?? null) === 'approval_states') {
        // How each approval READS over rows as stored (0.4.0, G-387 round
        // 13): whether a runner start ended its call, by the harness's mark.
        return array_map(fn (string $id): array => ['approval_id' => $id, 'ended_by_start' => Thread::endedByStartIn($case['stored'], $id)],
            $case['approvals']);
    }
    if (isset($case['in_run'])) {
        return corpusInRun($case['in_run']);
    }
    if (isset($case['place'])) {
        // Rows as stored (0.5.1, G-387 round 15): placed as the replay
        // places them, then folded.
        // As the request sends them (0.10.0): every call under its wire id.
        return array_map(corpusRow(...), Thread::requestView(corpusStoredRows($case['place'])));
    }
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
        // A model's call with its raw arguments, as the provider sent them
        // (0.9.0, G-472): the row it is stored as, then core's own decision,
        // whether it runs and the object its handler gets.
        $call = new ToolCall($input['id'], $input['tool'], $input['arguments'], $input['result_id']);
        $step = new AssistantMessage('', [$call], ['output_items' => [[
            'id' => $input['id'], 'type' => 'function_call', 'status' => 'completed',
            'arguments' => $input['arguments'], 'call_id' => $input['result_id'], 'name' => $input['tool'],
        ]]]);
        $runs = ! $call->hasMalformedArguments();

        return [corpusRow($step), ['runs' => $runs, 'runs_with' => $runs ? $call->argumentsAsObject() : null]];
    }
    if ($input['write'] === 'ended_by_start') {
        // The row a runner start records when it ends the calls a child was
        // parked on (G-387): which calls, with what result, and the mark
        // naming their approvals, all decided by the harness itself.
        $step = new AssistantMessage('', corpusToolCalls($input['tool_calls']), [],
            array_map(fn (array $request): ToolApprovalRequest => new ToolApprovalRequest($request['approval_id'], $request['tool_call_id']), $input['approval_requests']));
        $ended = AgentRuntime::endedCallsOf([$step]);
        expect($ended)->not->toBeNull();

        return [['type' => MessageMapper::typeOf($ended['message']), ...Thread::rowPayload($ended['message'], endedApprovals: $ended['approvals'])]];
    }
    if ($input['write'] === 'answer') {
        // The row the runtime stores when it answers the step at `position`
        // (0.6.0, G-387 round 16): only the new results, the mark last.
        $payload = Thread::answerPayload(corpusStoredRows($input['stored']), $input['position'], new ToolResultMessage(
            array_map(fn (array $result): ToolResult => new ToolResult($result['tool_call_id'], $result['tool_name'], $result['args'],
                $result['result'], $result['tool_call_result_id'] ?? null), $input['results']),
            array_map(fn (array $decision): ToolApprovalResponse => new ToolApprovalResponse($decision['approval_id'], $decision['approved'], $decision['reason']), $input['decisions']),
        ));

        return $payload === null ? [] : [['type' => MessageMapper::TYPE_TOOL_RESULT, ...$payload]];
    }
    if ($input['write'] === 'started') {
        // The write-ahead started row (0.5.1, G-387 round 15).
        return [['type' => MessageMapper::TYPE_TOOL_RESULT, ...Thread::startedPayload($input['tool_call_id'], $input['tool_name'], $input['approval_id'], $input['position'])]];
    }
    if (($input['bind'] ?? false) === true) {
        // An assistant step as stored, each request bound to its call (0.5.1).
        $message = new AssistantMessage($input['content'], corpusToolCalls($input['tool_calls']), $input['additional_content'],
            array_map(fn (array $request): ToolApprovalRequest => new ToolApprovalRequest($request['approval_id'], $request['tool_call_id']), $input['approval_requests']));

        return [['type' => MessageMapper::TYPE_ASSISTANT, ...StepRows::withBoundRequests(MessageMapper::toArray($message))]];
    }

    return [corpusRow(match ($input['write']) {
        'assistant' => new AssistantMessage(
            $input['content'],
            corpusToolCalls($input['tool_calls']),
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

/**
 * A run driven through the public session API (0.10.0): its prompt, the
 * model's steps, each tool returning the result the case names for its city.
 * `observe: stored_ids` records the call ids of the stored assistant rows and
 * the tool_call_id of each stored approval request, in stored order (the
 * real OpenAI handler on faked HTTP, so a gated call parks as it does in
 * production); otherwise the output is the run's `request`-th model request,
 * its messages as rows (Prism's fake, which records each request).
 *
 * @param  array<string, mixed>  $run
 * @return array<array-key, mixed>
 */
function corpusInRun(array $run): array
{
    $names = [];
    foreach ($run['model_steps'] as $step) {
        foreach ($step['tool_calls'] as $call) {
            $names[$call['name']] = true;
        }
    }
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', array_keys($names));
    config()->set('prism-harness.agent.modes.chat.requires_approval', $run['approval_required'] ?? []);
    config()->set('prism-harness.agent.modes.chat.skills', []);
    foreach ([ToolRegistry::class, AgentRuntime::class, PrismHarness::class, SubagentRunner::class] as $bound) {
        app()->forgetInstance($bound);
    }
    $results = $run['tool_results'];
    foreach (array_keys($names) as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('The '.$name.' tool.')->withStringParameter('city', 'City')
            ->using(static fn (string $city): string => $results[$city] ?? $name.' '.$city));
    }

    if (($run['observe'] ?? 'request') === 'stored_ids') {
        G360::reset();
        foreach ($run['model_steps'] as $step) {
            G360::raw(array_map(static fn (array $call): array => [
                'id' => $call['id'], 'type' => 'function_call', 'status' => 'completed',
                'arguments' => json_encode($call['arguments'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'call_id' => $call['result_id'] ?? $call['id'], 'name' => $call['name'],
            ], $step['tool_calls']));
        }
        G360::text('Done.');
        G360::session()->send($run['prompt']);
        $callIds = [];
        $approvalIds = [];
        foreach (DB::table('harness_thread_messages')->orderBy('position')->get() as $row) {
            $payload = json_decode((string) $row->payload, true);
            if ($row->type !== MessageMapper::TYPE_ASSISTANT) {
                continue;
            }
            foreach ($payload['tool_calls'] ?? [] as $call) {
                $callIds[] = $call['id'];
            }
            foreach ($payload['tool_approval_requests'] ?? [] as $request) {
                $approvalIds[] = $request['tool_call_id'];
            }
        }

        return ['call_ids' => $callIds, 'approval_tool_call_ids' => $approvalIds];
    }

    $responses = [];
    foreach ($run['model_steps'] as $step) {
        $calls = corpusToolCalls(array_map(static fn (array $call): array => [...$call, 'reasoning_id' => null, 'reasoning_summary' => null], $step['tool_calls']));
        $responses[] = TextResponseFake::make()->withText('')->withFinishReason(FinishReason::ToolCalls)->withToolCalls($calls)
            ->withToolResults(array_map(static fn (ToolCall $call): ToolResult => new ToolResult($call->id, $call->name, $call->arguments(),
                $results[$call->arguments()['city'] ?? ''] ?? '', $call->resultId), $calls));
    }
    $responses[] = TextResponseFake::make()->withText('Done.')->withFinishReason(FinishReason::Stop);
    $fake = Prism::fake($responses);
    G360::session()->send($run['prompt']);
    $sent = null;
    $fake->assertRequest(function (array $requests) use ($run, &$sent): void {
        $sent = $requests[$run['request'] - 1]->messages();
    });

    return array_map(corpusRow(...), array_values($sent ?? []));
}

it('reads the corpus pinned to the parity commit, byte for byte', function (): void {
    expect(hash_file('sha256', __DIR__.'/../Fixtures/harness-thread-rows.json'))->toBe(THREAD_ROWS_SHA256);
});

it('is the whole suite, not a subset someone trimmed to green', function (): void {
    expect(threadRowsCorpus()['cases'])->toHaveCount(80);
});

/**
 * What the reference produces for a case: its rows, or, when it refuses the
 * case, `{"refused":"<code>"}` (the harness's own refusal code, never its
 * message). A row value is always a JSON array, so the two cannot be confused.
 */
function corpusOutput(array $case): string
{
    try {
        $rows = corpusRows($case);
    } catch (HasErrorCode $refused) {
        $rows = ['refused' => $refused->code()];
    }

    return json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

it('stores and replays every row as the corpus records for the reference', function (array $case): void {
    expect(corpusOutput($case))->toBe($case['rows']['php']);
})->with(fn (): array => array_map(fn (array $case): array => [$case], threadRowsCorpus()['cases']));

it('agrees with both ports on every row', function (): void {
    foreach (threadRowsCorpus()['cases'] as $case) {
        expect([$case['rows']['ts'], $case['rows']['py']])
            ->toBe([$case['rows']['php'], $case['rows']['php']], $case['id'])
            ->and($case['agrees'])->toBeTrue();
    }
});
