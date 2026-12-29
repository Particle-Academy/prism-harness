<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Models\Thread;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/ResultsByName.php';

// Two steps have a call with the same id and tool, and the application's
// result for that id lies behind the later one, or behind one more step. The
// result is shown only with the one call it is for. Otherwise each call keeps
// the text it has, except a later call that was replaced: it reads that it may
// have run, because the application stored a result under its id and tool that
// is shown with neither call. The rows are stored as an earlier version left
// them.

const LATE_NOT_RUN = 'Tool call was not run because a later step replaced it';

/** A conversation on `$provider` whose next reply is a text. */
function lateSetUp(object $test, string $provider): void
{
    if ($provider === 'openai') {
        paySetUp($test);
        $test->names = [];
    } else {
        byNameSetUp($test, $provider);
    }
    payStore('user', ['content' => 'go']);
}

function lateResult(string $id, string $tool, array $arguments, string $text): array
{
    return MessageMapper::toArray(new ToolResultMessage([new ToolResult($id, $tool, $arguments, $text, $id)]));
}

/** A step with one call, and what became of the call. */
function lateStep(string $id, string $tool, array $arguments, string $state): void
{
    $approval = 'apr_'.DB::table('harness_thread_messages')->count();
    $asked = $state === 'nobody was asked' ? [] : [new ToolApprovalRequest($approval, $id, ToolApprovalRequest::ARGUMENTS_AS_SENT)];
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall($id, $tool, $arguments, $id)], [Thread::HOST_ROW => true], $asked)));
    $step = ['harness_answers_step' => ['position' => (int) DB::table('harness_thread_messages')->max('position')]];
    if (in_array($state, ['approved', 'ran', 'ran, and its row names the step', 'started'], true)) {
        payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $approval, 'approved' => true, 'reason' => null]]]);
    }
    match ($state) {
        'nobody was asked', 'waits', 'approved' => null,
        // As 0.26.9 stored it: the row does not name its step.
        'ran' => payStore('tool_result', lateResult($id, $tool, $arguments, 'PAID '.implode('', $arguments)), 'run-earlier'),
        'ran, and its row names the step' => payStore('tool_result', [...lateResult($id, $tool, $arguments, 'PAID '.implode('', $arguments)), ...$step], 'run-earlier'),
        'started' => payStore('tool_result', Thread::startedPayload($id, $tool, $approval, $step['harness_answers_step']['position']), 'run-earlier'),
        'replaced' => payStore('tool_result', [...lateResult($id, $tool, $arguments, LATE_NOT_RUN), 'harness_replaced' => ['approval_ids' => [$approval]], 'harness_new_outcomes' => true, ...$step], 'run-earlier'),
        'refused' => payStore('tool_result', [...MessageMapper::toArray(new ToolResultMessage([new ToolResult($id, $tool, $arguments, 'Not today.', $id)], [new ToolApprovalResponse($approval, false, 'Not today.')])), ...$step], 'run-earlier'),
    };
}

/** @return list<array{0: string, 1: list<string>}> each call in the last request but that of the further step: its arguments, and the texts sent behind it */
function lateRead(object $test): array
{
    $calls = [];
    $call = function (string $tool, mixed $arguments) use (&$calls): void {
        $calls[] = [$tool, implode('', (array) $arguments), []];
    };
    $answer = function (string $text) use (&$calls): void {
        $calls[array_key_last($calls)][2][] = match (true) {
            str_contains($text, 'it may have run') => 'may have run',
            $text === LATE_NOT_RUN => 'not run',
            default => $text,
        };
    };
    $body = end($test->requests);
    foreach ($body['input'] ?? $body['contents'] ?? [] as $item) {
        match ($item['type'] ?? null) {
            'function_call' => $call($item['name'], json_decode((string) $item['arguments'], true)),
            'function_call_output' => $answer((string) $item['output']),
            default => null,
        };
        foreach ($item['parts'] ?? [] as $part) {
            if (isset($part['functionCall'])) {
                $call($part['functionCall']['name'], $part['functionCall']['args'] ?? []);
            } elseif (isset($part['functionResponse'])) {
                $text = $part['functionResponse']['response']['content'] ?? '';
                $answer((string) (json_decode((string) $text) ?? $text));
            }
        }
    }

    return array_values(array_map(static fn (array $one): array => [$one[1], $one[2]], array_filter($calls, static fn (array $one): bool => $one[1] !== 'EVE')));
}

