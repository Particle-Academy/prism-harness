<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Structured\PendingRequest as StructuredPendingRequest;
use Prism\Prism\Text\PendingRequest as TextPendingRequest;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// On every format that pairs a result with its call by an id (OpenAI's
// Responses and Chat Completions, Anthropic's tool_use), a call id names one
// call of the conversation. A provider step whose call reuses an earlier
// step's call id is refused when the harness receives it, before any of its
// calls runs, with nothing stored; one already stored is recovered before it
// is sent; a host step reusing a call id, of an earlier step or of a call
// still running, is refused with nothing recorded; and each result is sent
// next to its own step. Every assertion reads the provider request bodies,
// the calls that ran, or the stored rows.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'clock']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $this->ran = [];
    $this->bodies = [];
    $this->script = [];
    $this->inHandler = null;
    $this->structured = false;
    $ran = &$this->ran;
    $hook = &$this->inHandler;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, &$hook): string {
                $ran[] = "weather {$city}";
                if ($hook instanceof Closure) {
                    $hook($city);
                }

                return "Sunny in {$city}";
            }),
        (new Tool)->as('clock')->for('Clock.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, &$hook): string {
                $ran[] = "clock {$city}";
                if ($hook instanceof Closure) {
                    $hook($city);
                }

                return "Noon in {$city}";
            }),
    ]);
    $bodies = &$this->bodies;
    $script = &$this->script;
    Http::fake(function (Request $request) use (&$bodies, &$script) {
        $bodies[] = json_decode((string) $request->body(), true);
        $calls = array_shift($script) ?? [];

        $sent = json_decode((string) $request->body(), true);
        // A structured request is answered with a document.
        $reply = reuseReply(reuseCurrentFormat(), $calls, $this->structured ? '{"text":"Done."}' : 'Done.');
        if (($sent['stream'] ?? false) === true) {
            return Http::response(reuseSse(reuseCurrentFormat(), $reply), 200, ['Content-Type' => 'text/event-stream']);
        }

        return Http::response($reply);
    });
});

dataset('id-paired formats', [
    'OpenAI Responses' => ['responses'],
    'OpenAI Chat Completions' => ['chat'],
    'Anthropic' => ['anthropic'],
]);

dataset('per-step id-paired formats', [
    'OpenAI Chat Completions' => ['chat'],
    'Anthropic' => ['anthropic'],
]);

function reuseFormat(string $format): void
{
    $anthropic = $format === 'anthropic';
    config()->set('prism-harness.agent.provider', $anthropic ? 'anthropic' : 'openai');
    config()->set('prism-harness.agent.model', $anthropic ? 'claude-sonnet-5-5' : 'gpt-4o');
    config()->set('prism.providers.openai.api_format', $format === 'chat' ? 'chat_completions' : 'responses');
}

function reuseCurrentFormat(): string
{
    if (config('prism-harness.agent.provider') === 'anthropic') {
        return 'anthropic';
    }

    return config('prism.providers.openai.api_format') === 'chat_completions' ? 'chat' : 'responses';
}

/**
 * A provider reply in `$format`: a step calling each of `$calls` (an id, a
 * tool, a city), or a final answer when there are none.
 *
 * @param  list<array{0: string, 1: string, 2: string}>  $calls
 * @return array<string, mixed>
 */
