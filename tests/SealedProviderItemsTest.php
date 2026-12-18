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
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\UnusableArguments;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ProviderToolCall;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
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
    $lists = SEALED_ITEMS_RAW;
    for ($level = 0; $level < 600; $level++) {
        $deep = ['n' => $deep];
        $lists = [$lists];
    }
    $refused = [new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1')];
    [, $content] = UnusableArguments::sealed($refused,
        ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW), ['id' => 'blk', 'type' => 'wrapper', 'arguments' => '{"a":1}', 'deep' => $deep]], 'nested' => $lists]);

    // An object too deep to walk to its end may name the call: it keeps its
    // identity keys only. Lists nested in lists are walked to depth 511
    // (the key's list is 1), and what the deepest holds is the marker.
    $at = $content['nested'];
    for ($level = 1; $level < 511; $level++) {
        $at = $at[0];
    }
    expect($content['output_items'][1])->toBe(['id' => 'blk', 'type' => 'wrapper'])
        ->and($at)->toBe([']'])
        ->and(sealedItemsLeaks($content))->toBe([]);

    // A row with no refused call keeps it as written.
    $usable = ['output_items' => [sealedItemsFc('{"tz":"UTC"}'), ['id' => 'blk', 'type' => 'wrapper', 'deep' => $deep]], 'nested' => $lists];
    expect(UnusableArguments::sealed([new ToolCall('fc_1', 'clock', '{"tz":"UTC"}', 'call_1')], $usable)[1])->toBe($usable);
});