/** The steps before the result, in order: 'the result', a further step, or [arguments, state]. */
function lateStory(array $story, array $result, string $tool = 'pay'): void
{
    foreach ($story as $part) {
        if ($part === 'the result') {
            payStore('tool_result', lateResult('c1', $tool, $result, 'FROM THE APP'));
        } elseif ($part === 'a further step') {
            lateStep('c9', 'look', ['of' => 'EVE'], 'nobody was asked');
            payStore('tool_result', lateResult('c9', 'look', ['of' => 'EVE'], 'LOOKED'));
        } else {
            lateStep('c1', $tool, $part[0], $part[1]);
        }
    }
}

it('sends a late result only with the one call it is for', function (string $provider, array $story, array $result, array $wanted, string $tool = 'pay'): void {
    lateSetUp($this, $provider);
    lateStory($story, $result, $tool);

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);
        $read = lateRead($this);
        if ($provider === 'openai' && count($wanted) === 2 && count($read) === 1) {
            // Where results pair by id, the later step is no longer sent.
            $read[1] = $wanted[1];
        }

        expect($read)->toBe($wanted)
            ->and($this->paid)->toBe([]);
    }
})->with(function (): array {
    [$alice, $bob, $carol] = [['to' => 'ALICE'], ['to' => 'BOB'], ['to' => 'CAROL']];
    $further = ['a further step', 'the result'];

    return [
        // Behind a further step.
        'openai, both calls have its arguments' => ['openai', [[$alice, 'replaced'], [$alice, 'ran'], ...$further], $alice, [['ALICE', ['not run']], ['ALICE', ['PAID ALICE']]]],
        'openai, the later call has its arguments' => ['openai', [[$alice, 'replaced'], [$bob, 'ran'], ...$further], $bob, [['ALICE', ['not run']], ['BOB', ['PAID BOB']]]],
        'gemini, both calls have its arguments' => ['gemini', [[$alice, 'replaced'], [$alice, 'ran'], ...$further], $alice, [['ALICE', ['not run']], ['ALICE', ['PAID ALICE']]]],
        'gemini, the later call has its arguments' => ['gemini', [[$alice, 'replaced'], [$bob, 'ran'], ...$further], $bob, [['ALICE', ['not run']], ['BOB', ['PAID BOB']]]],
        'gemini, the earlier call has its arguments' => ['gemini', [[$alice, 'replaced'], [$bob, 'ran'], ...$further], $alice, [['ALICE', ['not run']], ['BOB', ['PAID BOB']]]],
        'openai, no call has its arguments' => ['openai', [[$alice, 'replaced'], [$bob, 'ran'], ...$further], $carol, [['ALICE', ['not run']], ['BOB', ['PAID BOB']]]],
        'openai, it has no arguments' => ['openai', [[$alice, 'replaced'], [$bob, 'ran'], ...$further], [], [['ALICE', ['not run']], ['BOB', ['PAID BOB']]]],
        // The release notes: "A result that is sent with neither call stays in
        // the thread." With it there, the harness does not say that the later
        // call was not run.
        'gemini, both have its arguments and the later one was replaced' => ['gemini', [[$alice, 'replaced'], [$alice, 'replaced'], ...$further], $alice, [['ALICE', ['not run']], ['ALICE', ['may have run']]]],
        'gemini, the earlier one has its arguments and the later one was replaced' => ['gemini', [[$alice, 'replaced'], [$bob, 'replaced'], ...$further], $alice, [['ALICE', ['not run']], ['BOB', ['may have run']]]],
        'gemini, both have its arguments and the later one started' => ['gemini', [[$alice, 'replaced'], [$alice, 'started'], ...$further], $alice, [['ALICE', ['not run']], ['ALICE', ['may have run']]]],
        'openai, the only call ran' => ['openai', [[$alice, 'ran'], ...$further], $alice, [['ALICE', ['PAID ALICE']]]],
        'gemini, the only call ran' => ['gemini', [[$alice, 'ran'], ...$further], $alice, [['ALICE', ['PAID ALICE']]]],
        // Shown with the call it is for.
        'openai, an id used once' => ['openai', [[$alice, 'started'], ...$further], $alice, [['ALICE', ['FROM THE APP']]]],
        'gemini, an id used once' => ['gemini', [[$alice, 'started'], ...$further], $alice, [['ALICE', ['FROM THE APP']]]],
        'gemini, an id used once by a tool without parameters' => ['gemini', [[[], 'nobody was asked'], ...$further], [], [['', ['FROM THE APP']]], 'look'],
        'openai, the earlier call alone has its arguments' => ['openai', [[$alice, 'started'], [$bob, 'ran'], ...$further], $alice, [['ALICE', ['FROM THE APP']], ['BOB', ['PAID BOB']]]],
        'gemini, the later call alone has its arguments and it started' => ['gemini', [[$alice, 'replaced'], [$bob, 'started'], ...$further], $bob, [['ALICE', ['not run']], ['BOB', ['FROM THE APP']]]],
        // As before.
        'gemini, stored before the later step' => ['gemini', [[$alice, 'started'], 'the result', [$bob, 'ran, and its row names the step'], 'a further step'], $alice, [['ALICE', ['FROM THE APP']], ['BOB', ['PAID BOB']]]],
        'gemini, directly behind the later step' => ['gemini', [[$alice, 'replaced'], [$bob, 'approved'], 'the result'], $alice, [['ALICE', ['not run']], ['BOB', ['FROM THE APP']]]],
        'openai, the earlier call was refused' => ['openai', [[$alice, 'refused'], [$bob, 'ran'], ...$further], $alice, [['ALICE', ['Not today.']], ['BOB', ['PAID BOB']]]],
    ];
});

