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
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// A provider step whose tool calls repeat an id within the step cannot say
// which result belongs to which call. Such a step is refused when it is
// received: nothing of the turn is stored, no gated call runs, the turn ends
// with the code duplicate_tool_call_id, and the session's next send works.
// Streamed, the step is refused before any of its calls runs, and so is a sent
// or structured step whose calls share the id their results are paired by. xAI
// numbers the calls of each reply afresh: there core gives each repeated call
// an id of its own, and the step is kept.
//
// Every assertion reads the stored rows, the request bodies or what the tools
// were given. Expected values are written out.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.xai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'translate']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['translate']);

    $this->ran = [];
    $this->requests = [];
    $this->replies = [];
    $ran = &$this->ran;
    $requests = &$this->requests;
    $replies = &$this->replies;

    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = 'weather:'.$city;

                return "Sunny in {$city}";
            }),
        (new Tool)->as('translate')->for('Translate.')->withStringParameter('text', 'Text')
            ->using(function (string $text) use (&$ran): string {
                $ran[] = 'translate:'.$text;

                return 'Bonjour';
            }),
    ]);

    Http::fake(function (Request $request) use (&$requests, &$replies) {
        $body = json_decode((string) $request->body(), true);
        $requests[] = $body;
        // A structured request is answered with a document.
        $reply = array_shift($replies) ?? receiptText(isset($body['text']['format']) ? '{"text":"Done."}' : 'Done.');
        if (($body['stream'] ?? false) === true) {
            return Http::response(receiptSse($reply), 200, ['Content-Type' => 'text/event-stream']);
        }

        return Http::response($reply);
    });
});

/** @return array<string, mixed> */
function receiptUsage(): array
{
    return ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
}

/** @return array<string, mixed> a Responses reply with text only */
function receiptText(string $text = 'Done.'): array
{
    return ['id' => 'resp_text', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => receiptUsage(),
        'output' => [['id' => 'msg_text', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]]]];
}

/**
 * A Responses reply holding one step of function calls.
 *
 * @param  list<array{0: string, 1: string, 2: string, 3: array<string, string>}>  $calls  item id, call id, tool, arguments
 * @return array<string, mixed>
 */
function receiptStep(array $calls): array
{
    return ['id' => 'resp_step', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => receiptUsage(),
        'output' => array_map(fn (array $call): array => ['id' => $call[0], 'type' => 'function_call', 'status' => 'completed',
            'arguments' => json_encode($call[3]), 'call_id' => $call[1], 'name' => $call[2]], $calls)];
}

/**
 * The Responses stream of `$response`, item by item.
 *
 * @param  array<string, mixed>  $response
 */
function receiptSse(array $response): string
{
    if (($response['object'] ?? null) === 'chat.completion') {
        return receiptChatSse($response);
    }
    $events = [['type' => 'response.created', 'response' => [...$response, 'status' => 'in_progress', 'output' => []]]];
    foreach ($response['output'] as $index => $item) {
        if ($item['type'] === 'message') {
            $text = $item['content'][0]['text'];
            $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', 'content' => []]];
            $events[] = ['type' => 'response.output_text.delta', 'output_index' => $index, 'item_id' => $item['id'], 'content_index' => 0, 'delta' => $text];
            $events[] = ['type' => 'response.output_text.done', 'output_index' => $index, 'item_id' => $item['id'], 'content_index' => 0, 'text' => $text];
        } else {
            $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', 'arguments' => '']];
            $events[] = ['type' => 'response.function_call_arguments.delta', 'output_index' => $index, 'item_id' => $item['id'], 'delta' => $item['arguments']];
            $events[] = ['type' => 'response.function_call_arguments.done', 'output_index' => $index, 'item_id' => $item['id'], 'arguments' => $item['arguments']];
        }
        $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
    }
    $events[] = ['type' => 'response.completed', 'response' => $response];
    $newline = chr(10);

    return implode('', array_map(fn (array $event): string => 'event: '.$event['type'].$newline.'data: '.json_encode($event).$newline.$newline, $events));
}