it('seals what names a refused call anywhere in the additional content, by its own ids or by any link', function (array $content, array $expected): void {
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', [
        new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1'),
        new ToolCall('fc_2', 'clock', '{"tz":"UTC"}', 'call_2'),
    ], ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW)], ...$content]))), true);

    expect(array_diff_key($row['additional_content'], ['output_items' => true]))->toBe($expected)
        ->and($row['tool_calls'][1]['arguments'])->toBe(['tz' => 'UTC'])
        ->and(sealedItemsLeaks($row))->toBe([]);
})->with([
    'an item under another key, named by its own call_id' => [
        ['other_items' => [['id' => 'q', 'call_id' => 'call_1', 'arguments' => '{"evil":true}', 'note' => SEALED_ITEMS_RAW]]],
        ['other_items' => [['id' => 'q', 'call_id' => 'call_1']]]],
    'an object under a key that is not a list, named by its own id' => [
        ['meta' => ['call' => ['type' => 'tool_use', 'id' => 'fc_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW, 'note' => SEALED_ITEMS_RAW]]],
        ['meta' => ['call' => ['type' => 'tool_use', 'id' => 'fc_1', 'name' => 'clock', 'input' => ']']]]],
    'an item naming the call through a nested link' => [
        ['other_items' => [['id' => 'z', 'call' => ['id' => 'call_1'], 'arguments' => '{"evil":true}']]],
        ['other_items' => [['id' => 'z']]]],
    'an item naming the call under a key of its own choosing' => [
        ['other_items' => [['item_id' => 'fc_1', 'type' => 'function_call', 'arguments' => '{"evil":true}', 'meta' => ['input' => 'x']]]],
        ['other_items' => [['type' => 'function_call', 'arguments' => ']']]]],
    'an item linking the call through an object named by its call_id' => [
        ['other_items' => [['id' => 'w', 'ref' => ['call_id' => 'call_1', 'input' => '{"evil":true}'], 'arguments' => '{"evil":true}']]],
        ['other_items' => [['id' => 'w']]]],
    'a link inside an item of its own seals that item only' => [
        ['other_items' => [['id' => 'k', 'extra' => ['id' => 'w2', 'arguments' => '{"a":1}', 'ref' => 'fc_1'], 'arguments' => '{"a":2}']]],
        ['other_items' => [['id' => 'k', 'extra' => ['id' => 'w2'], 'arguments' => '{"a":2}']]]],
    'a link to the usable call only' => [
        ['other_items' => [['id' => 'u', 'ref' => 'call_2', 'arguments' => '{"a":3}']]],
        ['other_items' => [['id' => 'u', 'ref' => 'call_2', 'arguments' => '{"a":3}']]]],
    'arguments text that is the refused call\'s id is no link' => [
        ['other_items' => [['id' => 'v', 'arguments' => 'fc_1']]],
        ['other_items' => [['id' => 'v', 'arguments' => 'fc_1']]]],
    'an object named by its tool_call_id' => [
        ['other_items' => [['id' => 't', 'tool_call_id' => 'call_1', 'arguments' => '{"evil":true}']]],
        ['other_items' => [['id' => 't']]]],
    'an object named by its toolUseId' => [
        ['other_items' => [['id' => 'b', 'toolUseId' => 'fc_1', 'input' => '{"evil":true}']]],
        ['other_items' => [['id' => 'b']]]],
    'a wrapper whose values name the call' => [
        ['raw_response' => ['output' => [['call_id' => 'call_1', 'arguments' => SEALED_ITEMS_RAW]], 'note' => 'n']],
        ['raw_response' => []]],
    'an item naming the usable call by its id and the refused one by a link' => [
        ['other_items' => [['id' => 'fc_2', 'ref' => 'fc_1', 'arguments' => '{"a":6}', 'meta' => ['input' => 'x', 'note' => 'kept']]]],
        ['other_items' => [['id' => 'fc_2', 'ref' => 'fc_1', 'arguments' => ']', 'meta' => ['input' => ']', 'note' => 'kept']]]]],
    'a function name that is the refused call\'s id' => [
        ['other_items' => [['id' => 'f', 'arguments' => '{"a":5}', 'function' => ['name' => 'call_1', 'arguments' => '{"a":4}']]]],
        ['other_items' => [['id' => 'f']]]],
]);

it('stores a host row\'s items under another additional content key holding none of a refused call\'s argument text', function (): void {
    sealedItemsSession()->thread()->record([new AssistantMessage('', [new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1')],
        ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW)], 'other_items' => [['id' => 'q', 'call_id' => 'call_1', 'arguments' => SEALED_ITEMS_RAW]]])]);
    $stored = json_decode((string) json_encode(Thread::query()->firstOrFail()->storedMessages()->where('type', 'assistant')->firstOrFail()->payload), true);

    expect(sealedItemsLeaks($stored))->toBe([])
        ->and($stored['additional_content']['other_items'])->toBe([['id' => 'q', 'call_id' => 'call_1']]);
});

it('keeps an identity key of a refused call\'s item only when its value is text', function (): void {
    $row = MessageMapper::toArray(new AssistantMessage('', [new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1')], ['output_items' => [
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => ['note' => SEALED_ITEMS_RAW], 'call_id' => 'call_1', 'name' => 'clock', 'arguments' => SEALED_ITEMS_RAW, 'tool_use_id' => [SEALED_ITEMS_RAW]],
        ['id' => 'it_2', 'type' => ['kind' => SEALED_ITEMS_RAW], 'call_id' => 'call_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW],
        ['id' => 'it_3', 'type' => 'tool_use', 'call_id' => 'call_1', 'name' => 'clock', 'status' => true, 'tool_use_id' => null, 'input' => SEALED_ITEMS_RAW],
        // A name that is not text: not stored at all.
        ['id' => 'it_4', 'type' => 'tool_use', 'call_id' => 'call_1', 'name' => 7, 'input' => SEALED_ITEMS_RAW],
    ]]));

    expect(json_encode([['type' => 'assistant', ...$row]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->toBe(
        '[{"type":"assistant","content":"","tool_calls":[{"id":"fc_1","name":"clock","arguments":"]","arguments_malformed":true,"result_id":"call_1","reasoning_id":null,"reasoning_summary":null}],'
        .'"additional_content":{"output_items":[{"id":"fc_1","type":"function_call","call_id":"call_1","name":"clock","arguments":"]"},{"id":"it_2","call_id":"call_1","name":"clock"},'
        .'{"id":"it_3","type":"tool_use","call_id":"call_1","name":"clock","input":"]"}]},"tool_approval_requests":[]}]'
    );
});

it('refuses a host\'s additional content holding an object it cannot store, and stores nothing', function (): void {
    $item = new class implements JsonSerializable
    {
        public int $reads = 0;

        public function jsonSerialize(): mixed
        {
            return ++$this->reads === 1 ? ['id' => 'fc_1', 'type' => 'function_call', 'arguments' => ']'] : ['id' => 'fc_1', 'type' => 'function_call', 'arguments' => SEALED_ITEMS_RAW];
        }
    };
    $thread = sealedItemsSession()->thread();

    expect(fn () => $thread->record([new AssistantMessage('', [new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1')], ['output_items' => [$item]])]))->toThrow(UnmappableContent::class)
        ->and(Thread::query()->first()?->storedMessages()->count() ?? 0)->toBe(0);
});

it('seals one snapshot of the content it is given', function (): void {
    $item = new class implements JsonSerializable
    {
        public int $reads = 0;

        public function jsonSerialize(): mixed
        {
            return ++$this->reads === 1 ? sealedItemsFc(SEALED_ITEMS_RAW, ['raw_text' => SEALED_ITEMS_RAW]) : ['id' => 'other', 'note' => SEALED_ITEMS_RAW];
        }
    };
    [, $content] = UnusableArguments::sealed([new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1')], ['output_items' => [$item]]);

    expect($content)->toBe(['output_items' => [sealedItemsSealedFc()]])
        ->and($item->reads)->toBe(1);
});

it('refuses a usable call that an item names beside a refused one, by any own id field', function (string $field): void {
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', [
        new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1'),
        new ToolCall('fc_2', 'clock', '{"tz":"UTC"}', 'call_2'),
    ], ['other_items' => [['id' => 'fc_2', $field => 'fc_1', 'arguments' => '{"a":7}']]]))), true);

    expect($row['tool_calls'][1]['arguments'])->toBe(']')
        ->and($row['tool_calls'][1]['arguments_malformed'])->toBeTrue()
        ->and($row['additional_content']['other_items'][0])->toBe(in_array($field, ['call_id', 'tool_use_id'], true) ? ['id' => 'fc_2', $field => 'fc_1'] : ['id' => 'fc_2']);
})->with(['call_id', 'tool_use_id', 'tool_call_id', 'toolUseId']);

it('seals the arguments field of each call item type it replays, and no other', function (string $type, string $field): void {
    $item = ['type' => $type, 'id' => 'x_1', 'call_id' => 'call_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW, 'arguments' => SEALED_ITEMS_RAW];
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', [new ToolCall('x_1', 'clock', SEALED_ITEMS_RAW, 'call_1')], ['content_blocks' => [$item]]))), true);

    expect($row['additional_content']['content_blocks'][0])->toBe(['type' => $type, 'id' => 'x_1', 'call_id' => 'call_1', 'name' => 'clock', $field => ']']);
})->with([
    'tool_use' => ['tool_use', 'input'],
    'function_call' => ['function_call', 'arguments'],
]);

/** @return array<string, mixed> a host's assistant row of three refused calls: a server and an MCP tool use with their results, and a tool use whose name is not text */
function sealedItemsDroppedRow(): array
{
    return [
        'content' => '',
        'tool_calls' => [
            ['id' => 'toolu_1', 'name' => 'clock', 'arguments' => SEALED_ITEMS_RAW, 'result_id' => 'toolu_1'],
            ['id' => 'mcpu_1', 'name' => 'clock', 'arguments' => SEALED_ITEMS_RAW, 'result_id' => 'mcpu_1'],
            ['id' => 'toolu_3', 'name' => 'clock', 'arguments' => SEALED_ITEMS_RAW, 'result_id' => 'toolu_3'],
        ],
        'additional_content' => ['content_blocks' => [
            ['type' => 'server_tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'r1'],
            ['type' => 'mcp_tool_use', 'id' => 'mcpu_1', 'name' => 'clock', 'server_name' => 'srv', 'input' => SEALED_ITEMS_RAW],
            ['type' => 'mcp_tool_result', 'tool_use_id' => 'mcpu_1', 'content' => 'r2'],
            ['type' => 'tool_use', 'id' => 'toolu_3', 'name' => ['n' => SEALED_ITEMS_RAW], 'input' => SEALED_ITEMS_RAW],
            ['type' => 'text', 'text' => 'kept'],
        ]],
    ];
}

/** @param  array<string, mixed>  $row */
function sealedItemsMessage(array $row): AssistantMessage
{
    return new AssistantMessage($row['content'], array_map(fn (array $call): ToolCall => new ToolCall($call['id'], $call['name'], $call['arguments'], $call['result_id']), $row['tool_calls']), $row['additional_content']);
}

it('stores a refused call\'s server or MCP tool use, or its item whose name is not text, not at all, and neither the result paired with it', function (): void {
    $row = MessageMapper::toArray(sealedItemsMessage(sealedItemsDroppedRow()));
    $bytes = (string) json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    expect($bytes)->toBe('{"content":"","tool_calls":[{"id":"toolu_1","name":"clock","arguments":"]","arguments_malformed":true,"result_id":"toolu_1","reasoning_id":null,"reasoning_summary":null},'
        .'{"id":"mcpu_1","name":"clock","arguments":"]","arguments_malformed":true,"result_id":"mcpu_1","reasoning_id":null,"reasoning_summary":null},'
        .'{"id":"toolu_3","name":"clock","arguments":"]","arguments_malformed":true,"result_id":"toolu_3","reasoning_id":null,"reasoning_summary":null}],'
        .'"additional_content":{"content_blocks":[{"type":"text","text":"kept"}]},"tool_approval_requests":[]}')
        // Stored again, it is stored as it is.
        ->and(json_encode(MessageMapper::toArray(MessageMapper::fromArray(MessageMapper::TYPE_ASSISTANT, json_decode($bytes, true))), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))->toBe($bytes);
});

it('stores a value object that names a refused call not at all, so the row it sits in is read back', function (array $data): void {
    $row = MessageMapper::toArray(new AssistantMessage('', [new ToolCall('toolu_1', 'clock', SEALED_ITEMS_RAW, 'toolu_1')], [
        'provider_tool_calls' => [new ProviderToolCall('srvtoolu_1', 'web_search', 'completed', $data), new ProviderToolCall('srvtoolu_2', 'web_search', 'completed', ['note' => 'kept'])],
    ]));
    $read = MessageMapper::fromArray(MessageMapper::TYPE_ASSISTANT, json_decode((string) json_encode($row), true));

    expect($read->additionalContent['provider_tool_calls'])->toEqual([new ProviderToolCall('srvtoolu_2', 'web_search', 'completed', ['note' => 'kept'])])
        ->and(sealedItemsLeaks($row))->toBe([]);
})->with([
    'its property is a server tool use naming it' => [['type' => 'server_tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW]],
    'its property names it by a link' => [['caller' => 'toolu_1', 'note' => SEALED_ITEMS_RAW]],
]);

it('stores a value object whose own id names a refused call not at all', function (): void {
    $row = MessageMapper::toArray(new AssistantMessage('', [new ToolCall('toolu_1', 'clock', SEALED_ITEMS_RAW, 'toolu_1')], [
        'provider_tool_calls' => [new ProviderToolCall('toolu_1', 'web_search', 'completed', ['note' => 'x'])],
    ]));

    expect(MessageMapper::fromArray(MessageMapper::TYPE_ASSISTANT, json_decode((string) json_encode($row), true))->additionalContent)->toBe(['provider_tool_calls' => []]);
});

it('drops a refused call\'s server tool use wherever it sits, with the result paired with it, and keeps a usable call\'s', function (array $calls, array $content, array $expected): void {
    $row = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', $calls, $content))), true);

    expect($row['additional_content'])->toBe($expected)
        ->and(sealedItemsLeaks($row))->toBe([]);
})->with([
    'on its own under a key' => [[new ToolCall('srv_9', 'clock', SEALED_ITEMS_RAW, 'srv_9')],
        ['lone' => ['type' => 'server_tool_use', 'id' => 'srv_9', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW], 'note' => 'kept'],
        ['note' => 'kept']],
    'under a key of another object' => [[new ToolCall('srv_9', 'clock', SEALED_ITEMS_RAW, 'srv_9')],
        ['meta' => ['lone' => ['type' => 'server_tool_use', 'id' => 'srv_9', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW], 'note' => 'kept']],
        ['meta' => ['note' => 'kept']]],
    'nested in a wrapper, its result beside it' => [[new ToolCall('srv_9', 'clock', SEALED_ITEMS_RAW, 'srv_9')],
        ['content_blocks' => [['type' => 'wrapper', 'id' => 'blk', 'content' => [['type' => 'mcp_tool_use', 'id' => 'srv_9', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW]]], ['type' => 'mcp_tool_result', 'tool_use_id' => 'srv_9', 'content' => 'r']]],
        ['content_blocks' => [['type' => 'wrapper', 'id' => 'blk', 'content' => []]]]],
    'named by a link, its result under another key' => [[new ToolCall('toolu_1', 'clock', SEALED_ITEMS_RAW, 'toolu_1')],
        ['content_blocks' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'q'], 'caller' => 'toolu_1']],
            'results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => 'r'], ['type' => 'text', 'text' => 'kept']]],
        ['content_blocks' => [], 'results' => [['type' => 'text', 'text' => 'kept']]]],
    'a function call whose name is not text' => [[new ToolCall('fc_1', 'clock', SEALED_ITEMS_RAW, 'call_1')],
        ['output_items' => [sealedItemsFc(SEALED_ITEMS_RAW, ['name' => null]), ['type' => 'text', 'text' => 'kept']]],
        ['output_items' => [['type' => 'text', 'text' => 'kept']]]],
    'a usable call\'s server tool use' => [[new ToolCall('srv_9', 'clock', '{"tz":"UTC"}', 'srv_9')],
        ['content_blocks' => [['type' => 'server_tool_use', 'id' => 'srv_9', 'name' => 'clock', 'input' => ['tz' => 'UTC']], ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_9', 'content' => 'r']]],
        ['content_blocks' => [['type' => 'server_tool_use', 'id' => 'srv_9', 'name' => 'clock', 'input' => ['tz' => 'UTC']], ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_9', 'content' => 'r']]]],
    'a usable call\'s item whose name is not text' => [[new ToolCall('fc_1', 'clock', '{"tz":"UTC"}', 'call_1')],
        ['other' => [['id' => 'fc_1', 'name' => ['n' => 1], 'note' => 'x']]],
        ['other' => [['id' => 'fc_1', 'name' => ['n' => 1], 'note' => 'x']]]],
    'a server tool use naming no refused call, beside one that does' => [[new ToolCall('toolu_1', 'clock', SEALED_ITEMS_RAW, 'toolu_1')],
        ['content_blocks' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_2', 'name' => 'web_search', 'input' => ['query' => 'q']], ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_2', 'content' => 'r']]],
        ['content_blocks' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_2', 'name' => 'web_search', 'input' => ['query' => 'q']], ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_2', 'content' => 'r']]]],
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
    /**
     * Every pairing `$body` breaks: a call sent with no answer, an answer to
     * no call sent, a provider's own tool use without its result in the same
     * message, or a result without its tool use. Empty when every call sent
     * is answered once and every answer names a call sent.
     *
     * @return list<string>
     */
    function sealedItemsUnpaired(array $body): array
    {
        $out = [];
        $calls = [];
        $answers = [];
        foreach ($body['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call') {
                $calls[] = $item['call_id'];
            }
            if (($item['type'] ?? null) === 'function_call_output') {
                $answers[] = $item['call_id'];
            }
        }
        foreach ($body['messages'] ?? [] as $message) {
            $server = [];
            $results = [];
            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
                $type = $block['type'] ?? '';
                if ($type === 'tool_use') {
                    $calls[] = $block['id'];
                } elseif ($type === 'tool_result') {
                    $answers[] = $block['tool_use_id'];
                } elseif (str_ends_with($type, 'tool_use')) {
                    $server[] = $block['id'];
                } elseif (str_ends_with($type, 'tool_result')) {
                    $results[] = $block['tool_use_id'];
                }
            }
            sort($server);
            sort($results);
            if ($server !== $results) {
                $out[] = 'server tool use '.json_encode($server).' answered by '.json_encode($results);
            }
            foreach ($message['tool_calls'] ?? [] as $call) {
                $calls[] = $call['id'];
            }
            if (($message['role'] ?? null) === 'tool') {
                $answers[] = $message['tool_call_id'];
            }
        }
        sort($calls);
        sort($answers);
        if ($calls !== $answers) {
            $out[] = 'calls '.json_encode($calls).' answered by '.json_encode($answers);
        }

        return $out;
    }

    it('sends the next request after a refused call whose server tool use is not stored, every call and tool use paired', function (): void {
        sealedItemsProvider('anthropic', 'claude-sonnet-5-5');
        $requests = &$this->requests;
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = json_decode((string) $request->body(), true);
            $first = count($requests) === 1;
            // The model's call, and a server tool use of the provider's own
            // that names it, with its result.
            $content = $first ? [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => SEALED_ITEMS_RAW], 'caller' => ['type' => 'direct', 'tool_use_id' => 'toolu_1']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW],
            ] : [['type' => 'text', 'text' => 'done']];

            return Http::response(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
                'stop_reason' => $first ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        });

        sealedItemsSession()->send('what time?');
        sealedItemsSession()->send('again');

        expect($this->ran)->toBe(0)
            ->and($this->requests)->toHaveCount(3);
        foreach ([1, 2] as $at) {
            expect(sealedItemsLeaks($this->requests[$at]))->toBe([])
                ->and(sealedItemsUnpaired($this->requests[$at]))->toBe([])
                ->and(sealedItemsCallsOnWire($this->requests[$at]))->toBe(['calls' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => []]], 'answers' => ['toolu_1']]);
        }
    });

    it('sends the next request after a host row whose refused calls\' server and MCP tool use are not stored, every call answered once', function (string $provider, string $model): void {
        sealedItemsProvider($provider, $model);
        sealedItemsFake(in_array($provider, ['chat', 'mistral'], true) ? 'chat' : $provider, $this->requests);
        $row = sealedItemsDroppedRow();
        sealedItemsSession()->thread()->record([
            sealedItemsMessage($row),
            new ToolResultMessage(array_map(fn (array $call): ToolResult => new ToolResult($call['id'], 'clock', [], 'not run', $call['result_id']), $row['tool_calls'])),
        ]);

        sealedItemsSession()->send('again');

        // The request the stored rows are sent in is built and sent.
        expect($this->requests)->not->toBe([])
            ->and(sealedItemsLeaks($this->requests[0]))->toBe([])
            ->and(sealedItemsUnpaired($this->requests[0]))->toBe([])
            ->and(count(sealedItemsCallsOnWire($this->requests[0])['calls']))->toBe(3);
    })->with([
        'Anthropic' => ['anthropic', 'claude-sonnet-5-5'],
        'OpenAI Responses' => ['openai', 'gpt-4o'],
        'OpenAI Chat Completions' => ['chat', 'gpt-4o'],
        'Mistral' => ['mistral', 'mistral-large-latest'],
    ]);
});