function reuseReply(string $format, array $calls, string $answer = 'Done.'): array
{
    if ($format === 'anthropic') {
        $content = $calls === [] ? [['type' => 'text', 'text' => $answer]]
            : array_map(fn (array $c): array => ['type' => 'tool_use', 'id' => $c[0], 'name' => $c[1], 'input' => ['city' => $c[2]]], $calls);

        return ['id' => 'msg_r', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => $content,
            'stop_reason' => $calls === [] ? 'end_turn' : 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    }
    if ($format === 'chat') {
        $message = ['role' => 'assistant', 'content' => $calls === [] ? $answer : null];
        if ($calls !== []) {
            $message['tool_calls'] = array_map(fn (array $c): array => ['id' => $c[0], 'type' => 'function',
                'function' => ['name' => $c[1], 'arguments' => json_encode(['city' => $c[2]])]], $calls);
        }

        return ['id' => 'chat_r', 'object' => 'chat.completion', 'model' => 'gpt-4o',
            'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $calls === [] ? 'stop' : 'tool_calls']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]];
    }
    $output = $calls === []
        ? [['id' => 'msg_r', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $answer, 'annotations' => []]]]]
        : array_map(fn (array $c): array => ['id' => $c[0], 'type' => 'function_call', 'status' => 'completed',
            'arguments' => json_encode(['city' => $c[2]]), 'call_id' => $c[0], 'name' => $c[1]], $calls);

    return ['id' => 'resp_r', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output,
        'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]];
}

/**
 * `$reply` (see reuseReply()) as the provider streams it.
 *
 * @param  array<string, mixed>  $reply
 */
function reuseSse(string $format, array $reply): string
{
    $line = fn (array $data, ?string $event = null): string => ($event === null ? '' : 'event: '.$event.chr(10)).'data: '.json_encode($data).chr(10).chr(10);
    if ($format === 'chat') {
        $message = $reply['choices'][0]['message'];
        $chunk = ['id' => 'chat_r', 'object' => 'chat.completion.chunk', 'created' => 1, 'model' => 'gpt-4o'];
        if (isset($message['tool_calls'])) {
            $message['tool_calls'] = array_map(fn (array $call, int $index): array => ['index' => $index, ...$call], $message['tool_calls'], array_keys($message['tool_calls']));
        }

        return $line([...$chunk, 'choices' => [['index' => 0, 'delta' => $message, 'finish_reason' => null]]])
            .$line([...$chunk, 'choices' => [['index' => 0, 'delta' => (object) [], 'finish_reason' => $reply['choices'][0]['finish_reason']]]])
            .$line([...$chunk, 'choices' => [], 'usage' => $reply['usage']]).'data: [DONE]'.chr(10).chr(10);
    }
    if ($format === 'anthropic') {
        $events = [['message_start', ['message' => [...$reply, 'content' => [], 'stop_reason' => null]]]];
        foreach ($reply['content'] as $index => $block) {
            $tool = $block['type'] === 'tool_use';
            $events[] = ['content_block_start', ['index' => $index, 'content_block' => $tool ? [...$block, 'input' => (object) []] : ['type' => 'text', 'text' => '']]];
            $events[] = ['content_block_delta', ['index' => $index, 'delta' => $tool
                ? ['type' => 'input_json_delta', 'partial_json' => json_encode($block['input'])] : ['type' => 'text_delta', 'text' => $block['text']]]];
            $events[] = ['content_block_stop', ['index' => $index]];
        }
        $events[] = ['message_delta', ['delta' => ['stop_reason' => $reply['stop_reason'], 'stop_sequence' => null], 'usage' => ['output_tokens' => 1]]];
        $events[] = ['message_stop', []];

        return implode('', array_map(fn (array $event): string => $line(['type' => $event[0], ...$event[1]], $event[0]), $events));
    }
    $events = [['type' => 'response.created', 'response' => [...$reply, 'status' => 'in_progress', 'output' => []]]];
    foreach ($reply['output'] as $index => $item) {
        $call = $item['type'] === 'function_call';
        $events[] = ['type' => 'response.output_item.added', 'output_index' => $index, 'item' => [...$item, 'status' => 'in_progress', ...($call ? ['arguments' => ''] : ['content' => []])]];
        $events[] = $call
            ? ['type' => 'response.function_call_arguments.done', 'output_index' => $index, 'item_id' => $item['id'], 'arguments' => $item['arguments']]
            : ['type' => 'response.output_text.delta', 'output_index' => $index, 'item_id' => $item['id'], 'content_index' => 0, 'delta' => $item['content'][0]['text']];
        $events[] = ['type' => 'response.output_item.done', 'output_index' => $index, 'item' => $item];
    }
    $events[] = ['type' => 'response.completed', 'response' => $reply];

    return implode('', array_map(fn (array $event): string => $line($event, $event['type']), $events));
}

/** One turn, sent, structured or streamed; its text. */
function reuseTurn(string $entry, string $prompt): string
{
    if ($entry === 'send') {
        return reuseSession()->send($prompt)->text();
    }
    if ($entry === 'sendStructured') {
        test()->structured = true;
        try {
            return reuseSession()->sendStructured($prompt, new ObjectSchema('answer', 'The answer', [new StringSchema('text', 'Text')], ['text']))->text();
        } finally {
            test()->structured = false;
        }
    }
    $text = '';
    foreach (reuseSession()->stream($prompt) as $event) {
        $text .= $event instanceof TextDeltaEvent ? $event->delta : '';
    }

    return $text;
}

/** Whether the installed core hands a sent step over before it runs any of its calls. */
function reuseCoreAdmitsSteps(): bool
{
    return method_exists(TextPendingRequest::class, 'withStepAdmission') && method_exists(StructuredPendingRequest::class, 'withStepAdmission');
}

/** The refusal of a provider step that reuses an earlier step's call id. */
function reuseRefusal(): array
{
    return ['duplicate_tool_call_id', 'A provider step reuses an id of an earlier step\'s call, so the run ended there.'];
}

/** The next send works, and sends the earlier step's call once and nothing of the refused step. */
function expectReuseNextSend(object $test): void
{
    $sent = count($test->bodies);
    expect(reuseSession()->send('Thanks.')->text())->toBe('Done.');
    $after = array_slice($test->bodies, $sent);
    expect(array_map(fn (array $body): array => reuseCallIds($body), $after))->toBe([['x1']])
        ->and(json_encode($after))->not->toContain('Berlin');
}

function reuseSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return list<array<string, mixed>> every stored row, every column, in position order */
function reuseRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('thread_id')->orderBy('position')->get()->map(fn ($row): array => (array) $row)->all();
}

