<?php

declare(strict_types=1);

// A refused call's provider items, wherever they sit in a row's additional
// content, are stored and replayed holding none of its argument text: an
// item nested in another item, a call item wrapped in another item, and every
// key of a refused item besides the ones that identify it. Driven at the
// mapper, at Thread::record(), and through a send whose provider item carries
// keys of its own; and each replay is checked against the shape its provider
// accepts.

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\UnusableArguments;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

const SEALED_ITEMS_RAW = 'RAW-TEXT not json {';

/** Every path in `$value` whose string holds the raw text, or any 8-character piece of it. */
function sealedItemsLeaks(mixed $value, string $path = ''): array
{
    if (is_string($value)) {
        for ($at = 0; $at + 8 <= strlen(SEALED_ITEMS_RAW); $at++) {
            if (str_contains($value, substr(SEALED_ITEMS_RAW, $at, 8))) {
                return [$path];
            }
        }

        return [];
    }
    if (! is_array($value)) {
        return [];
    }
    $out = [];
    foreach ($value as $key => $inner) {
        $out = [...$out, ...sealedItemsLeaks($inner, $path === '' ? (string) $key : $path.'.'.$key)];
    }

    return $out;
}

/** @return array<string, mixed> */
function sealedItemsFc(string $arguments, array $extra = []): array
{
    return ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'clock', 'arguments' => $arguments, ...$extra];
}

/** @return array<string, mixed> the refused call item as stored */
function sealedItemsSealedFc(): array
{
    return ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'clock', 'arguments' => ']'];
}

/** @return array<string, array{0: list<ToolCall>, 1: array<string, mixed>, 2: array<string, mixed>}> calls, content, content as stored */
function sealedItemsShapes(): array
{
    $call = fn (): ToolCall => new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1');
    $toolUse = fn (): ToolCall => new ToolCall('toolu_1', 'clock', SEALED_ITEMS_RAW, 'toolu_1');
    $sealedUse = ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => ']'];

    return [
        'an item nested inside the refused item' => [[$call()],
            ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW, ['extra' => ['id' => 'w', 'arguments' => SEALED_ITEMS_RAW]])]],
            ['output_items' => [sealedItemsSealedFc()]]],
        'a call item inside a wrapper item' => [[$call()],
            ['output_items' => [['id' => 'blk', 'type' => 'wrapper', 'content' => [sealedItemsFc(SEALED_ITEMS_RAW)]]]],
            ['output_items' => [['id' => 'blk', 'type' => 'wrapper', 'content' => [sealedItemsSealedFc()]]]]],
        'an argument key under another key of the refused item' => [[$call()],
            ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW, ['metadata' => ['input' => 'note']])]],
            ['output_items' => [sealedItemsSealedFc()]]],
        'a key of its own on the refused item' => [[$call()],
            ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW, ['raw_text' => SEALED_ITEMS_RAW])]],
            ['output_items' => [sealedItemsSealedFc()]]],
        'an item nested inside the refused tool_use block' => [[$toolUse()],
            ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW, 'extra' => ['id' => 'w', 'input' => SEALED_ITEMS_RAW]]]],
            ['content_blocks' => [$sealedUse]]],
        'a tool_use block inside a wrapper block' => [[$toolUse()],
            ['content_blocks' => [['type' => 'wrapper', 'id' => 'blk', 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW]]]]],
            ['content_blocks' => [['type' => 'wrapper', 'id' => 'blk', 'content' => [$sealedUse]]]]],
        'function.args beside function.arguments' => [[$call()],
            ['tool_calls' => [['id' => 'fc_1', 'type' => 'function', 'function' => ['name' => 'clock', 'arguments' => SEALED_ITEMS_RAW, 'args' => SEALED_ITEMS_RAW]]]],
            ['tool_calls' => [['id' => 'fc_1', 'type' => 'function']]]],
        'a partial_json and an args key on the refused tool_use block' => [[$toolUse()],
            ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW, 'partial_json' => SEALED_ITEMS_RAW, 'args' => SEALED_ITEMS_RAW]]],
            ['content_blocks' => [$sealedUse]]],
    ];
}

function sealedItemsSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

it('stores a refused call\'s items, at any depth, holding none of its argument text', function (array $calls, array $content, array $expected): void {
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', $calls, $content))), true);

    expect($row['tool_calls'][0]['arguments'])->toBe(']')
        ->and($row['tool_calls'][0]['arguments_malformed'])->toBeTrue()
        ->and(sealedItemsLeaks($row))->toBe([])
        ->and($row['additional_content'])->toBe($expected);
})->with(sealedItemsShapes());