it('reads a result under the id of a waiting call by the tool it names', function (array $names, array $paid, string $told): void {
    lateSetUp($this, 'gemini');
    lateStep('c1', 'look', ['of' => 'ALICE'], 'ran');
    $approval = 'apr_'.DB::table('harness_thread_messages')->count();
    lateStep('c1', 'pay', ['to' => 'BOB'], 'waits');
    $entry = ['tool_call_id' => 'c1', 'args' => ['of' => 'ALICE'], 'result' => 'FROM THE APP', ...$names];
    payStore('tool_result', ['tool_results' => [$entry], 'tool_approval_responses' => []]);

    payAnswer('decide()', [[$approval, true]]);
    paySession()->send('next');
    $read = lateRead($this);

    expect($this->paid)->toBe($paid)
        ->and(end($read))->toBe(['BOB', [$told]]);
})->with([
    'the tool of an earlier call that has a result' => [['tool_name' => 'look'], ['BOB'], 'PAID BOB'],
    'no tool' => [[], [], 'may have run'],
]);

/** @return list<array{0: string, 1: string}> every stored result of pay: who is paid by its arguments, and its text */
function lateStored(): array
{
    $results = [];
    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] ?? [] as $result) {
            $results[] = [implode('', $result['args'] ?? []), $result['result']];
        }
    }

    return $results;
}

it('does not start an approved call again whose own result carries the arguments of an earlier call, where results pair by name', function (): void {
    lateSetUp($this, 'gemini');
    lateStep('c1', 'pay', ['to' => 'ALICE'], 'replaced');
    $approval = 'apr_'.DB::table('harness_thread_messages')->count();
    lateStep('c1', 'pay', ['to' => 'BOB'], 'waits');
    payAnswer('decide()', [[$approval, true]]);
    expect($this->paid)->toBe(['BOB']);

    foreach (DB::table('harness_thread_messages')->where('type', 'tool_result')->get() as $row) {
        $payload = json_decode((string) $row->payload, true);
        foreach ($payload['tool_results'] ?? [] as $i => $result) {
            if ($result['result'] === 'PAID BOB') {
                $payload['tool_results'][$i]['args'] = ['to' => 'ALICE'];
                DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
            }
        }
    }
    expect(lateStored())->toContain(['ALICE', 'PAID BOB']);

    for ($i = 0; $i < 3; $i++) {
        paySession()->send('');
        payAnswer('decide()', [[$approval, true]]);
    }

    expect($this->paid)->toBe(['BOB'])
        ->and(lateStored())->toBe([['ALICE', LATE_NOT_RUN], ['ALICE', 'PAID BOB']]);
});

it('starts no call behind which a result with the arguments of an earlier call with its id and tool was stored', function (string $provider): void {
    lateSetUp($this, $provider);
    $earlier = 'apr_'.DB::table('harness_thread_messages')->count();
    lateStep('c1', 'pay', ['to' => 'ALICE'], 'replaced');
    $approval = 'apr_'.DB::table('harness_thread_messages')->count();
    lateStep('c1', 'pay', ['to' => 'BOB'], 'waits');
    payStore('tool_result', lateResult('c1', 'pay', ['to' => 'ALICE'], 'FROM THE APP'));

    for ($i = 0; $i < 3; $i++) {
        paySession()->send('');
        payAnswer('decide()', [[$approval, true]]);
    }

    expect($this->paid)->toBe([])
        ->and(lateStored())->toBe([['ALICE', LATE_NOT_RUN], ['ALICE', 'FROM THE APP']])
        ->and(paySession()->approvalStatus($earlier))->toBe('superseded');
})->with(['openai', 'gemini']);