/** @return array{0: string, 1: string}|null the code and message `$turn` failed with */
function reuseFailure(Closure $turn): ?array
{
    try {
        $turn();
    } catch (Throwable $e) {
        return [$e instanceof HasErrorCode ? $e->code() : $e::class, $e->getMessage()];
    }

    return null;
}

/**
 * A request body as its turns, read from the wire format: each step as
 * ['calls', [id => text]] (the call's city) and each group of results as
 * ['results', [id => text]] (the result's output), in the order sent, and
 * anything else as ['other', []].
 *
 * @param  array<string, mixed>  $body
 * @return list<array{0: string, 1: array<string, string>}>
 */
function reuseTurns(array $body): array
{
    $turns = [];
    $fresh = true;
    $push = function (string $kind, string $id, string $text) use (&$turns, &$fresh): void {
        $last = count($turns) - 1;
        if (! $fresh && $last >= 0 && $turns[$last][0] === $kind && ! array_key_exists($id, $turns[$last][1])) {
            $turns[$last][1][$id] = $text;

            return;
        }
        $turns[] = [$kind, [$id => $text]];
        $fresh = false;
    };
    $other = function () use (&$turns, &$fresh): void {
        $turns[] = ['other', []];
        $fresh = true;
    };
    foreach ($body['input'] ?? [] as $item) {
        match ($item['type'] ?? null) {
            'function_call' => $push('calls', (string) ($item['call_id'] ?? ''), (string) (json_decode((string) ($item['arguments'] ?? '{}'), true)['city'] ?? '')),
            'function_call_output' => $push('results', (string) ($item['call_id'] ?? ''), (string) ($item['output'] ?? '')),
            default => $other(),
        };
    }
    foreach ($body['messages'] ?? [] as $message) {
        if (($message['role'] ?? null) === 'tool') {
            $push('results', (string) ($message['tool_call_id'] ?? ''), (string) ($message['content'] ?? ''));

            continue;
        }
        // Each other message starts a turn of its own.
        $fresh = true;
        $content = $message['content'] ?? null;
        if ((is_string($content) && $content !== '') || (is_array($content) && array_filter($content, fn (array $block): bool => ! in_array($block['type'] ?? null, ['tool_use', 'tool_result'], true)) !== [])) {
            $other();
        }
        foreach ($message['tool_calls'] ?? [] as $call) {
            $push('calls', (string) ($call['id'] ?? ''), (string) (json_decode((string) ($call['function']['arguments'] ?? '{}'), true)['city'] ?? ''));
        }
        foreach (is_array($content) ? $content : [] as $block) {
            if (($block['type'] ?? null) === 'tool_use') {
                $push('calls', (string) ($block['id'] ?? ''), (string) ($block['input']['city'] ?? ''));
            }
            if (($block['type'] ?? null) === 'tool_result') {
                $result = $block['content'] ?? '';
                $push('results', (string) ($block['tool_use_id'] ?? ''), is_string($result) ? $result : (string) json_encode($result));
            }
        }
    }

    return $turns;
}