it('stores a host row\'s refused call items holding none of its argument text', function (array $calls, array $content, array $expected): void {
    sealedItemsSession()->thread()->record([new AssistantMessage('', $calls, $content)]);
    $stored = json_decode((string) json_encode(Thread::query()->firstOrFail()->storedMessages()->where('type', 'assistant')->firstOrFail()->payload), true);

    expect(sealedItemsLeaks($stored))->toBe([])
        ->and($stored['additional_content'])->toBe($expected);
})->with(sealedItemsShapes());

it('matches an item\'s type exactly: a relabelled call item of a refused call keeps its identity keys and no arguments field', function (): void {
    $row = MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1')], ['output_items' => [
        ['id' => 'fc_1', 'type' => 'Function_Call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'clock', 'arguments' => SEALED_ITEMS_RAW, 'input' => SEALED_ITEMS_RAW],
        ['id' => 'ctc_other', 'type' => 'custom_tool_call', 'call_id' => 'call_other', 'name' => 'grammar', 'input' => 'free text kept { [ as written'],
    ]]));

    expect(json_encode(['type' => 'assistant', ...$row], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->toBe(
        '{"type":"assistant","content":"","tool_calls":[{"id":"fc_1","name":"clock","arguments":"]","arguments_malformed":true,"result_id":"call_1","reasoning_id":null,"reasoning_summary":null}],'
        .'"additional_content":{"output_items":[{"id":"fc_1","type":"Function_Call","status":"completed","call_id":"call_1","name":"clock"},'
        .'{"id":"ctc_other","type":"custom_tool_call","call_id":"call_other","name":"grammar","input":"free text kept { [ as written"}]},"tool_approval_requests":[]}'
    );
});

it('seals an item that names a refused call by its tool_use_id', function (): void {
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', [new ToolCall('toolu_1', 'clock', SEALED_ITEMS_RAW, 'toolu_1')], ['content_blocks' => [
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW],
        ['type' => 'tool_use', 'id' => 'x', 'tool_use_id' => 'toolu_1', 'name' => 'clock', 'input' => '{"evil":true}', 'note' => SEALED_ITEMS_RAW],
    ]]))), true);

    expect($row['additional_content']['content_blocks'][1])->toBe(['type' => 'tool_use', 'id' => 'x', 'tool_use_id' => 'toolu_1', 'name' => 'clock', 'input' => ']'])
        ->and(sealedItemsLeaks($row))->toBe([]);
});

it('stores the corpus rows of a relabelled, an over-filled and a reused call item exactly', function (array $calls, array $content, string $bytes): void {
    expect(json_encode([['type' => 'assistant', ...MessageMapper::toArray(new AssistantMessage('', $calls, $content))]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
        ->toBe($bytes);
})->with([
    'a tool_use block carrying arguments and a nested function beside its input' => [[new ToolCall('toolu_1', 'clock', SEALED_ITEMS_RAW, 'toolu_1')],
        ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW, 'arguments' => SEALED_ITEMS_RAW, 'function' => ['name' => 'clock', 'arguments' => SEALED_ITEMS_RAW]]]],
        '[{"type":"assistant","content":"","tool_calls":[{"id":"toolu_1","name":"clock","arguments":"]","arguments_malformed":true,"result_id":"toolu_1","reasoning_id":null,"reasoning_summary":null}],"additional_content":{"content_blocks":[{"type":"tool_use","id":"toolu_1","name":"clock","input":"]"}]},"tool_approval_requests":[]}]'],
    'a custom tool call item reusing a refused call\'s call_id' => [[new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1')],
        ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW), ['id' => 'ctc_1', 'type' => 'custom_tool_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW],
            ['id' => 'ctc_other', 'type' => 'custom_tool_call', 'call_id' => 'call_other', 'name' => 'grammar', 'input' => 'free text kept { [ as written']]],
        '[{"type":"assistant","content":"","tool_calls":[{"id":"fc_1","name":"clock","arguments":"]","arguments_malformed":true,"result_id":"call_1","reasoning_id":null,"reasoning_summary":null}],"additional_content":{"output_items":[{"id":"fc_1","type":"function_call","status":"completed","call_id":"call_1","name":"clock","arguments":"]"},{"id":"ctc_1","type":"custom_tool_call","status":"completed","call_id":"call_1","name":"clock"},{"id":"ctc_other","type":"custom_tool_call","call_id":"call_other","name":"grammar","input":"free text kept { [ as written"}]},"tool_approval_requests":[]}]'],
]);

