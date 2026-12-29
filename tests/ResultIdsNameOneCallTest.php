<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Events\ResultRowIgnored;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// On OpenAI's Responses API a tool result carries two ids: the id of the
// call it answers and the call id the wire pairs it by. A result whose two
// ids name DIFFERENT calls answers no call: a host cannot record one, one
// already stored is not sent and both calls read that they may have run, and it never
// becomes a call's outcome, its content is never copied into a row the
// harness writes, and an approved call is never left unrun behind it.
//
// A step has two calls: x {id x, call id rx} and y {id y, call id ry}; one
// of them is gated. Every assertion reads the request bytes, the tools
// that ran or the stored rows. The expected texts are literals.

const RID_NOT_REPLAYABLE = 'Tool call was not run because its step cannot be replayed: its stored content does not match its calls';
const RID_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['echo', 'free']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['echo']);
    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('echo')->for('Echo.')->withNumberParameter('n', 'N', required: false)
            ->using(function (mixed $n = null) use (&$ran): string {
                $ran[] = 'echo';

                return 'echo-output';
            }),
        (new Tool)->as('free')->for('Free.')->withNumberParameter('n', 'N', required: false)
            ->using(function (mixed $n = null) use (&$ran): string {
                $ran[] = 'free';

                return 'free-output';
            }),
    ]);
    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
    Http::fake(['*' => Http::response(['id' => 'resp_d', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
        'output' => [['id' => 'msg_d', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]], 'usage' => $usage])]);
});

function ridSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/**
 * The step: in 'y gated' x is free and y is gated (apr_y); in 'x gated' x
 * is gated (apr_x) and y is free.
 */
function ridStep(bool $xGated): AssistantMessage
{
    $x = $xGated ? new ToolCall('x', 'echo', ['n' => 1], 'rx') : new ToolCall('x', 'free', [], 'rx');
    $y = $xGated ? new ToolCall('y', 'free', [], 'ry') : new ToolCall('y', 'echo', ['n' => 1], 'ry');

    return new AssistantMessage('', [$x, $y], [], [$xGated ? new ToolApprovalRequest('apr_x', 'x') : new ToolApprovalRequest('apr_y', 'y')]);
}

/** A host result naming call `$id` by name and arguments of x, keyed on the wire by `$resultId`. */
function ridHostRow(bool $xGated, string $id, ?string $resultId, string $content = 'HOST-CONTENT'): ToolResultMessage
{
    return new ToolResultMessage([new ToolResult($id, $xGated ? 'echo' : 'free', $xGated ? ['n' => 1] : [], $content, $resultId)]);
}

function ridSeedStep(bool $xGated): void
{
    ridSession()->thread()->record([new UserMessage('go'), ridStep($xGated)]);
}

