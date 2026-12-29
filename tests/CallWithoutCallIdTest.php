<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// OpenAI Responses names a function call twice: by the id of its item and by
// its call_id. A server can leave the call_id out. Core then pairs the call by
// its item id, and so does the harness: what ran is stored and sent back under
// that id. Judged by what the tools were given, the stored rows and the
// request bodies.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.openai.api_format', 'responses');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['look', 'pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);

    $this->ran = [];
    $this->requests = [];
    $this->items = [];
    $test = $this;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('look')->for('Look.')->withStringParameter('at', 'Where')->using(function (string $at) use ($test): string {
            $test->ran[] = 'look:'.$at;

            return "SEEN {$at}";
        }),
        (new Tool)->as('pay')->for('Pay.')->withStringParameter('at', 'Whom')->using(function (string $at) use ($test): string {
            $test->ran[] = 'pay:'.$at;

            return "PAID {$at}";
        }),
    ]);
    Http::fake(function (Request $request) use ($test) {
        $test->requests[] = $body = json_decode((string) $request->body(), true);
        [$items, $test->items] = [$test->items, []];
        $text = isset($body['text']['format']) ? '{"text":"Done."}' : 'Done.';
        if ($items === []) {
            $items = [['id' => 'msg_1', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]];
        }
        $reply = ['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $items,
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];

        return ($body['stream'] ?? false) === true
            ? Http::response(itemIdStream($reply), 200, ['Content-Type' => 'text/event-stream'])
            : Http::response($reply);
    });
});