it('stores a value nested past the walk\'s depth as the marker, whole, in a row that holds a refused call', function (): void {
    $deep = SEALED_ITEMS_RAW;
    for ($level = 0; $level < 600; $level++) {
        $deep = ['n' => $deep];
    }
    [, $content] = UnusableArguments::sealed([new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1')],
        ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW), ['id' => 'blk', 'type' => 'wrapper', 'deep' => $deep]]]);

    // The wrapper sits at depth 2 and its `deep` at 3: the object at depth
    // 511 is walked, and what it holds, at 512, is the marker.
    $at = $content['output_items'][1]['deep'];
    for ($level = 3; $level < 511; $level++) {
        $at = $at['n'];
    }
    expect($at)->toBe(['n' => ']']);

    // A row with no refused call keeps it as written.
    $usable = ['output_items' => [sealedItemsFc('{"tz":"UTC"}'), ['id' => 'blk', 'type' => 'wrapper', 'deep' => $deep]]];
    expect(UnusableArguments::sealed([new ToolCall('fc_1', 'clock', '{"tz":"UTC"}', 'call_1')], $usable)[1])->toBe($usable);
});

it('seals the arguments field of each call item type it replays, and no other', function (string $type, string $field): void {
    $item = ['type' => $type, 'id' => 'x_1', 'call_id' => 'call_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW, 'arguments' => SEALED_ITEMS_RAW];
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', [new ToolCall('x_1', 'clock', SEALED_ITEMS_RAW, 'call_1')], ['content_blocks' => [$item]]))), true);

    expect($row['additional_content']['content_blocks'][0])->toBe(['type' => $type, 'id' => 'x_1', 'call_id' => 'call_1', 'name' => 'clock', $field => ']']);
})->with([
    'tool_use' => ['tool_use', 'input'],
    'server_tool_use' => ['server_tool_use', 'input'],
    'mcp_tool_use' => ['mcp_tool_use', 'input'],
    'function_call' => ['function_call', 'arguments'],
]);

it('keeps every identity key of a refused call\'s item, and nothing else', function (): void {
    $item = ['type' => 'tool_use', 'id' => 'toolu_1', 'call_id' => 'call_1', 'name' => 'clock', 'status' => 'completed', 'tool_use_id' => 'srvtoolu_1',
        'input' => SEALED_ITEMS_RAW, 'server_name' => 'srv', 'cache_control' => ['type' => 'ephemeral'], 'caller' => ['type' => 'direct']];
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', [new ToolCall('toolu_1', 'clock', SEALED_ITEMS_RAW, 'call_1')], ['content_blocks' => [$item]]))), true);

    expect($row['additional_content']['content_blocks'][0])->toBe(['type' => 'tool_use', 'id' => 'toolu_1', 'call_id' => 'call_1', 'name' => 'clock', 'status' => 'completed', 'tool_use_id' => 'srvtoolu_1', 'input' => ']'])
        ->and($row['tool_calls'][0])->toMatchArray(['id' => 'toolu_1', 'name' => 'clock', 'arguments' => ']', 'arguments_malformed' => true]);
});

it('keeps a usable call\'s nested items and its own keys as written', function (): void {
    $content = ['output_items' => [
        sealedItemsFc('{"tz":"UTC"}', ['raw_text' => 'kept', 'extra' => ['id' => 'w', 'arguments' => 'kept too']]),
        ['id' => 'blk', 'type' => 'wrapper', 'content' => [['id' => 'fc_2', 'type' => 'function_call', 'call_id' => 'call_2', 'name' => 'clock', 'arguments' => '{"tz":"CET"}']]],
    ]];
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', [
        new ToolCall('fc_1', 'clock', '{"tz":"UTC"}', 'call_1'),
        new ToolCall('fc_2', 'clock', '{"tz":"CET"}', 'call_2'),
    ], $content))), true);

    expect($row['tool_calls'][0]['arguments'])->toBe(['tz' => 'UTC'])
        ->and($row['tool_calls'][1]['arguments'])->toBe(['tz' => 'CET'])
        ->and($row['additional_content'])->toBe($content);
});