/** @return list<string> each call id a request body sends a call under, as often as it is sent */
function reuseCallIds(array $body): array
{
    $ids = [];
    foreach (reuseTurns($body) as [$kind, $entries]) {
        if ($kind === 'calls') {
            array_push($ids, ...array_map('strval', array_keys($entries)));
        }
    }

    return $ids;
}

// Core's structured Chat Completions handler reads no tool call from a reply,
// so no step of it holds one.
dataset('sent turns', [
    'OpenAI Responses, sent' => ['responses', 'send'],
    'OpenAI Responses, structured' => ['responses', 'sendStructured'],
    'OpenAI Chat Completions, sent' => ['chat', 'send'],
    'Anthropic, sent' => ['anthropic', 'send'],
    'Anthropic, structured' => ['anthropic', 'sendStructured'],
]);

dataset('every turn', [
    'OpenAI Responses, sent' => ['responses', 'send'],
    'OpenAI Responses, structured' => ['responses', 'sendStructured'],
    'OpenAI Chat Completions, sent' => ['chat', 'send'],
    'Anthropic, sent' => ['anthropic', 'send'],
    'Anthropic, structured' => ['anthropic', 'sendStructured'],
    'OpenAI Responses, streamed' => ['responses', 'stream'],
    'OpenAI Chat Completions, streamed' => ['chat', 'stream'],
    'Anthropic, streamed' => ['anthropic', 'stream'],
]);

dataset('streamed turns', [
    'OpenAI Responses, streamed' => ['responses', 'stream'],
    'OpenAI Chat Completions, streamed' => ['chat', 'stream'],
    'Anthropic, streamed' => ['anthropic', 'stream'],
]);

const REUSE_OLDER_CORE = 'the installed core hands a sent step over only once its ungated calls have run (no withStepAdmission())';

it('refuses a provider step whose call reuses an earlier step\'s call id before any of its calls runs, storing nothing, and the next send works', function (string $format, string $entry): void {
    if ($entry !== 'stream' && ! reuseCoreAdmitsSteps()) {
        $this->markTestSkipped(REUSE_OLDER_CORE);
    }
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], [], [['x1', 'clock', 'Berlin']], []];
    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    $before = reuseRows();

    $failure = reuseFailure(fn () => reuseTurn($entry, 'And in Berlin?'));

    expect($failure)->toBe(reuseRefusal())
        ->and($this->ran)->toBe(['clock Paris'])
        ->and(reuseRows())->toBe($before);
    expectReuseNextSend($this);
})->with('every turn');

it('runs no call of a streamed step when one of them reuses an earlier step\'s call id, also not the call beside it that needs no approval', function (string $format, string $entry, bool $first): void {
    reuseFormat($format);
    $step = [['x1', 'clock', 'Berlin'], ['x2', 'clock', 'Rome']];
    $this->script = [[['x1', 'clock', 'Paris']], [], $first ? $step : array_reverse($step), []];
    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    $before = reuseRows();

    $failure = reuseFailure(fn () => reuseTurn($entry, 'And elsewhere?'));

    expect($failure)->toBe(reuseRefusal())
        ->and($this->ran)->toBe(['clock Paris'])
        ->and(reuseRows())->toBe($before);
    expectReuseNextSend($this);
})->with('streamed turns')->with(['the reused id first' => [true], 'the reused id last' => [false]]);

it('refuses a sent step whose ungated call reuses an earlier step\'s call id only after that call has run, on a core without step admission, storing nothing, and the next send works', function (string $format, string $entry): void {
    if (reuseCoreAdmitsSteps()) {
        $this->markTestSkipped('the installed core hands a sent step over before any of its calls runs');
    }
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], [], [['x1', 'clock', 'Berlin']], []];
    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    $before = reuseRows();

    $failure = reuseFailure(fn () => reuseTurn($entry, 'And in Berlin?'));

    // The reused call DID run: the step is refused after it.
    expect($this->ran)->toBe(['clock Paris', 'clock Berlin'])
        ->and($failure)->toBe(reuseRefusal())
        ->and(reuseRows())->toBe($before);
    expectReuseNextSend($this);
})->with('sent turns');