/** The host row stored as a release that accepted it stored it. */
function ridInsertStored(ToolResultMessage $row): void
{
    $thread = ridSession()->thread();
    DB::table('harness_thread_messages')->insert([
        'thread_id' => $thread->getKey(),
        'position' => (int) $thread->storedMessages()->max('position') + 1,
        'type' => MessageMapper::TYPE_TOOL_RESULT,
        'payload' => json_encode(MessageMapper::toArray($row), JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function ridMessage(Closure $act): ?string
{
    try {
        $act();
    } catch (Throwable $failure) {
        return $failure->getMessage();
    }

    return null;
}

function ridCode(Closure $act): ?string
{
    try {
        $act();
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

/** @return list<array{position: int, payload: string}> */
function ridRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get(['position', 'payload'])
        ->map(fn ($row): array => ['position' => (int) $row->position, 'payload' => (string) $row->payload])->all();
}

/** @return list<list<array{string, ?string, mixed}>> each request's function calls and outputs, in order */
function ridWire(int $from = 0): array
{
    $requests = [];
    foreach (array_slice(Http::recorded(fn (Request $request): bool => true)->all(), $from) as [$request]) {
        $items = [];
        foreach ($request->data()['input'] ?? [] as $item) {
            if (in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true)) {
                $items[] = [$item['type'], $item['call_id'] ?? null, $item['output'] ?? null];
            }
        }
        $requests[] = $items;
    }

    return $requests;
}

function ridSentCount(): int
{
    return count(Http::recorded(fn (Request $request): bool => true));
}

/** @return list<array<string, mixed>> every tool result entry stored after position `$after`, with its row's position */
function ridEntriesAfter(int $after): array
{
    $entries = [];
    foreach (ridRows() as $row) {
        if ($row['position'] <= $after) {
            continue;
        }
        $payload = json_decode($row['payload'], true);
        foreach (is_array($payload['tool_results'] ?? null) ? $payload['tool_results'] : [] as $entry) {
            $entries[] = ['position' => $row['position'], ...$entry];
        }
    }

    return $entries;
}

dataset('rid gated', ['y gated' => [false], 'x gated' => [true]]);

it('refuses a host result whose two ids name different calls, writing nothing; the gated call then runs once when approved', function (bool $xGated): void {
    ridSeedStep($xGated);
    $before = ridRows();

    expect(ridCode(fn () => ridSession()->thread()->record([ridHostRow($xGated, 'x', 'ry')])))->toBe('unresolved_tool_result')
        ->and(ridRows())->toBe($before);

    ridSession()->decide([new ToolApprovalResponse($xGated ? 'apr_x' : 'apr_y', true)]);

    $outputs = [];
    foreach (ridWire() as $request) {
        foreach ($request as [$type, $callId, $output]) {
            if ($type === 'function_call_output') {
                $outputs[] = [$callId, $output];
            }
        }
    }
    expect($this->ran)->toBe(['echo'])
        ->and(json_encode(ridRows()))->not->toContain('HOST-CONTENT')
        ->and(array_values(array_filter($outputs, fn (array $o): bool => $o[1] === 'echo-output')))->toBe([[$xGated ? 'rx' : 'ry', 'echo-output']]);
})->with('rid gated');

it('sends no stored result whose two ids name different calls, runs neither call and says of each that it may have run', function (bool $xGated): void {
    ridSeedStep($xGated);
    ridInsertStored(ridHostRow($xGated, 'x', 'ry'));
    $stored = ridRows();

    ridCode(fn () => ridSession()->decide([new ToolApprovalResponse($xGated ? 'apr_x' : 'apr_y', true)]));
    ridSession()->send('after');
    $requests = ridWire();
    $outputs = array_values(array_filter(end($requests), fn (array $item): bool => $item[0] === 'function_call_output'));

    expect($this->ran)->toBe([])
        ->and($outputs)->toHaveCount(2)
        ->and(array_column($outputs, 2, 1))->toEqual(['rx' => 'Tool call was interrupted, it may have run', 'ry' => 'Tool call was interrupted, it may have run'])
        ->and(json_encode($requests))->not->toContain('HOST-CONTENT')
        ->and(array_slice(ridRows(), 0, count($stored)))->toBe($stored);
})->with('rid gated');

it('never sends a stored result without the call id of its call; recovery ends the gated call as not run, the ungated one as possibly run, and keeps the approval as it was given', function (bool $xGated, ?string $resultId): void {
    ridSeedStep($xGated);
    ridInsertStored(ridHostRow($xGated, 'x', $resultId));
    $approval = $xGated ? 'apr_x' : 'apr_y';
    $stored = ridRows();

    $code = ridCode(fn () => ridSession()->decide([new ToolApprovalResponse($approval, true)]));
    $refusedRequests = ridWire(0);
    $marked = app(PrismHarness::class)->recoverRepeatedIdSteps(ridSession()->thread());
    $afterRecovery = ridRows();
    $sent = ridSentCount();
    ridSession()->send('after');
    $again = ridCode(fn () => ridSession()->decide([new ToolApprovalResponse($approval, true)]));
    $againDetail = ridMessage(fn () => ridSession()->decide([new ToolApprovalResponse($approval, true)]));

    $recoveryRows = array_values(array_filter($afterRecovery, fn (array $row): bool => isset(json_decode($row['payload'], true)['unreplayable'])));
    $recovery = json_decode($recoveryRows[0]['payload'] ?? '[]', true);
    $ended = [];
    foreach ($recovery['tool_results'] ?? [] as $entry) {
        $ended[$entry['tool_call_id']] = [$entry['result'], $entry['code'] ?? null];
    }
    ksort($ended);
    $sentAfter = json_encode(ridWire($sent));

    expect($code)->toBe('unreplayable_stored_content')
        ->and($refusedRequests)->toBe([])
        ->and($this->ran)->toBe([])
        ->and(array_column($marked, 'position'))->toBe([2])
        ->and(count($recoveryRows))->toBe(1)
        ->and($recovery['unreplayable']['reason'] ?? null)->toBe('stored_content_mismatch')
        // The gated call never started; the ungated one is run by the loop
        // without a started record, so it may have run.
        ->and($ended)->toBe($xGated
            ? ['x' => [RID_NOT_REPLAYABLE, 'recovered_unreplayable'], 'y' => [RID_MAY_HAVE_RUN, 'prior_run_unconfirmed']]
            : ['x' => [RID_MAY_HAVE_RUN, 'prior_run_unconfirmed'], 'y' => [RID_NOT_REPLAYABLE, 'recovered_unreplayable']])
        // docs/recovering-threads.md: an answer a person has given stays as it was given. No denial is recorded over it.
        ->and($recovery['tool_approval_responses'] ?? null)->toBe([])
        // Every row stored before the recovery is unchanged, byte for byte.
        ->and(array_slice($afterRecovery, 0, count($stored)))->toBe($stored)
        ->and($sentAfter)->not->toContain('"rx"')->and($sentAfter)->not->toContain('"ry"')
        ->and(json_encode(ridEntriesAfter(3)))->not->toContain('HOST-CONTENT')
        ->and($again)->toBe('approval_not_pending')
        // README: "A decision can come too late: its call has started or has a result, or the conversation went
        // on without it. `ApprovalNotPending` is then thrown", and no approval of that list is recorded.
        ->and($againDetail)->toContain('no decision was recorded')
        ->and($this->ran)->toBe([]);
})->with('rid gated')->with(['no call id' => [null]]);

it('pairs a host result with an empty or invisible call id by its call id', function (string $id): void {
    ridSeedStep(false);
    ridSession()->thread()->record([ridHostRow(false, $id, 'rx', 'X-OUTPUT')]);

    ridSession()->decide([new ToolApprovalResponse('apr_y', true)]);

    expect($this->ran)->toBe(['echo'])
        ->and(ridWire())->toBe([[['function_call', 'rx', null], ['function_call', 'ry', null], ['function_call_output', 'rx', 'X-OUTPUT'], ['function_call_output', 'ry', 'echo-output']]])
        ->and(json_encode(ridRows()))->not->toContain('it may have run');
})->with(['empty' => [''], 'zero-width space' => ["\u{200B}"]]);

it('refuses a host result for a call whose approval is pending, whatever its ids, writing nothing; the approval then runs the call once', function (string $id, ?string $resultId): void {
    ridSeedStep(false);
    $before = ridRows();
    $row = new ToolResultMessage([new ToolResult($id, 'echo', ['n' => 1], 'HOST-CONTENT', $resultId)]);

    expect(ridCode(fn () => ridSession()->thread()->record([$row])))->toBe('approval_pending')
        ->and(ridRows())->toBe($before);

    ridSession()->decide([new ToolApprovalResponse('apr_y', true)]);
    $underRy = [];
    foreach (ridWire() as $request) {
        foreach ($request as [$type, $callId, $output]) {
            if ($type === 'function_call_output' && $callId === 'ry') {
                $underRy[] = $output;
            }
        }
    }

    expect($this->ran)->toBe(['echo'])
        ->and($underRy)->toBe(['echo-output'])
        ->and(json_encode(ridRows()))->not->toContain('HOST-CONTENT');
})->with(['own ids' => ['y', 'ry'], 'empty id' => ['', 'ry'], 'no call id' => ['y', null]]);

it('refuses a second answer for a call that already has one, writing nothing', function (): void {
    ridSeedStep(false);
    ridSession()->decide([new ToolApprovalResponse('apr_y', true)]);
    $before = ridRows();

    expect(ridCode(fn () => ridSession()->thread()->record([new ToolResultMessage([new ToolResult('y', 'echo', ['n' => 1], 'AGAIN', 'ry')])])))->toBe('duplicate_tool_call_id')
        ->and(ridRows())->toBe($before);
});

it('stores no outcome for a call that never started, and never says it may have run in a stored row', function (): void {
    ridSeedStep(true);

    ridSession()->decide([new ToolApprovalResponse('apr_x', true)]);
    $y = array_values(array_filter(ridEntriesAfter(2), fn (array $entry): bool => $entry['tool_call_id'] === 'y'));

    expect($this->ran)->toBe(['echo'])
        ->and(array_values(array_unique(array_map(fn (array $entry): array => [$entry['result'], $entry['code'] ?? null], $y), SORT_REGULAR)))
        ->toBe([])
        ->and(json_encode(ridRows()))->not->toContain('it may have run');
});

/** A result row the harness wrote for the step at position 2, stored as a release wrote it. */
function ridInsertHarnessResult(string $content): void
{
    $thread = ridSession()->thread();
    DB::table('harness_thread_messages')->insert([
        'thread_id' => $thread->getKey(),
        'position' => (int) $thread->storedMessages()->max('position') + 1,
        'type' => MessageMapper::TYPE_TOOL_RESULT,
        'payload' => json_encode([...MessageMapper::toArray(ridHostRow(false, 'x', 'rx', $content)), Thread::ANSWERS_STEP => ['position' => 2]], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('sends one result for a call that has two stored, the harness\'s own over a host\'s and else the first, and changes nothing stored', function (array $stored, string $kept, int $left): void {
    ridSeedStep(false);
    foreach ($stored as [$who, $content]) {
        $who === 'harness' ? ridInsertHarnessResult($content) : ridInsertStored(ridHostRow(false, 'x', 'rx', $content));
    }
    $before = ridRows();
    $ignored = [];
    Event::listen(ResultRowIgnored::class, function (ResultRowIgnored $event) use (&$ignored): void {
        $ignored[] = $event->position;
    });

    $code = ridCode(fn () => ridSession()->decide([new ToolApprovalResponse('apr_y', true)]));
    $afterTurn = ridRows();
    $dry = app(PrismHarness::class)->recoverRepeatedIdSteps(ridSession()->thread(), true);
    $report = app(PrismHarness::class)->recoverRepeatedIdSteps(ridSession()->thread());
    $thread = ridSession()->thread();
    $afterRecovery = ridRows();
    $sent = ridSentCount();
    ridSession()->send('after');

    expect($code)->toBeNull()
        ->and(array_values(array_unique($ignored)))->toBe([$left])
        ->and($dry)->toBe($report)
        ->and($report)->toBe([['thread_id' => $thread->getKey(), 'session_key' => $thread->sessionKey(), 'position' => $left, 'call_ids' => ['rx'], 'reason' => 'duplicate_tool_result']])
        ->and($afterRecovery)->toBe($afterTurn)
        ->and($this->ran)->toBe(['echo'])
        ->and(array_slice(ridWire(), 0, $sent))->toBe([[['function_call', 'rx', null], ['function_call', 'ry', null], ['function_call_output', 'rx', $kept], ['function_call_output', 'ry', 'echo-output']]])
        ->and(ridWire($sent))->toBe([[['function_call', 'rx', null], ['function_call', 'ry', null], ['function_call_output', 'rx', $kept], ['function_call_output', 'ry', 'echo-output']]])
        ->and(array_slice(ridRows(), 0, count($before)))->toBe($before)
        ->and(json_encode(ridRows()))->not->toContain('more than one result')
        ->and(json_encode(ridRows()))->not->toContain('unreplayable');
})->with([
    'two host results' => [[['host', 'X-ONE'], ['host', 'X-TWO']], 'X-ONE', 4],
    'a host result, then the harness\'s' => [[['host', 'X-HOST'], ['harness', 'X-HARNESS']], 'X-HARNESS', 3],
    'the harness\'s result, then a host\'s' => [[['harness', 'X-HARNESS'], ['host', 'X-HOST']], 'X-HARNESS', 4],
]);

it('sends a stored step whose call has the same result stored twice, once', function (): void {
    ridSeedStep(false);
    ridInsertStored(ridHostRow(false, 'x', 'rx', 'X-ONE'));
    ridInsertStored(ridHostRow(false, 'x', 'rx', 'X-ONE'));

    ridSession()->decide([new ToolApprovalResponse('apr_y', true)]);

    expect($this->ran)->toBe(['echo'])
        ->and(ridWire())->toBe([[['function_call', 'rx', null], ['function_call', 'ry', null], ['function_call_output', 'rx', 'X-ONE'], ['function_call_output', 'ry', 'echo-output']]]);
});