/** A chat completion reply (as xAI gives one) as the stream xAI would send. */
function receiptChatSse(array $response): string
{
    $message = $response['choices'][0]['message'];
    $delta = ['role' => 'assistant'];
    if (is_string($message['content'] ?? null)) {
        $delta['content'] = $message['content'];
    }
    if (isset($message['tool_calls'])) {
        $delta['tool_calls'] = array_map(fn (array $call, int $index): array => ['index' => $index, ...$call], $message['tool_calls'], array_keys($message['tool_calls']));
    }
    $chunks = [
        ['id' => $response['id'], 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => $response['model'], 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => null]]],
        ['id' => $response['id'], 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => $response['model'], 'choices' => [['index' => 0, 'delta' => [], 'finish_reason' => $response['choices'][0]['finish_reason']]], 'usage' => $response['usage']],
    ];
    $newline = chr(10);

    return implode('', array_map(fn (array $chunk): string => 'data: '.json_encode($chunk).$newline.$newline, $chunks)).'data: [DONE]'.$newline.$newline;
}

function receiptSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return array<string, Closure(Session, string): mixed> */
function receiptEntries(): array
{
    return [
        'send' => fn (Session $session, string $prompt): mixed => $session->send($prompt)->text(),
        'sendStructured' => fn (Session $session, string $prompt): mixed => $session->sendStructured($prompt,
            new ObjectSchema('answer', 'The answer', [new StringSchema('text', 'Text')], ['text']))->text(),
        'stream' => function (Session $session, string $prompt): mixed {
            $text = '';
            foreach ($session->stream($prompt) as $event) {
                if ($event instanceof TextDeltaEvent) {
                    $text .= $event->delta;
                }
            }

            return $text;
        },
    ];
}

/** Every stored row as [type, content or calls or results], oldest first. */
function receiptRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get()->map(function ($row): array {
        $payload = json_decode((string) $row->payload, true);

        return [$row->type, $payload['content'] ?? null,
            array_map(fn (array $call): string => $call['id'].'|'.($call['result_id'] ?? ''), $payload['tool_calls'] ?? []),
            array_map(fn (array $result): string => (string) $result['tool_call_id'], $payload['tool_results'] ?? [])];
    })->all();
}

/** The input items of request `$n` as type:role:call_id. */
function receiptWireItems(array $requests, int $n): array
{
    return array_map(fn (array $item): string => ($item['type'] ?? 'message').':'.($item['role'] ?? '').':'.($item['call_id'] ?? ''), $requests[$n]['input'] ?? []);
}