it('never runs a gated call that reuses an earlier step\'s call id, stores nothing of its step, and the next send works', function (string $format, string $entry): void {
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], [], [['x1', 'weather', 'Berlin']], []];
    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    $before = reuseRows();

    $failure = reuseFailure(fn () => reuseTurn($entry, 'And in Berlin?'));

    expect($failure)->toBe(reuseRefusal())
        ->and($this->ran)->toBe(['clock Paris'])
        ->and(reuseRows())->toBe($before);
    expectReuseNextSend($this);
})->with('every turn');

it('refuses a provider step that repeats an id within itself as that, also when an earlier step\'s call holds the id', function (string $format, string $entry): void {
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], [], [['x1', 'clock', 'Berlin'], ['x1', 'clock', 'Bern']], []];
    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    $before = reuseRows();

    $failure = reuseFailure(fn () => reuseTurn($entry, 'And in Berlin?'));

    // On Responses Prism refuses the streamed step itself: "A refusal that
    // Prism itself raises reaches you as `InvalidToolCallId` or
    // `UnreplayableStoredContent`, with Prism's code."
    $message = $format === 'responses'
        ? 'Core refused to send a step of the conversation back to the provider, so the run ended there.'
        : 'A provider step gave two of its tool calls the same id, so the run ended there.';
    expect($failure)->toBe(['duplicate_tool_call_id', $message])
        ->and($this->ran)->toBe(['clock Paris'])
        ->and(reuseRows())->toBe($before);
    expectReuseNextSend($this);
})->with('streamed turns');

it('keeps a provider step whose call has no id under an id of its own, runs nothing without an approval, and the next send works', function (string $format, string $entry): void {
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], [], [['', 'weather', 'Berlin']], []];
    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    $before = reuseRows();

    $failure = reuseFailure(fn () => reuseTurn($entry, 'And in Berlin?'));

    // "On Anthropic and on the Chat Completions formats Prism gives such a call
    // an id of its own before the harness sees it, and the step is kept." The
    // tool needs an approval, so the call waits.
    expect($failure)->toBeNull()
        ->and($this->ran)->toBe(['clock Paris'])
        ->and(count(reuseRows()))->toBeGreaterThan(count($before));
    expect(reuseSession()->send('Thanks.')->text())->toBe('Done.');
    $ids = reuseCallIds($this->bodies[array_key_last($this->bodies)]);
    expect($ids)->toHaveCount(2)
        ->and($ids[0])->toBe('x1')
        ->and(trim($ids[1]))->not->toBe('')
        ->and($ids[1])->not->toBe('x1')
        ->and($this->ran)->toBe(['clock Paris']);
})->with([
    'OpenAI Chat Completions, sent' => ['chat', 'send'],
    'Anthropic, sent' => ['anthropic', 'send'],
    'Anthropic, streamed' => ['anthropic', 'stream'],
]);