it('refuses a usable call that a nested item names beside refused arguments', function (): void {
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_2', 'clock', '{"tz":"CET"}', 'call_2')], [
        'output_items' => [['id' => 'blk', 'type' => 'wrapper', 'content' => [['id' => 'fc_2', 'type' => 'function_call', 'call_id' => 'call_2', 'name' => 'clock', 'arguments' => SEALED_ITEMS_RAW]]]],
    ]))), true);

    expect($row['tool_calls'][0]['arguments'])->toBe(']')
        ->and(sealedItemsLeaks($row))->toBe([]);
});

it('sends a refused call of the step in flight as it is stored: the marker in place of its arguments, under its own id and name', function (): void {
    $message = new AssistantMessage('', [
        new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1'),
        new ToolCall('fc_2', 'clock', '{"tz":"CET"}', 'call_2'),
    ], ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW, ['raw_text' => SEALED_ITEMS_RAW])]]);

    $sealed = UnusableArguments::sealedMessage($message);

    expect($sealed->toolCalls[0]->id)->toBe('fc_1')
        ->and($sealed->toolCalls[0]->name)->toBe('clock')
        ->and($sealed->toolCalls[0]->resultId)->toBe('call_1')
        ->and($sealed->toolCalls[0]->arguments)->toBe(']')
        ->and($sealed->toolCalls[1])->toBe($message->toolCalls[1])
        ->and($sealed->additionalContent)->toBe(['output_items' => [sealedItemsSealedFc()]])
        ->and(UnusableArguments::sealedMessage($usable = new AssistantMessage('', [$message->toolCalls[1]], [])))->toBe($usable);
});