/** The error code the turn ended with, or the class of a failure without one. */
function receiptFailure(Closure $turn): ?string
{
    try {
        $turn();
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

dataset('receipt entries', ['send', 'sendStructured', 'stream']);

dataset('repeated ids', [
    'two calls sharing a call id' => [[['fc_1', 'call_1', 'weather', ['city' => 'Paris']], ['fc_2', 'call_1', 'weather', ['city' => 'Rome']]]],
    'a gated and an ungated call sharing a call id' => [[['fc_1', 'call_1', 'weather', ['city' => 'Paris']], ['fc_2', 'call_1', 'translate', ['text' => 'Hello']]]],
    'two gated calls sharing a call id' => [[['fc_1', 'call_1', 'translate', ['text' => 'Hello']], ['fc_2', 'call_1', 'translate', ['text' => 'Bye']]]],
    'two calls sharing an item id' => [[['fc_1', 'call_1', 'weather', ['city' => 'Paris']], ['fc_1', 'call_2', 'weather', ['city' => 'Rome']]]],
]);

// A streamed function call without any id of its own is refused by core
// before the step's calls are handed over. One that only lacks its call id
// goes by the id of its item (see CallWithoutCallIdTest).
dataset('sent entries', ['send', 'sendStructured']);

it('stores nothing of a sent turn whose calls share an empty call id, and the next send works', function (string $entry): void {
    $this->replies = [receiptStep([['fc_1', '', 'weather', ['city' => 'Paris']], ['fc_2', '', 'weather', ['city' => 'Rome']]])];

    expect(receiptFailure(fn () => receiptEntries()[$entry](receiptSession(), 'Weather?')))->not->toBeNull()
        ->and(receiptRows())->toBe([]);

    $answer = $entry === 'sendStructured' ? '{"text":"Done."}' : 'Done.';
    expect(receiptEntries()[$entry](receiptSession(), 'Again?'))->toBe($answer)
        ->and(receiptRows())->toBe([['user', 'Again?', [], []], ['assistant', $answer, [], []]]);
})->with('sent entries');

it('runs no call of a streamed step whose calls share an empty call id', function (): void {
    $this->replies = [receiptStep([['fc_1', '', 'weather', ['city' => 'Paris']], ['fc_2', '', 'weather', ['city' => 'Rome']]])];

    expect(receiptFailure(fn () => receiptEntries()['stream'](receiptSession(), 'Weather?')))->not->toBeNull()
        ->and($this->ran)->toBe([])
        ->and(array_merge(...array_column(receiptRows(), 2)))->toBe([]);
});

it('ends a streamed reply whose call has an empty call id with an error of core that has no code, before the call runs, and the next stream works', function (): void {
    $this->replies = [receiptStep([['fc_1', '', 'weather', ['city' => 'Paris']]])];

    // receiptFailure() gives the code when the error has one.
    expect(receiptFailure(fn () => receiptEntries()['stream'](receiptSession(), 'Weather?')))->toBe(PrismException::class)
        ->and($this->ran)->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(receiptRows())->toBe([])
        ->and(receiptEntries()['stream'](receiptSession(), 'Again?'))->toBe('Done.');
});

it('stores nothing of a turn whose step repeats a call id, and the next send works', function (string $entry, array $calls): void {
    $this->replies = [receiptStep($calls)];

    $failure = receiptFailure(fn () => receiptEntries()[$entry](receiptSession(), 'Weather?'));

    expect($failure)->not->toBeNull()
        ->and(receiptRows())->toBe([]);

    $before = count($this->requests);
    $text = receiptEntries()[$entry](receiptSession(), 'Again?');
    $answer = $entry === 'sendStructured' ? '{"text":"Done."}' : 'Done.';

    expect($text)->toBe($answer)
        ->and(receiptRows())->toBe([
            ['user', 'Again?', [], []],
            ['assistant', $answer, [], []],
        ])
        // The mode's system prompt, then the new prompt: nothing of the refused turn.
        ->and(receiptWireItems($this->requests, $before))->toBe(['message:system:', 'message:user:']);
})->with('receipt entries')->with('repeated ids');

it('ends the turn with duplicate_tool_call_id when the step stops the run', function (string $entry): void {
    // The gated call pauses the step, so core sends nothing after it.
    $this->replies = [receiptStep([['fc_1', 'call_1', 'weather', ['city' => 'Paris']], ['fc_2', 'call_1', 'translate', ['text' => 'Hello']]])];

    expect(receiptFailure(fn () => receiptEntries()[$entry](receiptSession(), 'Weather?')))->toBe('duplicate_tool_call_id')
        ->and(count($this->requests))->toBe(1);
})->with('receipt entries');

it('runs no gated call of a step whose calls repeat a call id', function (string $entry): void {
    $this->replies = [receiptStep([['fc_1', 'call_1', 'weather', ['city' => 'Paris']], ['fc_2', 'call_1', 'translate', ['text' => 'Hello']]])];

    receiptFailure(fn () => receiptEntries()[$entry](receiptSession(), 'Weather?'));

    expect(array_values(array_filter($this->ran, fn (string $run): bool => str_starts_with($run, 'translate:'))))->toBe([]);
})->with('receipt entries');

it('runs no call of a streamed step whose calls repeat a call id', function (array $calls): void {
    $this->replies = [receiptStep($calls)];

    expect(receiptFailure(fn () => receiptEntries()['stream'](receiptSession(), 'Weather?')))->toBe('duplicate_tool_call_id')
        ->and($this->ran)->toBe([])
        ->and(count($this->requests))->toBe(1);
})->with('repeated ids');

it('ends a sent or structured turn whose calls share a call id with a code before any of them runs, stores nothing, and the next send works', function (string $entry): void {
    // A sent or structured step whose calls share the key their results are
    // paired by is refused before any of its calls runs.
    $this->replies = [receiptStep([['fc_1', 'call_1', 'weather', ['city' => 'Paris']], ['fc_2', 'call_1', 'weather', ['city' => 'Rome']]])];

    $code = receiptFailure(fn () => receiptEntries()[$entry](receiptSession(), 'Weather?'));

    expect($code)->toBe('duplicate_tool_call_id')
        ->and($this->ran)->toBe([])
        ->and(count($this->requests))->toBe(1)
        ->and(receiptRows())->toBe([]);

    $this->replies = [];
    $answer = $entry === 'sendStructured' ? '{"text":"Done."}' : 'Done.';
    expect(receiptEntries()[$entry](receiptSession(), 'Again?'))->toBe($answer)
        ->and(receiptRows())->toBe([['user', 'Again?', [], []], ['assistant', $answer, [], []]]);
})->with(['send', 'sendStructured']);

dataset('repeated pairing keys', [
    // A call is paired with its result by its call id when it has one, and
    // by its own id otherwise: here both calls are paired by fc_2.
    'a call id that is another call\'s id, both gated' => [[['fc_1', 'fc_2', 'translate', ['text' => 'Hello']], ['fc_2', null, 'translate', ['text' => 'Bye']]]],
    'a call id that is another call\'s id, the later one gated' => [[['fc_2', null, 'weather', ['city' => 'Paris']], ['fc_1', 'fc_2', 'translate', ['text' => 'Hello']]]],
]);

it('refuses a sent step in which a call is paired by another call\'s id, with a code, stores nothing, runs no gated call, and the next send works', function (string $entry, array $calls): void {
    $this->replies = [receiptStep($calls)];

    expect(receiptFailure(fn () => receiptEntries()[$entry](receiptSession(), 'Weather?')))->toBe('duplicate_tool_call_id')
        ->and(array_values(array_filter($this->ran, fn (string $run): bool => str_starts_with($run, 'translate:'))))->toBe([])
        ->and(receiptRows())->toBe([]);

    $before = count($this->requests);
    $answer = $entry === 'sendStructured' ? '{"text":"Done."}' : 'Done.';
    expect(receiptEntries()[$entry](receiptSession(), 'Again?'))->toBe($answer)
        ->and(receiptRows())->toBe([['user', 'Again?', [], []], ['assistant', $answer, [], []]])
        ->and(receiptWireItems($this->requests, $before))->toBe(['message:system:', 'message:user:']);
})->with('sent entries')->with('repeated pairing keys');

it('keeps a step whose calls have distinct ids', function (): void {
    $this->replies = [receiptStep([['fc_1', 'call_1', 'weather', ['city' => 'Paris']], ['fc_2', 'call_2', 'weather', ['city' => 'Rome']]])];

    expect(receiptSession()->send('Weather?')->text())->toBe('Done.')
        ->and($this->ran)->toBe(['weather:Paris', 'weather:Rome'])
        ->and(receiptRows())->toBe([
            ['user', 'Weather?', [], []],
            ['assistant', '', ['fc_1|call_1', 'fc_2|call_2'], []],
            ['tool_result', null, [], ['fc_1', 'fc_2']],
            ['assistant', 'Done.', [], []],
        ]);
});

/**
 * An xAI reply holding one step of calls that all carry the id xAI gives
 * parallel calls.
 *
 * @param  list<array{0: string, 1: array<string, string>}>  $calls  tool, arguments
 * @return list<array<string, mixed>>
 */
function receiptXaiReplies(array $calls): array
{
    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];

    return [
        ['id' => 'x1', 'object' => 'chat.completion', 'created' => 1, 'model' => 'grok-test', 'usage' => $usage,
            'choices' => [['index' => 0, 'finish_reason' => 'tool_calls', 'message' => ['role' => 'assistant', 'content' => null,
                'tool_calls' => array_map(fn (array $call): array => ['id' => '0', 'type' => 'function', 'function' => ['name' => $call[0], 'arguments' => json_encode($call[1])]], $calls)]]]],
        ['id' => 'x2', 'object' => 'chat.completion', 'created' => 1, 'model' => 'grok-test', 'usage' => $usage,
            'choices' => [['index' => 0, 'finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'Done.']]]],
    ];
}

/** The ids of the two calls of the first stored step, each its own. @return list<string> */
function receiptXaiIds(): array
{
    $ids = array_map(fn (string $call): string => explode('|', $call)[0], receiptRows()[1][2]);
    expect($ids)->toHaveCount(2)
        ->and(array_unique($ids))->toHaveCount(2)
        ->and($ids)->not->toContain('');

    return $ids;
}

/** Each gated call of the first stored step has a question of its own, each ungated one ran once, and nothing else ran. */
function receiptXaiParked(array $calls, array $ran): void
{
    $step = json_decode((string) DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->value('payload'), true);
    $named = array_map(null, array_column($calls, 0), receiptXaiIds());
    expect(array_column($step['tool_approval_requests'], 'tool_call_id'))->toBe(array_column(array_filter($named, fn (array $call): bool => $call[0] === 'translate'), 1))
        ->and($ran)->toBe(array_map(fn (array $call): string => 'weather:'.$call[1]['city'], array_values(array_filter($calls, fn (array $call): bool => $call[0] === 'weather'))));
}

it('keeps an xAI step of ungated calls that share an id, gives each call an id of its own and runs each once', function (): void {
    config()->set('prism-harness.agent.provider', 'xai');
    config()->set('prism-harness.agent.model', 'grok-test');
    $this->replies = receiptXaiReplies([['weather', ['city' => 'Paris']], ['weather', ['city' => 'Rome']]]);

    // xAI numbers the calls of each reply afresh. Prism gives each repeated
    // call an id of its own before the harness sees the step.
    expect(receiptFailure(fn () => receiptSession()->send('Weather?')))->toBeNull()
        ->and($this->ran)->toBe(['weather:Paris', 'weather:Rome']);
    $ids = receiptXaiIds();
    expect(array_merge(...array_column(receiptRows(), 3)))->toBe($ids)
        ->and(array_values(array_column($this->requests[1]['messages'], 'tool_call_id')))->toBe($ids)
        ->and(array_slice(receiptRows(), -1))->toBe([['assistant', 'Done.', [], []]]);
});

it('keeps an xAI step that shares an id with a gated call under ids of its own, runs no gated call without an approval, and the next send works', function (array $calls): void {
    config()->set('prism-harness.agent.provider', 'xai');
    config()->set('prism-harness.agent.model', 'grok-test');
    $this->replies = receiptXaiReplies($calls);

    expect(receiptFailure(fn () => receiptSession()->send('Weather?')))->toBeNull();
    receiptXaiParked($calls, $this->ran);

    $this->replies = [receiptXaiReplies([])[1]];
    expect(receiptSession()->send('Again?')->text())->toBe('Done.')
        ->and(array_values(array_filter($this->ran, fn (string $run): bool => str_starts_with($run, 'translate:'))))->toBe([]);
})->with([
    'a gated and an ungated call' => [[['weather', ['city' => 'Paris']], ['translate', ['text' => 'Hello']]]],
    'two gated calls' => [[['translate', ['text' => 'Hello']], ['translate', ['text' => 'Bye']]]],
]);

dataset('content naming other calls', [
    'an Anthropic step whose content holds another call\'s result' => ['anthropic', fn (): array => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'translate', 'input' => ['text' => 'Hello']],
            ['type' => 'tool_result', 'tool_use_id' => 'toolu_9', 'content' => 'Bonjour']],
        'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]],
]);

it('refuses a step whose provider content names calls other than its own when it is received: nothing is stored, nothing runs, and the next send works', function (string $provider, Closure $reply): void {
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'anthropic' ? 'claude-test' : 'gpt-4o');
    $this->replies = [$reply()];

    expect(receiptFailure(fn () => receiptSession()->send('Translate it.')))->toBe('unreplayable_stored_content')
        ->and($this->ran)->toBe([])
        ->and(receiptRows())->toBe([]);

    $this->replies = [$provider === 'anthropic'
        ? ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'content' => [['type' => 'text', 'text' => 'Done.']],
            'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]
        : receiptText()];
    $before = count($this->requests);
    expect(receiptSession()->send('Again?')->text())->toBe('Done.')
        ->and(receiptRows())->toBe([['user', 'Again?', [], []], ['assistant', 'Done.', [], []]])
        ->and(json_encode(array_slice($this->requests, $before)))->not->toContain('Translate it.');
})->with('content naming other calls');

it('keeps an OpenAI step whose output holds another call\'s output, and never sends that output', function (): void {
    // Core replays only an output item it can send back as the step's own.
    $step = receiptStep([['fc_1', 'call_1', 'translate', ['text' => 'Hello']]]);
    $this->replies = [[...$step, 'output' => [...$step['output'], ['id' => 'fco_9', 'type' => 'function_call_output', 'call_id' => 'call_9', 'output' => 'Bonjour']]]];

    expect(receiptFailure(fn () => receiptSession()->send('Translate it.')))->toBeNull()
        ->and($this->ran)->toBe([]);

    $before = count($this->requests);
    receiptSession()->send('Again?');
    expect(json_encode(array_slice($this->requests, $before)))->not->toContain('call_9')
        ->and($this->ran)->toBe([]);
});

it('keeps a streamed xAI step of ungated calls that share an id, gives each call an id of its own and runs each once', function (): void {
    config()->set('prism-harness.agent.provider', 'xai');
    config()->set('prism-harness.agent.model', 'grok-test');
    $this->replies = receiptXaiReplies([['weather', ['city' => 'Paris']], ['weather', ['city' => 'Rome']]]);

    expect(receiptFailure(fn () => receiptEntries()['stream'](receiptSession(), 'Weather?')))->toBeNull()
        ->and($this->ran)->toBe(['weather:Paris', 'weather:Rome']);
    $ids = receiptXaiIds();
    expect(array_merge(...array_column(receiptRows(), 3)))->toBe($ids)
        ->and(array_values(array_column($this->requests[1]['messages'], 'tool_call_id')))->toBe($ids)
        ->and(array_slice(receiptRows(), -1))->toBe([['assistant', 'Done.', [], []]]);
});

it('keeps a streamed xAI step that shares an id with a gated call under ids of its own, runs no gated call without an approval, and the next send works', function (array $calls): void {
    config()->set('prism-harness.agent.provider', 'xai');
    config()->set('prism-harness.agent.model', 'grok-test');
    $this->replies = receiptXaiReplies($calls);

    expect(receiptFailure(fn () => receiptEntries()['stream'](receiptSession(), 'Weather?')))->toBeNull();
    receiptXaiParked($calls, $this->ran);

    $this->replies = [receiptXaiReplies([])[1]];
    expect(receiptSession()->send('Again?')->text())->toBe('Done.')
        ->and(array_values(array_filter($this->ran, fn (string $run): bool => str_starts_with($run, 'translate:'))))->toBe([]);
})->with([
    'a gated and an ungated call' => [[['weather', ['city' => 'Paris']], ['translate', ['text' => 'Hello']]]],
    'an ungated and a gated call' => [[['translate', ['text' => 'Hello']], ['weather', ['city' => 'Paris']]]],
    'two gated calls' => [[['translate', ['text' => 'Hello']], ['translate', ['text' => 'Bye']]]],
]);

it('marks a stored xAI step of ungated calls that share an id when recovering, and the next request is sent without it', function (): void {
    config()->set('prism-harness.agent.provider', 'xai');
    config()->set('prism-harness.agent.model', 'grok-test');
    $toolCalls = [new ToolCall('0', 'weather', ['city' => 'Paris']), new ToolCall('0', 'weather', ['city' => 'Rome'])];
    $session = receiptSession();
    $session->thread()->storedMessages()->create(['position' => 1, 'type' => 'user', 'payload' => ['content' => 'Weather?', 'additional_content' => []]]);
    $session->thread()->storedMessages()->create(['position' => 2, 'type' => MessageMapper::TYPE_ASSISTANT, 'payload' => MessageMapper::toArray(new AssistantMessage('', $toolCalls))]);
    $session->thread()->storedMessages()->create(['position' => 3, 'type' => MessageMapper::TYPE_TOOL_RESULT, 'payload' => MessageMapper::toArray(new ToolResultMessage(
        array_map(fn (ToolCall $call): ToolResult => new ToolResult($call->id, $call->name, $call->arguments(), 'Sunny'), $toolCalls),
    ))]);

    expect(array_column(app(PrismHarness::class)->recoverRepeatedIdSteps(receiptSession()->thread()), 'position'))->toBe([2]);

    $this->replies = [receiptXaiReplies([])[1]];
    receiptSession()->send('Again?');
    $messages = end($this->requests)['messages'];
    expect(array_map(fn (array $m): string => $m['role'].':'.implode(',', array_column($m['tool_calls'] ?? [], 'id')).':'.($m['tool_call_id'] ?? ''), $messages))
        ->toBe(['system::', 'user::', 'user::'])
        ->and($this->ran)->toBe([]);
});

dataset('exemption rows', [
    'xAI, ungated calls sharing an id' => ['xai', [['weather', ['city' => 'Paris']], ['weather', ['city' => 'Rome']]]],
    'xAI, a gated and an ungated call sharing an id' => ['xai', [['weather', ['city' => 'Paris']], ['translate', ['text' => 'Hello']]]],
    'xAI, gated calls sharing an id' => ['xai', [['translate', ['text' => 'Hello']], ['translate', ['text' => 'Bye']]]],
    'OpenAI, ungated calls sharing an id' => ['openai', [['weather', ['city' => 'Paris']], ['weather', ['city' => 'Rome']]]],
]);

it('marks every stored step whose calls share an id when recovering, and keeps at receipt only one of xAI, whose calls get ids of their own', function (string $provider, array $calls): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'xai' ? 'grok-test' : 'gpt-4o');
    // At receipt.
    $this->replies = $provider === 'xai' ? receiptXaiReplies($calls)
        : [receiptStep(array_map(fn (array $call, int $i): array => ['fc_'.$i, 'call_1', $call[0], $call[1]], $calls, array_keys($calls)))];
    $kept = receiptFailure(fn () => receiptSession()->send('Weather?')) === null;
    DB::table('harness_thread_messages')->delete();

    // The same step as a release before the receipt check stored it: each
    // gated call asked approval, each ungated call has its result.
    $toolCalls = array_map(fn (array $call, int $i): ToolCall => new ToolCall($provider === 'xai' ? '0' : 'fc_'.$i, $call[0], $call[1], $provider === 'xai' ? null : 'call_1'), $calls, array_keys($calls));
    $requests = [];
    $results = [];
    foreach ($toolCalls as $i => $call) {
        if ($call->name === 'translate') {
            $requests[] = new ToolApprovalRequest('apr_'.$i, $call->id, ToolApprovalRequest::ARGUMENTS_AS_SENT);
        } else {
            $results[] = new ToolResult($call->id, $call->name, $call->arguments(), 'Sunny', $call->resultId);
        }
    }
    $session = receiptSession();
    $session->thread()->storedMessages()->create(['position' => 1, 'type' => 'user', 'payload' => ['content' => 'Weather?', 'additional_content' => []]]);
    $session->thread()->storedMessages()->create(['position' => 2, 'type' => MessageMapper::TYPE_ASSISTANT, 'payload' => MessageMapper::toArray(new AssistantMessage('', $toolCalls, [], $requests))]);
    if ($results !== []) {
        $session->thread()->storedMessages()->create(['position' => 3, 'type' => MessageMapper::TYPE_TOOL_RESULT, 'payload' => MessageMapper::toArray(new ToolResultMessage($results))]);
    }
    $left = app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread(), dryRun: true) === [];

    // Received, each repeated call of an xAI step has an id of its own. Stored
    // by an earlier release, the calls still share one, and the step is marked.
    expect($kept)->toBe($provider === 'xai')
        ->and($left)->toBeFalse();
})->with('exemption rows');

