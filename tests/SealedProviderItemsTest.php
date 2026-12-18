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
            ['tool_calls' => [['id' => 'fc_1', 'type' => 'function', 'function' => ['name' => 'clock', 'arguments' => ']', 'args' => ']']]]]],
        'a toolUseId item nested inside a wrapper' => [[new ToolCall('tu_1', 'clock', SEALED_ITEMS_RAW, 'tu_1')],
            ['content_blocks' => [['type' => 'wrapper', 'id' => 'blk', 'content' => [['toolUse' => ['toolUseId' => 'tu_1', 'name' => 'clock', 'input' => SEALED_ITEMS_RAW, 'note' => SEALED_ITEMS_RAW]]]]]],
            ['content_blocks' => [['type' => 'wrapper', 'id' => 'blk', 'content' => [['toolUse' => ['toolUseId' => 'tu_1', 'name' => 'clock', 'input' => ']']]]]]]],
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

    /** Fakes each provider: its first reply asks for `clock` with unusable arguments, then it answers. */
    function sealedItemsFake(string $provider, array &$requests): void
    {
        $openAiUsage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
        Http::fake(function (Request $request) use ($provider, &$requests, $openAiUsage) {
            $requests[] = json_decode((string) $request->body(), true);
            $first = count($requests) === 1;
            if ($provider === 'anthropic') {
                $content = $first
                    ? [['type' => 'text', 'text' => 'one moment']]
                    : [['type' => 'text', 'text' => 'done']];

                return Http::response(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
                    'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
            }
            if ($provider === 'mistral') {
                $message = $first
                    ? ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'fc_1', 'type' => 'function', 'function' => ['name' => 'clock', 'arguments' => SEALED_ITEMS_RAW]]]]
                    : ['role' => 'assistant', 'content' => 'done'];

                return Http::response(['id' => 'c', 'object' => 'chat.completion', 'created' => 1, 'model' => 'mistral-large-latest',
                    'choices' => [['index' => 0, 'message' => $message, 'finish_reason' => $first ? 'tool_calls' : 'stop']],
                    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
            }
            $output = $first
                ? [sealedItemsFc(SEALED_ITEMS_RAW, ['raw_text' => SEALED_ITEMS_RAW, 'extra' => ['id' => 'w', 'arguments' => SEALED_ITEMS_RAW], 'metadata' => ['input' => 'note']])]
                : [['id' => 'msg_2', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'done', 'annotations' => []]]]];

            return Http::response(['id' => 'resp', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'output' => $output, 'usage' => $openAiUsage]);
        });
    }

    it('stores and replays a refused provider call item holding none of its argument text, in a shape its provider accepts', function (): void {
        config()->set('prism-harness.agent.provider', 'openai');
        config()->set('prism-harness.agent.model', 'gpt-4o');
        sealedItemsFake('openai', $this->requests);

        sealedItemsSession()->send('what time?');
        $step = Thread::query()->firstOrFail()->storedMessages()->where('type', 'assistant')->reorder('position')->get()
            ->first(fn ($row): bool => ! empty($row->payload['tool_calls']));
        $replayed = collect($this->requests[1]['input'])->firstWhere('type', 'function_call');

        expect($this->ran)->toBe(0)
            ->and(sealedItemsLeaks(json_decode((string) json_encode($step?->payload), true)))->toBe([])
            ->and(sealedItemsLeaks($this->requests[1]))->toBe([])
            ->and($replayed)->toBe(['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'clock', 'arguments' => '{}'])
            ->and(collect($this->requests[1]['input'])->firstWhere('type', 'function_call_output')['call_id'] ?? null)->toBe('call_1');
    });

    it('replays a host row\'s refused call items in a shape each provider accepts', function (string $provider, string $model, string $shape): void {
        config()->set('prism-harness.agent.provider', $provider);
        config()->set('prism-harness.agent.model', $model);
        sealedItemsFake($provider, $this->requests);
        [$calls, $content] = sealedItemsShapes()[$shape];
        sealedItemsSession()->thread()->record([new AssistantMessage('', $calls, $content)]);

        sealedItemsSession()->send('again');
        $body = $this->requests[0];

        expect(sealedItemsLeaks($body))->toBe([]);
        if ($provider === 'anthropic') {
            $uses = collect($body['messages'])->flatMap(fn ($message): array => is_array($message['content']) ? $message['content'] : [])
                ->filter(fn ($block): bool => ($block['type'] ?? null) === 'tool_use')->values()->all();
            expect($uses)->toBe([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'clock', 'input' => []]]);
        } elseif ($provider === 'openai') {
            expect(collect($body['input'])->where('type', 'function_call')->values()->all())
                ->toBe([['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'call_id' => 'call_1', 'name' => 'clock', 'arguments' => '{}']]);
        } else {
            $calls = collect($body['messages'])->flatMap(fn ($message): array => $message['tool_calls'] ?? [])->values()->all();
            expect($calls)->toBe([['id' => 'fc_1', 'type' => 'function', 'function' => ['name' => 'clock', 'arguments' => '{}']]]);
        }
    })->with([
        'Anthropic' => ['anthropic', 'claude-sonnet-5-5', 'an item nested inside the refused tool_use block'],
        'OpenAI Responses' => ['openai', 'gpt-4o', 'a key of its own on the refused item'],
        'OpenAI Responses, wrapped' => ['openai', 'gpt-4o', 'an item nested inside the refused item'],
        'Mistral' => ['mistral', 'mistral-large-latest', 'function.args beside function.arguments'],
    ]);

    it('runs nothing and stores no argument text for a refused Chat Completions call', function (): void {
        config()->set('prism-harness.agent.provider', 'mistral');
        config()->set('prism-harness.agent.model', 'mistral-large-latest');
        sealedItemsFake('mistral', $this->requests);

        sealedItemsSession()->send('what time?');
        $rows = Thread::query()->firstOrFail()->storedMessages()->reorder('position')->get()->map(fn ($row) => $row->payload)->all();

        expect($this->ran)->toBe(0)
            ->and(sealedItemsLeaks(json_decode((string) json_encode($rows), true)))->toBe([])
            ->and(sealedItemsLeaks($this->requests[1] ?? []))->toBe([]);
    });
});