describe('through a send', function (): void {
    beforeEach(function (): void {
        Http::preventStrayRequests();
        config()->set('prism.providers.openai.api_key', 'sk-test');
        config()->set('prism.providers.anthropic.api_key', 'sk-test');
        config()->set('prism.providers.mistral.api_key', 'sk-test');
        config()->set('prism-harness.agent.modes.chat.tools', ['clock']);
        $this->ran = 0;
        $ran = &$this->ran;
        app(ToolRegistry::class)->register((new Tool)->as('clock')->for('Clock.')->withStringParameter('tz', 'TZ')
            ->using(function (string $tz) use (&$ran): string {
                $ran++;

                return 'noon';
            }));
        $this->requests = [];
    });

    /** Fakes `$provider` (`chat` for any Chat Completions API): its first reply asks for `clock` with unusable arguments, in an item with keys of its own; then it answers. */
    function sealedItemsFake(string $provider, array &$requests): void
    {
        $openAiUsage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
        Http::fake(function (Request $request) use ($provider, &$requests, $openAiUsage) {
            $requests[] = json_decode((string) $request->body(), true);
            $first = count($requests) === 1;
            if ($provider === 'anthropic') {
                $content = $first
                    ? [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW, 'raw_text' => SEALED_ITEMS_RAW, 'extra' => ['id' => 'w', 'input' => SEALED_ITEMS_RAW]]]
                    : [['type' => 'text', 'text' => 'done']];

                return Http::response(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
                    'stop_reason' => $first ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
            }
            if ($provider === 'chat') {
                $message = $first
                    ? ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'fc_1', 'type' => 'function', 'function' => ['name' => 'clock', 'arguments' => SEALED_ITEMS_RAW, 'args' => SEALED_ITEMS_RAW]]]]
                    : ['role' => 'assistant', 'content' => 'done'];

                return Http::response(['id' => 'c', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm',
                    'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $first ? 'tool_calls' : 'stop']],
                    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
            }
            $output = $first
                ? [sealedItemsFc(SEALED_ITEMS_RAW, ['raw_text' => SEALED_ITEMS_RAW, 'extra' => ['id' => 'w', 'arguments' => SEALED_ITEMS_RAW], 'metadata' => ['input' => 'note']])]
                : [['id' => 'msg_'.count($requests), 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]];

            return Http::response(['id' => 'resp_'.count($requests), 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output, 'usage' => $openAiUsage]);
        });
    }

    /** Configures the session's provider: `chat` is OpenAI's Chat Completions API. */
    function sealedItemsProvider(string $provider, string $model): void
    {
        config()->set('prism-harness.agent.provider', $provider === 'chat' ? 'openai' : $provider);
        config()->set('prism-harness.agent.model', $model);
        if ($provider === 'chat') {
            config()->set('prism.providers.openai.api_format', 'chat_completions');
        }
    }

    /**
     * Every tool call `$body` sends, as sent, and the id each answer names.
     *
     * @return array{calls: list<array<string, mixed>>, answers: list<string>}
     */
    function sealedItemsCallsOnWire(array $body): array
    {
        $calls = [];
        $answers = [];
        foreach ($body['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call') {
                $calls[] = $item;
            }
            if (($item['type'] ?? null) === 'function_call_output') {
                $answers[] = $item['call_id'];
            }
        }
        foreach ($body['messages'] ?? [] as $message) {
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                if (($block['type'] ?? null) === 'tool_use') {
                    $calls[] = $block;
                }
                if (($block['type'] ?? null) === 'tool_result') {
                    $answers[] = $block['tool_use_id'];
                }
            }
            foreach ($message['tool_calls'] ?? [] as $call) {
                $calls[] = $call;
            }
            if (($message['role'] ?? null) === 'tool') {
                $answers[] = $message['tool_call_id'];
            }
        }

        return ['calls' => $calls, 'answers' => $answers];
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}> provider, model, the refused call as sent, the id its answer names */
    function sealedItemsWire(): array
    {
        $chat = ['id' => 'fc_1', 'type' => 'function', 'function' => ['name' => 'clock', 'arguments' => '{}']];

        return [
            'Anthropic' => ['anthropic', 'claude-sonnet-5-5', ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => []], 'toolu_1'],
            'OpenAI Responses' => ['openai', 'gpt-4o', ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'clock', 'arguments' => '{}'], 'call_1'],
            'OpenAI Chat Completions' => ['chat', 'gpt-4o', $chat, 'fc_1'],
            'Mistral' => ['mistral', 'mistral-large-latest', $chat, 'fc_1'],
        ];
    }

    it('never sends a refused call\'s argument text, and sends the call once under its own id', function (string $provider, string $model, array $sent, string $answer): void {
        sealedItemsProvider($provider, $model);
        sealedItemsFake(in_array($provider, ['chat', 'mistral'], true) ? 'chat' : $provider, $this->requests);

        sealedItemsSession()->send('what time?');
        sealedItemsSession()->send('again');
        $rows = Thread::query()->firstOrFail()->storedMessages()->reorder('position')->get()->map(fn ($row) => $row->payload)->all();

        expect($this->ran)->toBe(0)
            ->and($this->requests)->toHaveCount(3)
            ->and(sealedItemsLeaks(json_decode((string) json_encode($rows), true)))->toBe([]);
        // The run's next request (the step in flight), then a later send (the
        // stored rows replayed): neither carries the text; each sends the call
        // once, under its own id, answered once.
        foreach ([1, 2] as $at) {
            expect(sealedItemsLeaks($this->requests[$at]))->toBe([])
                ->and(sealedItemsCallsOnWire($this->requests[$at]))->toBe(['calls' => [$sent], 'answers' => [$answer]]);
        }
    })->with(sealedItemsWire());

    it('replays a host row\'s refused call items under their own id, in a shape each provider accepts', function (string $provider, string $model, array $sent, string $answer, string $shape): void {
        sealedItemsProvider($provider, $model);
        sealedItemsFake(in_array($provider, ['chat', 'mistral'], true) ? 'chat' : $provider, $this->requests);
        [$calls, $content] = sealedItemsShapes()[$shape];
        sealedItemsSession()->thread()->record([new AssistantMessage('', $calls, $content)]);

        sealedItemsSession()->send('again');

        expect(sealedItemsLeaks($this->requests[0]))->toBe([])
            ->and(sealedItemsCallsOnWire($this->requests[0])['calls'])->toBe([$sent]);
    })->with([
        'Anthropic' => [...sealedItemsWire()['Anthropic'], 'an item nested inside the refused tool_use block'],
        'OpenAI Responses' => [...sealedItemsWire()['OpenAI Responses'], 'a key of its own on the refused item'],
        'OpenAI Responses, nested' => [...sealedItemsWire()['OpenAI Responses'], 'an item nested inside the refused item'],
        'OpenAI Chat Completions' => [...sealedItemsWire()['OpenAI Chat Completions'], 'function.args beside function.arguments'],
        'Mistral' => [...sealedItemsWire()['Mistral'], 'function.args beside function.arguments'],
    ]);
});