it('takes a sent step whose OpenAI function call carries no call id under the id of its item, runs no gated call, and the next send works', function (string $entry): void {
    $reply = receiptStep([['fc_1', 'call_1', 'weather', ['city' => 'Paris']], ['fc_2', 'call_2', 'translate', ['text' => 'Hello']]]);
    unset($reply['output'][1]['call_id']);
    $this->replies = [$reply];

    // A structured turn that stops for an approval has no document to give.
    expect(receiptFailure(fn () => receiptEntries()[$entry](receiptSession(), 'Weather?')))->toBe($entry === 'sendStructured' ? 'structured_unreadable' : null)
        ->and($this->ran)->toBe(['weather:Paris'])
        ->and(receiptRows()[1][2])->toBe(['fc_1|call_1', 'fc_2|fc_2']);

    $before = count($this->requests);
    expect(receiptEntries()[$entry](receiptSession(), 'Again?'))->toBe($entry === 'sendStructured' ? '{"text":"Done."}' : 'Done.')
        ->and($this->ran)->toBe(['weather:Paris'])
        ->and(array_values(array_filter(receiptWireItems($this->requests, $before), fn (string $item): bool => str_starts_with($item, 'function_call'))))->toEqualCanonicalizing(
            ['function_call::call_1', 'function_call::fc_2', 'function_call_output::call_1', 'function_call_output::fc_2']);
})->with('sent entries');

