<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/AskedPayments.php';

// OpenAI Responses names a call twice: by the id of its item and by its call
// id. An application may record its result with the first of them only, as
// every other provider takes it. The result is that call's then, and an
// approved call does not run beside it. Every assertion reads what was paid,
// the stored rows and the request bodies.

beforeEach(fn () => paySetUp($this));

/** The first turn, whose reply calls pay once per name. @return list<string> the ids of its questions */
function loneIdAsk(object $test, bool $streamed, string ...$names): array
{
    $test->names = $names;
    if ($streamed) {
        loneIdStreams($test);
        iterator_to_array(paySession()->stream('go'), false);
    } else {
        paySession()->send('go');
    }
    $asked = array_merge(...array_map(static fn (array $row): array => array_column($row['tool_approval_requests'] ?? [], 'approval_id'), loneIdRows()));
    expect($asked)->toHaveCount(count($names))->and($test->paid)->toBe([]);

    return $asked;
}

/** The provider streams its first reply, a call to pay for ALICE. Its later replies are a text. */
function loneIdStreams(object $test): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) use ($test) {
        $test->requests[] = $body = json_decode((string) $request->body(), true);
        [$names, $test->names] = [$test->names, []];
        $item = $names === [] ? ['id' => 'm1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]
            : ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'pay', 'arguments' => '{"to":"ALICE"}'];
        $reply = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => [$item],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
        if (($body['stream'] ?? false) !== true) {
            return Http::response($reply);
        }
        $events = [
            ['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]],
            ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']],
            ['type' => 'response.function_call_arguments.delta', 'item_id' => 'fc_1', 'output_index' => 0, 'delta' => '{"to":"ALICE"}'],
            ['type' => 'response.function_call_arguments.done', 'item_id' => 'fc_1', 'output_index' => 0, 'arguments' => '{"to":"ALICE"}'],
            ['type' => 'response.output_item.done', 'output_index' => 0, 'item' => $item],
            ['type' => 'response.completed', 'response' => $reply],
        ];

        return Http::response(implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
}

/** Store a yes for each question, and run nothing. */
function loneIdApprove(string ...$ids): void
{
    paySession()->thread()->recordDecisions(new ToolResultMessage([], array_map(static fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), array_values($ids))));
}

/** The application records its result, without a call id unless one is given; the refusal's code, or null when it is stored. */
function loneIdRecord(string $id, string $to = 'ALICE', string $text = 'FROM THE APP', ?string $callId = null): ?string
{
    try {
        paySession()->thread()->record([new ToolResultMessage([new ToolResult($id, 'pay', ['to' => $to], $text, $callId)])]);
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

/** @return list<array<string, mixed>> the stored payloads, oldest first */
function loneIdRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->map(static fn (mixed $payload): array => json_decode((string) $payload, true))->all();
}

/** @return list<array{0: mixed, 1: mixed}> each output of the last request: its call id and its text */
function loneIdSent(object $test): array
{
    $sent = [];
    foreach (end($test->requests)['input'] as $item) {
        if (($item['type'] ?? null) === 'function_call_output') {
            $sent[] = [$item['call_id'] ?? null, $item['output']];
        }
    }
    sort($sent);

    return $sent;
}

/** The application records a step of its own, which replaces the one that waits: a call to pay CAROL, and a person approves it. */
function loneIdReplace(): void
{
    paySession()->thread()->record([new AssistantMessage('', [new ToolCall('fc_3', 'pay', ['to' => 'CAROL'], 'call_3')], [], [new ToolApprovalRequest('apr_3', 'fc_3')])]);
    loneIdApprove('apr_3');
}

it('does not run an approved call whose result was recorded without a call id, and sends that result under the call id', function (bool $streamed): void {
    loneIdApprove(...loneIdAsk($this, $streamed, 'ALICE'));
    $rows = loneIdRows();

    expect(loneIdRecord('fc_1'))->toBeNull();

    $added = array_slice(loneIdRows(), count($rows));
    expect($added)->toHaveCount(1)
        ->and(array_map(static fn (array $result): array => [$result['tool_call_id'], $result['tool_call_result_id'], $result['result']], $added[0]['tool_results']))->toBe([['fc_1', 'call_1', 'FROM THE APP']]);

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe([])
            ->and(loneIdSent($this))->toBe([['call_1', 'FROM THE APP']]);
    }
})->with(['a whole reply' => [false], 'a streamed reply' => [true]]);

it('refuses a result without a call id while its call waits, and a later yes runs the call once', function (bool $streamed): void {
    $ids = loneIdAsk($this, $streamed, 'ALICE');
    $rows = loneIdRows();

    expect(loneIdRecord('fc_1'))->toBe('approval_pending')
        ->and(loneIdRows())->toBe($rows);

    expect(payAnswer('decide()', [[$ids[0], true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(loneIdSent($this))->toBe([['call_1', 'PAID ALICE']]);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE'])
        ->and(loneIdSent($this))->toBe([['call_1', 'PAID ALICE']]);
})->with(['a whole reply' => [false], 'a streamed reply' => [true]]);

it('refuses a second result without a call id, and sends the first one', function (?string $first): void {
    loneIdApprove(...loneIdAsk($this, false, 'ALICE'));
    expect(loneIdRecord('fc_1', callId: $first))->toBeNull();
    $rows = loneIdRows();

    expect(loneIdRecord('fc_1', text: 'SECOND'))->toBe('duplicate_tool_call_id')
        ->and(loneIdRows())->toBe($rows);

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe([])
            ->and(loneIdSent($this))->toBe([['call_1', 'FROM THE APP']]);
    }
})->with(['the first without a call id too' => [null], 'the first with its call id' => ['call_1']]);

it('does not run an approved call that got two results without a call id at once, and sends one output for it', function (): void {
    loneIdApprove(...loneIdAsk($this, false, 'ALICE'));
    $result = static fn (string $text): ToolResult => new ToolResult('fc_1', 'pay', ['to' => 'ALICE'], $text);

    paySession()->thread()->record([new ToolResultMessage([$result('FROM THE APP'), $result('SECOND')])]);

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe([])
            ->and(array_map(static fn (array $output): mixed => $output[0], loneIdSent($this)))->toBe(['call_1']);
    }
});

it('refuses a result without a call id for a call that ran, and sends what the call returned', function (): void {
    $ids = loneIdAsk($this, false, 'ALICE');
    expect(payAnswer('decide()', [[$ids[0], true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
    $rows = loneIdRows();

    expect(loneIdRecord('fc_1'))->toBe('duplicate_tool_call_id')
        ->and(loneIdRows())->toBe($rows);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE'])
        ->and(loneIdSent($this))->toBe([['call_1', 'PAID ALICE']]);
});

it('runs only the other approved call when the result of one was recorded without a call id', function (string $id, string $to, array $ran, array $sent): void {
    loneIdApprove(...loneIdAsk($this, false, 'ALICE', 'BOB'));

    expect(loneIdRecord($id, $to))->toBeNull();

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe($ran)
            ->and(loneIdSent($this))->toBe($sent);
    }
})->with([
    'the first' => ['fc_1', 'ALICE', ['BOB'], [['call_1', 'FROM THE APP'], ['call_2', 'PAID BOB']]],
    'the second' => ['fc_2', 'BOB', ['ALICE'], [['call_1', 'PAID ALICE'], ['call_2', 'FROM THE APP']]],
]);

it('refuses a result without a call id whose id does not name one call with a call id, and never sends it', function (array $steps, string $id): void {
    payStore('user', ['content' => 'go']);
    foreach ($steps as $calls) {
        payStore('assistant', MessageMapper::toArray(new AssistantMessage('', array_map(static fn (array $call): ToolCall => new ToolCall($call[0], 'pay', ['to' => $call[2]], $call[1]), $calls), [Thread::HOST_ROW => true])));
    }
    $this->names = [];
    $rows = loneIdRows();

    expect(loneIdRecord($id, 'ANN'))->toBe('unresolved_tool_result')
        ->and(loneIdRows())->toBe($rows);

    try {
        paySession()->send('next');
    } catch (Throwable $failure) {
        // Such a step may end the turn. What was paid and sent tells the rest.
        expect($failure)->toBeInstanceOf(HasErrorCode::class);
    }

    expect($this->paid)->toBe([])
        ->and((string) json_encode($this->requests))->not->toContain('FROM THE APP');
})->with([
    // Each step as its calls: own id, call id, name.
    'the own id of a call in each of two steps' => [[[['fc_1', 'call_1', 'ANN']], [['fc_1', 'call_2', 'BOB']]], 'fc_1'],
    'the own id of one call and the call id of another' => [[[['x1', 'x2', 'ANN'], ['x2', 'x3', 'BOB']]], 'x2'],
    'the call id of a call in an earlier step' => [[[['x1', 'x2', 'ANN']], [['x2', 'x3', 'BOB']]], 'x2'],
    'the own id of a call that has no call id' => [[[['fc_1', null, 'ANN']]], 'fc_1'],
    'an empty id' => [[[['fc_1', 'call_1', 'ANN']]], ''],
]);

it('takes the result of an approved call that has the call id of a call in a step left out, and does not run it', function (string $first, array $paid, string $second): void {
    // Two calls of the first step share a call id, so recovery leaves the
    // step out. The provider's next step has that call id again.
    payStore('user', ['content' => 'go']);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_8', 'pay', ['to' => 'ANN'], 'call_1'), new ToolCall('fc_9', 'pay', ['to' => 'EVE'], 'call_1')])));
    app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread());
    expect(array_column(array_column(loneIdRows(), 'unreplayable'), 'reason'))->toBe(['repeated_call_id']);
    $ids = loneIdAsk($this, false, 'ALICE', 'BOB');
    loneIdApprove(...$ids);

    $lone = new ToolResult('fc_8', 'pay', ['to' => 'ANN'], 'FOR ANN');
    $other = new ToolResult('fc_2', 'pay', ['to' => 'BOB'], 'FOR BOB', 'call_2');
    paySession()->thread()->record([match ($first) {
        'beside a result' => new ToolResultMessage([$lone, $other]),
        'beside a yes' => new ToolResultMessage([$lone], [new ToolApprovalResponse($ids[1], true)]),
        'none' => new ToolResultMessage([$other]),
    }]);
    $told = loneIdRecord('fc_1', callId: 'call_1');
    $last = array_slice(loneIdRows(), -1)[0];

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe($paid)
            ->and(loneIdSent($this))->toBe([['call_1', 'FROM THE APP'], ['call_2', $second]]);
    }
    expect($told)->toBeNull()
        ->and(array_map(static fn (array $result): array => [$result['tool_call_id'], $result['tool_call_result_id'], $result['result']], $last['tool_results']))->toBe([['fc_1', 'call_1', 'FROM THE APP']]);
})->with([
    // What the application recorded for the left-out step before, without a call id. Who is paid, and what the second call reads.
    'a result beside that of the second call' => ['beside a result', [], 'FOR BOB'],
    'a result beside a yes to the second call' => ['beside a yes', ['BOB'], 'PAID BOB'],
    'nothing' => ['none', [], 'FOR BOB'],
]);

it('runs neither call when one row has a result without a call id for a replaced call and one for the approved call', function (): void {
    loneIdAsk($this, false, 'ALICE');
    loneIdReplace();

    paySession()->thread()->record([new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ALICE'], 'FOR ALICE'), new ToolResult('fc_3', 'pay', ['to' => 'CAROL'], 'FOR CAROL')])]);

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe([])
            ->and(payTold($this)['call_3'] ?? null)->toBe('FOR CAROL');
    }
});

it('sends a result without a call id for a replaced call with that call only, and runs the approved call once', function (): void {
    loneIdAsk($this, false, 'ALICE');
    loneIdReplace();

    expect(loneIdRecord('fc_1'))->toBeNull();

    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe(['CAROL'])
            ->and(loneIdSent($this))->toBe([['call_1', 'FROM THE APP'], ['call_3', 'PAID CAROL']]);
    }
});