/** The Responses stream of a reply, item by item. */
function itemIdStream(array $reply): string
{
    $events = [['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]]];
    foreach ($reply['output'] as $index => $item) {
        $place = ['output_index' => $index, 'item_id' => $item['id']];
        $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', ...($item['type'] === 'message' ? ['content' => []] : ['arguments' => ''])]];
        $events[] = $item['type'] === 'message'
            ? ['type' => 'response.output_text.delta', ...$place, 'content_index' => 0, 'delta' => $item['content'][0]['text']]
            : ['type' => 'response.function_call_arguments.delta', ...$place, 'delta' => $item['arguments']];
        $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
    }
    $events[] = ['type' => 'response.completed', 'response' => $reply];

    return implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
}

/** A function call item; 'left out' gives it no call_id, anything else is its call_id. */
function itemIdCall(string $id, mixed $callId, string $tool, string $at): array
{
    return ['id' => $id, 'type' => 'function_call', 'status' => 'completed', 'arguments' => json_encode(['at' => $at]), 'name' => $tool,
        ...($callId === 'left out' ? [] : ['call_id' => $callId])];
}

/** Store these rows as they lie in the table, past every check. @param list<array{0: string, 1: array<string, mixed>}> $rows */
function itemIdStore(array $rows): void
{
    $thread = itemIdSession()->thread();
    foreach ($rows as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
}

/** The session as another request would have it. */
function itemIdSession(): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** Takes one turn, or gives one answer. @return ?string null, the code of the error, or the class of one without a code */
function itemIdTurn(string $way, string|ToolApprovalResponse $with): ?string
{
    try {
        match (true) {
            $with instanceof ToolApprovalResponse && $way === 'stream' => iterator_to_array(itemIdSession()->streamDecision([$with]), false),
            $with instanceof ToolApprovalResponse => itemIdSession()->decide([$with]),
            $way === 'stream' => iterator_to_array(itemIdSession()->stream($with), false),
            $way === 'sendStructured' => itemIdSession()->sendStructured($with, new ObjectSchema('answer', 'The answer', [new StringSchema('text', 'Text')], ['text'])),
            default => itemIdSession()->send($with),
        };
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

/** @return list<array<string, mixed>> the stored payloads, oldest first */
function itemIdRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->map(static fn (mixed $payload): array => json_decode((string) $payload, true))->all();
}

/** @return list<string> the function calls and outputs of a request, each with its call_id */
function itemIdPairs(array $request): array
{
    return array_values(array_map(static fn (array $item): string => $item['type'].':'.json_encode($item['call_id'] ?? null),
        array_filter($request['input'], static fn (array $item): bool => in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true))));
}

dataset('no call id', ['left out' => ['left out'], 'null' => [null]]);

it('stores a call without a call id that ran, and sends its item and its output back under the id of the item', function (string $way, ?string $callId): void {
    $this->items = [itemIdCall('fc_1', $callId, 'look', 'Paris')];
    $first = itemIdTurn($way, 'Look.');
    $rows = itemIdRows();
    $second = itemIdTurn($way, 'And now?');
    $pair = ['function_call:"fc_1"', 'function_call_output:"fc_1"'];

    expect([$first, $second])->toBe([null, null])
        ->and($this->ran)->toBe(['look:Paris'])
        ->and($rows)->toHaveCount(4)
        ->and(array_map(static fn (array $call): array => [$call['id'], $call['result_id']], $rows[1]['tool_calls'] ?? []))->toBe([['fc_1', 'fc_1']])
        ->and(array_map(static fn (array $result): array => [$result['tool_call_id'], $result['tool_call_result_id'], $result['result']], $rows[2]['tool_results'] ?? []))->toBe([['fc_1', 'fc_1', 'SEEN Paris']])
        ->and(array_map(itemIdPairs(...), $this->requests))->toBe([[], $pair, $pair]);
})->with(['send', 'stream', 'sendStructured'])->with('no call id');

it('refuses a call with an empty call id before it runs, stores nothing, and the next turn goes on', function (string $way): void {
    $this->items = [itemIdCall('fc_1', '', 'look', 'Paris')];
    $first = itemIdTurn($way, 'Look.');
    $rows = itemIdRows();
    $second = itemIdTurn($way, 'And now?');

    expect($first)->toBe($way === 'stream' ? PrismException::class : 'invalid_tool_call_id')
        ->and($second)->toBeNull()
        ->and($this->ran)->toBe([])
        ->and($rows)->toBe([])
        ->and(array_map(itemIdPairs(...), $this->requests))->toBe([[], []]);
})->with(['send', 'stream', 'sendStructured']);

it('asks about a call without a call id, and runs it after the yes', function (string $way, ?string $callId): void {
    $this->items = [itemIdCall('fc_1', $callId, 'pay', 'ALICE')];
    $asked = itemIdTurn($way, 'Pay.');
    $before = $this->ran;
    $question = itemIdRows()[1]['tool_approval_requests'][0]['approval_id'] ?? 'none';
    $told = itemIdTurn($way, new ToolApprovalResponse($question, true));
    itemIdTurn($way, new ToolApprovalResponse($question, true));
    itemIdTurn($way, 'And now?');

    expect([$asked, $told])->toBe([null, null])
        ->and($question)->not->toBe('none')
        ->and($before)->toBe([])
        ->and($this->ran)->toBe(['pay:ALICE'])
        ->and(itemIdPairs($this->requests[1]))->toBe(['function_call:"fc_1"', 'function_call_output:"fc_1"'])
        ->and(itemIdPairs(end($this->requests)))->toBe(['function_call:"fc_1"', 'function_call_output:"fc_1"']);
})->with(['send', 'stream'])->with('no call id');

it('refuses a reply in which a call without a call id goes by the call id of another, before any call runs', function (string $way): void {
    $this->items = [itemIdCall('fc_1', 'call_1', 'look', 'Paris'), itemIdCall('call_1', 'left out', 'look', 'Rome')];
    $first = itemIdTurn($way, 'Look.');
    $rows = itemIdRows();
    $second = itemIdTurn($way, 'And now?');

    expect($first)->toBe('duplicate_tool_call_id')
        ->and($second)->toBeNull()
        ->and($this->ran)->toBe([])
        ->and($rows)->toBe([])
        ->and(array_map(itemIdPairs(...), $this->requests))->toBe([[], []]);
})->with(['send', 'stream', 'sendStructured']);

// Each shape: the calls of a stored step as [id, call id], its items as
// [id, call id, tool, argument], and whether the step is refused. The last
// value is written out from the rule, not read from the harness: a call goes
// by its call id, or without one by its own id, and one item is one call.
dataset('stored steps', [
    'an item without a call id, its call paired by its own id' => [[['fc_1', 'fc_1']], [['fc_1', 'left out', 'look', 'Paris']], false],
    'an item with null as its call id, its call paired by its own id' => [[['fc_1', 'fc_1']], [['fc_1', null, 'look', 'Paris']], false],
    'an item without a call id, its call stored without one' => [[['fc_1', null]], [['fc_1', 'left out', 'look', 'Paris']], false],
    'an item whose own id is no call of the step' => [[['fc_1', 'fc_1']], [['fc_9', 'left out', 'look', 'Paris']], true],
    'an item without a call id whose call has another one' => [[['fc_1', 'call_1']], [['fc_1', 'left out', 'look', 'Paris']], true],
    'an item whose own id is the call id of its call' => [[['fc_1', 'call_1']], [['call_1', 'left out', 'look', 'Paris']], true],
    'an item whose own id is the call id of another call' => [[['fc_1', 'call_1'], ['fc_2', 'call_2']], [['call_2', 'left out', 'look', 'Paris'], ['fc_2', 'call_2', 'look', 'Paris']], true],
    'two items for one call' => [[['fc_1', 'fc_1']], [['fc_1', 'left out', 'look', 'Paris'], ['fc_1', 'left out', 'look', 'Paris']], true],
    'two calls under one id' => [[['fc_1', 'fc_1'], ['fc_1', 'fc_1']], [['fc_1', 'left out', 'look', 'Paris'], ['fc_1', 'left out', 'look', 'Paris']], true],
    'an item with other arguments' => [[['fc_1', 'fc_1']], [['fc_1', 'left out', 'look', 'Rome']], true],
    'an item with another name' => [[['fc_1', 'fc_1']], [['fc_1', 'left out', 'pay', 'Paris']], true],
    'an item with an empty call id' => [[['fc_1', 'fc_1']], [['fc_1', '', 'look', 'Paris']], true],
    'an item whose call id is a number' => [[['7', '7']], [['7', 7, 'look', 'Paris']], true],
    'an item whose call id is false' => [[['fc_1', 'fc_1']], [['fc_1', false, 'look', 'Paris']], true],
]);

it('sends a stored step without call ids only when each item is one of its calls', function (array $calls, array $items, bool $refused): void {
    $calls = array_map(static fn (array $call): ToolCall => new ToolCall($call[0], 'look', ['at' => 'Paris'], $call[1]), $calls);
    $step = new AssistantMessage('', $calls, ['output_items' => array_map(static fn (array $item): array => itemIdCall(...$item), $items)]);
    $results = new ToolResultMessage(array_map(static fn (ToolCall $call): ToolResult => new ToolResult($call->id, 'look', ['at' => 'Paris'], 'SEEN Paris', $call->resultId ?? $call->id), $calls));
    // The harness gives an item the arguments of its call when it stores a step. The other ones are written behind it, by hand.
    $stored = MessageMapper::toArray($step);
    foreach ($items as $at => $item) {
        $stored['additional_content']['output_items'][$at]['arguments'] = itemIdCall(...$item)['arguments'];
    }
    itemIdStore([['user', ['content' => 'Look.', 'additional_content' => []]], ['assistant', $stored], ['tool_result', MessageMapper::toArray($results)]]);
    $marked = app(PrismHarness::class)->recoverRepeatedIdSteps(itemIdSession()->thread(), dryRun: true) !== [];
    $code = itemIdTurn('send', 'And now?');
    $pairs = array_map(itemIdPairs(...), $this->requests);

    expect($marked)->toBe($refused)
        ->and($this->ran)->toBe([])
        ->and(array_merge(...$pairs))->toBe($refused ? [] : ['function_call:"fc_1"', 'function_call_output:"fc_1"'])
        ->and($refused || $code === null)->toBeTrue();
})->with('stored steps');

it('stores an item with the arguments of its call, and sends those', function (): void {
    $call = new ToolCall('fc_1', 'look', ['at' => 'Paris'], 'fc_1');
    itemIdStore([['user', ['content' => 'Look.', 'additional_content' => []]],
        ['assistant', MessageMapper::toArray(new AssistantMessage('', [$call], ['output_items' => [itemIdCall('fc_1', 'left out', 'look', 'Rome')]]))],
        ['tool_result', MessageMapper::toArray(new ToolResultMessage([new ToolResult('fc_1', 'look', ['at' => 'Paris'], 'SEEN Paris', 'fc_1')]))]]);
    $code = itemIdTurn('send', 'And now?');
    $sent = array_values(array_filter($this->requests[0]['input'] ?? [], static fn (array $item): bool => ($item['type'] ?? null) === 'function_call'));

    expect($code)->toBeNull()
        ->and($this->ran)->toBe([])
        ->and($sent)->toHaveCount(1)
        ->and(json_decode((string) $sent[0]['arguments'], true))->toBe(['at' => 'Paris']);
});