it('recovers a stored step whose call reuses an earlier step\'s call id before it is sent: each call id is sent once, its call ends not run, and the conversation continues', function (string $format): void {
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], []];
    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    // The step as an earlier release that accepted it stored it.
    $thread = reuseSession()->thread();
    DB::table('harness_thread_messages')->insert([
        'thread_id' => $thread->getKey(),
        'position' => (int) $thread->storedMessages()->max('position') + 1,
        'type' => MessageMapper::TYPE_ASSISTANT,
        'payload' => json_encode(MessageMapper::toArray(new AssistantMessage('', [new ToolCall('x1', 'weather', ['city' => 'Oslo'])],
            [Thread::HOST_ROW => true], [new ToolApprovalRequest('apr_reused', 'x1')])), JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $sent = count($this->bodies);

    // An approval of a call that uses the id of an earlier step's call again
    // throws ApprovalNotPending.
    expect(fn () => reuseSession()->decide([new ToolApprovalResponse('apr_reused', true)]))->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe(['clock Paris']);
    expect(reuseSession()->send('And tomorrow?')->text())->toBe('Done.');

    $after = array_slice($this->bodies, $sent);
    expect($after)->not->toBe([])
        ->and($this->ran)->toBe(['clock Paris'])
        ->and(array_map(fn (array $body): array => reuseCallIds($body), $after))->each->toBe(['x1'])
        ->and(json_encode($after))->not->toContain('Oslo');
})->with('per-step id-paired formats');

it('marks a stored step whose call reuses an earlier step\'s call id when recovery runs, and ends the call of a step the application recorded as possibly run', function (string $format): void {
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], []];
    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    $thread = reuseSession()->thread();
    DB::table('harness_thread_messages')->insert([
        'thread_id' => $thread->getKey(),
        'position' => (int) $thread->storedMessages()->max('position') + 1,
        'type' => MessageMapper::TYPE_ASSISTANT,
        'payload' => json_encode(MessageMapper::toArray(new AssistantMessage('', [new ToolCall('x1', 'weather', ['city' => 'Oslo'])],
            [Thread::HOST_ROW => true], [new ToolApprovalRequest('apr_reused', 'x1')])), JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $at = (int) $thread->storedMessages()->max('position');

    $marked = app(PrismHarness::class)->recoverRepeatedIdSteps(reuseSession()->thread());

    $rows = DB::table('harness_thread_messages')->where('position', '>', $at)->orderBy('position')->get();
    $recovery = json_decode((string) ($rows[0]->payload ?? '[]'), true);
    expect(array_column($marked, 'position'))->toBe([$at])
        ->and(count($rows))->toBe(1)
        ->and($recovery['unreplayable']['reason'] ?? null)->toBe('repeated_call_id')
        ->and(array_map(fn (array $entry): array => [$entry['tool_call_id'], $entry['result']], $recovery['tool_results'] ?? []))
        ->toBe([['x1', 'Tool call has no stored result, it may have run']]);
})->with('id-paired formats');

it('refuses a host step whose call reuses an earlier step\'s call id, and the store is byte-equal', function (string $format): void {
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], []];
    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    $before = reuseRows();

    $failure = reuseFailure(fn () => reuseSession()->thread()->record([new AssistantMessage('', [new ToolCall('x1', 'weather', ['city' => 'Oslo'])])]));

    expect($failure)->toBe(['duplicate_tool_call_id', 'A recorded step reuses an id of an earlier step\'s call, so nothing was recorded.'])
        ->and(reuseRows())->toBe($before);
})->with('per-step id-paired formats');

it('refuses a host step recorded while a call runs whose call reuses that call\'s id, the store is byte-equal, and the next send works', function (string $format, string $entry): void {
    if ($entry !== 'stream' && ! reuseCoreAdmitsSteps()) {
        $this->markTestSkipped(REUSE_OLDER_CORE);
    }
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], []];
    $seen = [];
    $this->inHandler = function () use (&$seen): void {
        $before = reuseRows();
        $failure = reuseFailure(fn () => reuseSession()->thread()->record([new AssistantMessage('', [new ToolCall('x1', 'weather', ['city' => 'Oslo'])])]));
        $seen = [$failure, reuseRows() === $before];
    };

    expect(reuseTurn($entry, 'Time in Paris?'))->toBe('Done.')
        ->and($seen)->toBe([['duplicate_tool_call_id', 'A recorded step reuses the id of a call that is still running, so nothing was recorded.'], true])
        ->and(json_encode($this->bodies))->not->toContain('Oslo');
    expectReuseNextSend($this);
})->with('id-paired formats')->with(['send', 'stream']);