dataset('calls the client would run', [
    'a custom tool call' => [['id' => 'ctc_1', 'type' => 'custom_tool_call', 'status' => 'completed', 'call_id' => 'call_7', 'name' => 'translate', 'input' => 'Hello']],
    'a computer call' => [['id' => 'cu_1', 'type' => 'computer_call', 'status' => 'completed', 'call_id' => 'call_7', 'action' => ['type' => 'click', 'x' => 1, 'y' => 1], 'pending_safety_checks' => []]],
    'a local shell call' => [['id' => 'ls_1', 'type' => 'local_shell_call', 'status' => 'completed', 'call_id' => 'call_7', 'action' => ['type' => 'exec', 'command' => ['ls'], 'env' => []]]],
]);

dataset('results the client would answer', [
    'a function call output naming the step call' => [['type' => 'function_call_output', 'call_id' => 'call_2', 'output' => 'Bonjour']],
    'a function call output naming another call' => [['type' => 'function_call_output', 'call_id' => 'call_9', 'output' => 'Bonjour']],
    'a custom tool call output' => [['type' => 'custom_tool_call_output', 'call_id' => 'call_7', 'output' => 'Bonjour']],
]);

// Core keeps a provider tool call beside a received step's content, so a
// call the client would run is judged by the shared list of stored item
// kinds and refused.
it('refuses with a code a step whose provider content holds a call the client would run that is no call of it, and stores nothing', function (array $item): void {
    $reply = receiptStep([['fc_2', 'call_2', 'translate', ['text' => 'Hello']]]);
    $reply['output'][] = $item;
    $this->replies = [$reply];

    expect(receiptFailure(fn () => receiptSession()->send('Translate?')))->toBe('unreplayable_stored_content')
        ->and($this->ran)->toBe([])
        ->and(receiptRows())->toBe([]);
})->with('calls the client would run');

it('refuses with a code an answer whose provider content holds a call the client would run, and stores nothing', function (array $item): void {
    $this->replies = [['id' => 'resp_a', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => receiptUsage(),
        'output' => [['id' => 'msg_a', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]], $item]]];

    expect(receiptFailure(fn () => receiptSession()->send('Hello?')))->toBe('unreplayable_stored_content')
        ->and(receiptRows())->toBe([]);
})->with('calls the client would run');

// Core keeps only the output items it replays as a received step's content,
// so a result the client would answer is never stored or sent back.
it('stores and sends back no result of a received step that the client would answer, and runs nothing for it', function (array $item, string $entry): void {
    $reply = receiptStep([['fc_2', 'call_2', 'translate', ['text' => 'Hello']]]);
    $reply['output'][] = $item;
    $this->replies = [$reply];

    receiptFailure(fn () => receiptEntries()[$entry](receiptSession(), 'Translate?'));

    expect($this->ran)->toBe([])
        ->and(DB::table('harness_thread_messages')->pluck('payload')->implode("\n"))->not->toContain($item['type'])
        ->and(json_encode($this->requests))->not->toContain($item['type']);
})->with('results the client would answer', 'sent entries');