it('ends a sent turn whose running call\'s id a host step took, on a core without step admission: nothing of the turn is stored, no request sends two calls under one id, and the next send works', function (string $format): void {
    if (reuseCoreAdmitsSteps()) {
        $this->markTestSkipped('the installed core hands a sent step over before any of its calls runs');
    }
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], [], []];
    $recorded = null;
    $this->inHandler = function () use (&$recorded): void {
        reuseSession()->thread()->record([
            new AssistantMessage('', [new ToolCall('x1', 'weather', ['city' => 'Oslo'], 'x1')]),
            new ToolResultMessage([new ToolResult('x1', 'weather', ['city' => 'Oslo'], 'HOST_RESULT', 'x1')]),
        ]);
        $recorded = reuseRows();
    };

    expect(reuseFailure(fn () => reuseTurn('send', 'Time in Paris?')))->toBe(reuseRefusal())
        ->and($this->ran)->toBe(['clock Paris'])
        ->and($recorded)->toHaveCount(2)
        ->and(reuseRows())->toBe($recorded);
    $this->inHandler = null;
    $sent = count($this->bodies);
    expect(reuseSession()->send('Thanks.')->text())->toBe('Done.');
    foreach ($this->bodies as $body) {
        expect(count(reuseCallIds($body)))->toBe(count(array_unique(reuseCallIds($body))));
    }
    // The host's step is sent with its own result, and nothing of the turn.
    $after = array_slice($this->bodies, $sent);
    expect(array_map(fn (array $body): array => array_values(array_filter(reuseTurns($body), fn (array $turn): bool => $turn[0] !== 'other')), $after))
        ->toBe([[['calls', ['x1' => 'Oslo']], ['results', ['x1' => 'HOST_RESULT']]]]);
})->with('id-paired formats');

it('refuses a host step recorded while an approved call runs whose call reuses that call\'s id as one still running, and once it has ended as an earlier step\'s', function (string $format): void {
    reuseFormat($format);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['clock']);
    $this->script = [[['x1', 'clock', 'Paris']], [['x2', 'weather', 'Berlin']], []];
    $paused = reuseSession()->send('Time in Paris?');
    expect($paused->awaitingApproval())->toBeTrue();
    $reused = fn (): array => [new AssistantMessage('', [new ToolCall('x1', 'weather', ['city' => 'Oslo'])])];
    $seen = [];
    $this->inHandler = function () use (&$seen, $reused): void {
        $before = reuseRows();
        $seen[] = [reuseFailure(fn () => reuseSession()->thread()->record($reused())), reuseRows() === $before];
    };
    $ended = ['duplicate_tool_call_id', 'A recorded step reuses an id of an earlier step\'s call, so nothing was recorded.'];
    $approval = $paused->response->steps->last()->toolApprovalRequests[0]->approvalId;

    // Once while x1 runs, and once from the next step's call, after x1 has ended.
    expect(reuseSession()->decide([new ToolApprovalResponse($approval, true)])->text())->toBe('Done.')
        ->and($this->ran)->toBe(['clock Paris', 'weather Berlin'])
        ->and($seen)->toBe([
            [['duplicate_tool_call_id', 'A recorded step reuses the id of a call that is still running, so nothing was recorded.'], true],
            [$ended, true],
        ])
        ->and(reuseFailure(fn () => reuseSession()->thread()->record($reused())))->toBe($ended);
})->with('id-paired formats');

it('sends each result next to its own step when a host records a step while a call runs', function (string $format): void {
    reuseFormat($format);
    $this->script = [[['x1', 'clock', 'Paris']], [], []];
    $this->inHandler = function (): void {
        reuseSession()->thread()->record([
            new AssistantMessage('', [new ToolCall('h1', 'weather', ['city' => 'Rome'], 'h1')]),
            new ToolResultMessage([new ToolResult('h1', 'weather', ['city' => 'Rome'], 'HOST_RESULT', 'h1')]),
        ]);
    };

    expect(reuseSession()->send('Time in Paris?')->text())->toBe('Done.');
    $this->inHandler = null;
    expect(reuseSession()->send('Thanks.')->text())->toBe('Done.');

    $expected = ['x1' => 'Noon in Paris', 'h1' => 'HOST_RESULT'];
    $steps = [];
    foreach (array_slice($this->bodies, 1) as $body) {
        $turns = reuseTurns($body);
        $sent = [];
        foreach ($turns as $i => [$kind, $entries]) {
            if ($kind !== 'calls') {
                continue;
            }
            $sent[] = array_keys($entries);
            // The turn right after a step answers exactly that step's calls,
            // each with its own call's output.
            expect($turns[$i + 1] ?? null)->toBe(['results', array_intersect_key($expected, $entries)]);
        }
        sort($sent);
        $steps[] = $sent;
    }
    // The run's own follow-up carries its step; the next send carries both.
    expect($steps)->toBe([[['x1']], [['h1'], ['x1']]]);
})->with('id-paired formats');
