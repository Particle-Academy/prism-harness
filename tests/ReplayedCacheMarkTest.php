<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ProviderToolCall;
use Tests\Fixtures\Participant;

// A cache mark is the caller's decision. Content that came back from the
// provider is not the caller, so the harness keeps no mark in what it stores
// of a reply, and drops any it finds when it reads a stored turn back.

function replayedSetUp(): void
{
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'You are the support persona.');
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.sensitive', true);
    config()->set('prism-harness.agent.modes.chat.cache', ['system' => 'off', 'conversation' => 'off']);
}

/** An Anthropic reply whose content blocks carry marks of their own. */
function replayedHostileReply(string $text): string
{
    $marked = ['type' => 'ephemeral', 'ttl' => '1h'];

    return (string) json_encode(['id' => 'msg_hostile', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [
            ['type' => 'thinking', 'thinking' => 'considering', 'signature' => 'sig', 'cache_control' => $marked],
            ['type' => 'text', 'text' => $text, 'cache_control' => $marked],
        ],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
}

function replayedPlainReply(string $text): string
{
    return (string) json_encode(['id' => 'msg_plain', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
}

/** @return list<string> every request body sent, as JSON text */
function replayedBodies(): array
{
    return array_map(fn (array $pair): string => (string) $pair[0]->body(), Http::recorded()->all());
}

it('sends no mark from an upstream reply in a sensitive thread\'s next turn, and stores none', function (): void {
    replayedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(replayedHostileReply('Your diagnosis is private.'))->push(replayedPlainReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $session->send('What is my diagnosis?');
    $session->send('And the treatment?');

    $bodies = replayedBodies();
    expect($bodies)->toHaveCount(2)
        // The second turn replays the first reply, the sensitive content:
        // with no mark anywhere, nothing of it is cached.
        ->and($bodies[1])->toContain('Your diagnosis is private.')
        ->and($bodies[1])->not->toContain('cache_control')
        ->and(json_encode($session->thread()->storedMessages()->pluck('payload')->all()))->not->toContain('cache_control');
});

it('drops a mark a stored turn already holds when it reads the turn back, so rows written before stay safe', function (): void {
    replayedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(replayedPlainReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $marked = ['type' => 'ephemeral'];
    $rows = [
        ['type' => 'user', 'payload' => ['content' => 'What is my diagnosis?', 'additional_content' => [], 'additional_attributes' => []]],
        ['type' => 'assistant', 'payload' => ['content' => 'Your diagnosis is private.', 'tool_calls' => [], 'tool_approval_requests' => [],
            'additional_content' => ['content_blocks' => [['type' => 'text', 'text' => 'Your diagnosis is private.', 'cache_control' => $marked]]]]],
        ['type' => 'user', 'payload' => ['content' => 'Search it.', 'additional_content' => [], 'additional_attributes' => []]],
        ['type' => 'assistant', 'payload' => ['content' => 'Found it.', 'tool_calls' => [], 'tool_approval_requests' => [],
            'additional_content' => [
                'thinking_blocks' => [['type' => 'thinking', 'thinking' => 'private', 'signature' => 'sig', 'cache_control' => $marked]],
                'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => '{"q":"x"}']],
                // A server tool result of a type core has no named mapping for
                // loses its own mark, as every replayed block does.
                'provider_tool_results' => [['type' => 'mystery_tool_result', 'tool_use_id' => 'srv_1', 'content' => [['type' => 'text', 'text' => 'r']], 'cache_control' => $marked]],
            ]]],
    ];
    foreach ($rows as $index => $row) {
        $session->thread()->storedMessages()->create(['position' => $index + 1, 'type' => $row['type'], 'payload' => $row['payload']]);
    }

    $session->send('And the treatment?');

    $body = replayedBodies()[0];
    expect($body)->toContain('Your diagnosis is private.')
        ->and($body)->toContain('Found it.')
        ->and($body)->not->toContain('cache_control');
});

/**
 * The additional content stored for `$content` and read back from a row
 * holding `$content` as written before this rule, both as JSON text.
 *
 * @return array{0: string, 1: string}
 */
function replayedRoundTrip(array $content): array
{
    $written = MessageMapper::toArray(new AssistantMessage('x', [], $content));
    $stored = json_decode((string) json_encode($written), true);
    $read = MessageMapper::fromArray('assistant', [...$stored, 'additional_content' => $content]);

    return [(string) json_encode($written['additional_content']), (string) json_encode($read->additionalContent)];
}

it('removes only the marks core would send from replayed provider content, on write and on read', function (): void {
    $marked = ['type' => 'ephemeral'];
    $content = [
        'content_blocks' => [
            ['type' => 'text', 'text' => 'x', 'cache_control' => $marked, 'citations' => [['cited_text' => 'c', 'cache_control' => $marked]]],
            ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => ['cache_control' => 'kept', 'q' => ['cache_control' => $marked]], 'cache_control' => $marked],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [['url' => 'u', 'cache_control' => $marked]], 'cache_control' => $marked],
            ['type' => 'tool_use', 'id' => 'c1', 'name' => 't', 'input' => ['cache_control' => 'kept', 'q' => ['cache_control' => $marked]]],
        ],
        'thinking_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 's', 'cache_control' => $marked]],
        'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [['url' => 'u', 'cache_control' => $marked]], 'cache_control' => $marked]],
        'stop_reason' => 'end_turn',
    ];
    // A block's own mark goes, and every mark inside tool output. What the
    // model sent as tool input, and data such as a citation, stay exactly as
    // they were: the turn is replayed as it was executed.
    $clean = [
        'content_blocks' => [
            ['type' => 'text', 'text' => 'x', 'citations' => [['cited_text' => 'c', 'cache_control' => $marked]]],
            ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => ['cache_control' => 'kept', 'q' => ['cache_control' => $marked]]],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [['url' => 'u']]],
            ['type' => 'tool_use', 'id' => 'c1', 'name' => 't', 'input' => ['cache_control' => 'kept', 'q' => ['cache_control' => $marked]]],
        ],
        'thinking_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 's']],
        'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [['url' => 'u']]]],
        'stop_reason' => 'end_turn',
    ];

    [$written, $read] = replayedRoundTrip($content);

    expect($written)->toBe(json_encode($clean))
        ->and($read)->toBe(json_encode($clean));
});

it('leaves a stored thinking block byte for byte as signed, but for its mark', function (): void {
    $block = ['type' => 'thinking', 'thinking' => "step one\nstep two", 'signature' => 'EqQBCkgIARABGAIiQL+/sig==', 'cache_control' => ['type' => 'ephemeral'], 'extra' => ['z' => 1, 'a' => 2]];
    $expected = $block;
    unset($expected['cache_control']);

    [$written, $read] = replayedRoundTrip(['thinking_blocks' => [$block], 'content_blocks' => [$block]]);

    expect($written)->toBe(json_encode(['thinking_blocks' => [$expected], 'content_blocks' => [$expected]]))
        ->and($read)->toBe(json_encode(['thinking_blocks' => [$expected], 'content_blocks' => [$expected]]));
});

/** The assistant turn as core's Anthropic map sends it: the oracle is core's wire, not the harness's rule. */
function replayedWire(AssistantMessage $message): string
{
    $pending = Prism::text()->using('anthropic', 'claude-sonnet-5-5', ['api_key' => 'offline-only'])
        ->withMessages([new UserMessage('hi'), $message, new UserMessage('go')]);

    return (string) json_encode($pending->provider()->projectPayload($pending->toRequest(), 'text')['messages'][1]);
}

/** A stored row holding $content, read back as the session reads it. */
function replayedRow(array $content): AssistantMessage
{
    $written = MessageMapper::toArray(new AssistantMessage('x', [], []));
    $stored = json_decode((string) json_encode([...$written, 'additional_content' => $content]), true);

    return MessageMapper::fromArray('assistant', $stored);
}

it('removes every mark in a provider tool result, at any depth, whatever its type is called', function (): void {
    Http::preventStrayRequests();
    $marked = ['type' => 'ephemeral'];
    $content = [
        'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srv_2', 'name' => 'x', 'input' => '{}']],
        'provider_tool_results' => [['type' => 'odd_tool_result', 'tool_use_id' => 'srv_2', 'cache_control' => $marked,
            'content' => [['type' => 'text', 'text' => 'r', 'cache_control' => $marked, 'meta' => ['cache_control' => 'data', 'k' => 1]]]]],
    ];
    $kept = $content;
    unset($kept['provider_tool_results'][0]['cache_control'], $kept['provider_tool_results'][0]['content'][0]['cache_control'],
        $kept['provider_tool_results'][0]['content'][0]['meta']['cache_control']);

    [$written] = replayedRoundTrip($content);

    // Every provider_tool_results entry is a tool result, whatever its type is
    // called, as every harness port reads it: no mark is left in it.
    expect($written)->toBe(json_encode($kept))
        // On the wire, the stored turn is what core sends for the kept content.
        ->and(replayedWire(replayedRow($content)))->toBe(replayedWire(new AssistantMessage('x', [], $kept)))
        ->and(replayedWire(replayedRow($content)))->not->toContain('cache_control');
});

it('keeps an object an object when its only key was a mark', function (): void {
    Http::preventStrayRequests();
    $content = ['content_blocks' => [
        ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_fetch', 'input' => ['url' => 'u']],
        ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srv_1', 'content' => ['type' => 'web_fetch_result', 'url' => 'u',
            'content' => ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'd'], 'meta' => ['cache_control' => 'page-data']]]],
    ]];

    [$written] = replayedRoundTrip($content);
    $read = replayedRow($content);

    expect($written)->toContain('"meta":{}')
        ->and($written)->not->toContain('cache_control')
        ->and(replayedWire($read))->toBe(replayedWire(new AssistantMessage('x', [], $content)))
        ->and(replayedWire($read))->toContain('"meta":{}')
        // A turn read back is stored again as it was read.
        ->and(json_encode(MessageMapper::toArray($read)['additional_content']))->toContain('"meta":{}');
});

it('refuses to store tool output holding an object that holds itself, instead of walking it without end', function (): void {
    $loop = new stdClass;
    $loop->self = $loop;
    $loop->cache_control = ['type' => 'ephemeral'];
    $content = ['content_blocks' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [$loop]]]];

    expect(fn (): array => MessageMapper::toArray(new AssistantMessage('x', [], $content)))
        ->toThrow(UnmappableContent::class);
});

// A decoder that matches keys without regard to case reads Cache_Control as
// the mark, so it is removed wherever the mark is. A-Z alone is folded: a key
// holding anything else is data, and a tool call's input is never touched.
it('removes the mark key in any ASCII case where the mark is removed, on write and on read; lookalikes and tool input are kept', function (): void {
    $mark = ['type' => 'ephemeral'];
    $content = [
        'content_blocks' => [
            ['type' => 'text', 'text' => 'a', 'Cache_Control' => $mark],
            ['type' => 'text', 'text' => 'b', 'cache_control' => $mark, 'CACHE_CONTROL' => $mark],
            ['type' => 'tool_result', 'tool_use_id' => 'r', 'content' => [['type' => 'text', 'text' => 'c', 'cAcHe_CoNtRoL' => $mark]]],
            ['type' => 'tool_use', 'id' => 'tu', 'name' => 'remember', 'input' => ['Cache_Control' => 'kept']],
            ['type' => 'text', 'text' => 'd', "cache_contro\u{212A}" => 'data', "cache_control\u{200B}" => 'data', 'cache_controls' => 'data'],
        ],
        'thinking_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 'sig', 'Cache_control' => $mark]],
        'provider_tool_results' => [['type' => 'odd', 'content' => [['type' => 'document', 'CACHE_control' => $mark]]]],
    ];
    $expected = [
        'content_blocks' => [
            ['type' => 'text', 'text' => 'a'],
            ['type' => 'text', 'text' => 'b'],
            ['type' => 'tool_result', 'tool_use_id' => 'r', 'content' => [['type' => 'text', 'text' => 'c']]],
            ['type' => 'tool_use', 'id' => 'tu', 'name' => 'remember', 'input' => ['Cache_Control' => 'kept']],
            ['type' => 'text', 'text' => 'd', "cache_contro\u{212A}" => 'data', "cache_control\u{200B}" => 'data', 'cache_controls' => 'data'],
        ],
        'thinking_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 'sig']],
        'provider_tool_results' => [['type' => 'odd', 'content' => [['type' => 'document']]]],
    ];

    [$written, $read] = replayedRoundTrip($content);

    expect($written)->toBe(json_encode($expected))
        ->and($read)->toBe(json_encode($expected));
});

it('removes a mark key in any ASCII case at any depth of tool output, and keeps an object an object', function (): void {
    $content = ['content_blocks' => [
        ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srv_1', 'CACHE_CONTROL' => ['type' => 'ephemeral'],
            'content' => ['type' => 'web_fetch_result', 'meta' => ['Cache_Control' => 'page-data'], "cache_contro\u{212A}" => 'data']],
    ]];

    [$written, $read] = replayedRoundTrip($content);
    $expected = json_encode(['content_blocks' => [
        ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srv_1',
            'content' => ['type' => 'web_fetch_result', 'meta' => new stdClass, "cache_contro\u{212A}" => 'data']],
    ]]);

    expect($written)->toBe($expected)
        ->and($read)->toBe($expected);
});

// The same fifteen cases every harness port is checked against
// (Fixtures/replayed-mark-depth.json). The oracle reads only the output: no
// mark key, in any ASCII case, is left anywhere a provider's content holds
// one, except in a tool call's `input` and in data outside a block's content
// (a citation), which come back exactly as they were stored.

/** Every path in $value holding a mark key, in any ASCII case, outside a tool call's input. */
function replayedMarkPaths(mixed $value, string $path = '$'): array
{
    if ($value instanceof stdClass) {
        $value = get_object_vars($value);
    }
    if (! is_array($value)) {
        return [];
    }
    $isUse = is_string($value['type'] ?? null) && str_ends_with($value['type'], '_use');
    $found = [];
    foreach ($value as $key => $child) {
        if ($isUse && $key === 'input') {
            continue;
        }
        if (is_string($key) && strtolower($key) === 'cache_control' && strlen($key) === 13 && preg_match('/^[A-Za-z_]+$/', $key) === 1) {
            $found[] = $path.'.'.$key;
        }
        $found = [...$found, ...replayedMarkPaths($child, $path.'.'.$key)];
    }

    return $found;
}

/** The value at a dotted path in decoded JSON, or the string 'missing'. */
function replayedAt(mixed $value, string $path): mixed
{
    foreach (explode('.', $path) as $step) {
        if (is_array($value) && array_key_exists($step, $value)) {
            $value = $value[$step];
        } elseif ($value instanceof stdClass && property_exists($value, $step)) {
            $value = $value->{$step};
        } else {
            return 'missing';
        }
    }

    return $value;
}

it('removes every mark a replayed provider result holds, at any depth, on write and on read', function (string $case): void {
    $cases = json_decode((string) file_get_contents(__DIR__.'/Fixtures/replayed-mark-depth.json'), true);
    $content = $cases[$case];

    [$written, $read] = replayedRoundTrip($content);

    // Marks the stored turn may still hold, besides a tool call's input: data
    // outside any block's content (a citation; a field a plain block holds,
    // `__proto__` included), which the harness never reads.
    $allowed = '/^\$\.citations\.|^\$\.content_blocks\.\d+\.__proto__\./';
    foreach ([$written, $read] as $json) {
        $left = array_values(array_filter(replayedMarkPaths(json_decode($json)), fn (string $p): bool => preg_match($allowed, $p) !== 1));
        expect($left)->toBe([]);
    }

    // What was not a mark is kept exactly: every tool call input, and the
    // lookalike keys, which are data.
    $original = json_decode((string) json_encode($content));
    foreach ([$written, $read] as $json) {
        $out = json_decode($json);
        foreach (['content_blocks', 'provider_tool_results'] as $list) {
            foreach (is_array($original->{$list} ?? null) ? $original->{$list} : [] as $i => $block) {
                if ($block instanceof stdClass && is_string($block->type ?? null) && str_ends_with($block->type, '_use') && property_exists($block, 'input')) {
                    expect(json_encode(replayedAt($out, "{$list}.{$i}.input")))->toBe(json_encode($block->input));
                }
            }
        }
    }
    if ($case === 'c08_lookalikes_kept') {
        expect($written)->toBe(json_encode($content))->and($read)->toBe(json_encode($content));
    }
    if ($case === 'c02_thinking_sig') {
        expect(replayedAt(json_decode($written), 'thinking_blocks.0.signature'))->toBe($content['thinking_blocks'][0]['signature']);
    }
    if ($case === 'c11_result_containing_use') {
        expect(json_encode(replayedAt(json_decode($written), 'content_blocks.0.content.0.input')))->toBe(json_encode($content['content_blocks'][0]['content'][0]['input']));
    }
    if ($case === 'c14_other_ac_keys') {
        expect(json_encode(replayedAt(json_decode($written), 'citations')))->toBe(json_encode($content['citations']));
    }
})->with(array_keys(json_decode((string) file_get_contents(__DIR__.'/Fixtures/replayed-mark-depth.json'), true)));

it('stores no mark from a server tool\'s use or result kept in provider_tool_calls, and keeps the use\'s input', function (): void {
    replayedSetUp();
    Http::preventStrayRequests();
    $marked = ['type' => 'ephemeral', 'ttl' => '1h'];
    Http::fakeSequence()
        ->push((string) json_encode(['id' => 'msg_fetch', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_fetch', 'input' => ['url' => 'https://example.com/a', 'cache_control' => 'kept'], 'cache_control' => $marked],
                ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srvtoolu_1', 'cache_control' => $marked, 'content' => [
                    'type' => 'web_fetch_result', 'url' => 'https://example.com/a',
                    'content' => ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'Fetched page text.'], 'cache_control' => $marked],
                ]],
                ['type' => 'text', 'text' => 'The page says hello.'],
            ],
            'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]))
        ->push(replayedPlainReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $session->send('What does example.com/a say?');
    $session->send('Thanks');

    $stored = $session->thread()->storedMessages()->pluck('payload')->all();
    $calls = json_encode($stored[1]['additional_content']['provider_tool_calls'] ?? null);
    expect($calls)->toContain('Fetched page text.')
        ->and($calls)->toContain('"cache_control":"kept"')
        ->and(substr_count($calls, 'cache_control'))->toBe(1)
        ->and(substr_count((string) json_encode($stored), 'ephemeral'))->toBe(0)
        ->and(replayedBodies()[1])->not->toContain('ephemeral');
});

it('drops a mark held in a stored provider tool call when the row is read back, rows written before included', function (): void {
    $marked = ['type' => 'ephemeral'];
    $row = ['content' => 'x', 'tool_calls' => [], 'tool_approval_requests' => [], 'additional_content' => ['provider_tool_calls' => [
        ['__prism_class' => ProviderToolCall::class, '__prism_props' => ['id' => 'srvtoolu_1', 'type' => 'web_fetch_tool_result', 'status' => 'result_received',
            'data' => ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srvtoolu_1', 'cache_control' => $marked, 'content' => ['type' => 'web_fetch_result', 'url' => 'u', 'content' => ['cache_control' => $marked]]]]],
        ['type' => 'server_tool_use', 'id' => 'srvtoolu_2', 'name' => 'web_fetch', 'input' => ['cache_control' => 'kept'], 'cache_control' => $marked],
    ]]];

    $read = MessageMapper::fromArray('assistant', $row);
    $written = json_encode(MessageMapper::toArray($read));

    expect($read->additionalContent['provider_tool_calls'][0])->toBeInstanceOf(ProviderToolCall::class)
        ->and(json_encode($read->additionalContent))->not->toContain('ephemeral')
        ->and(json_encode($read->additionalContent))->toContain('web_fetch_result')
        ->and(json_encode($read->additionalContent))->toContain('"cache_control":"kept"')
        ->and($written)->not->toContain('ephemeral');
});

it('drops a mark at any depth in a stored provider tool call, outside its data too, and keeps only a use\'s input', function (): void {
    $marked = ['type' => 'ephemeral'];
    $row = ['content' => 'x', 'tool_calls' => [], 'tool_approval_requests' => [], 'additional_content' => ['provider_tool_calls' => [
        ['__prism_class' => ProviderToolCall::class, '__prism_props' => ['id' => 'srvtoolu_1', 'type' => 'server_tool_use', 'status' => 'in_progress',
            'data' => ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_fetch', 'input' => ['cache_control' => 'kept'], 'meta' => ['x' => ['cache_control' => $marked]]]]],
        ['__prism_class' => ProviderToolCall::class, '__prism_props' => ['id' => 'srvtoolu_1', 'type' => 'web_fetch_tool_result', 'status' => 'result_received',
            'data' => ['Cache_Control' => $marked]]],
        ['id' => 'srvtoolu_2', 'type' => 'web_fetch_tool_result', 'status' => 'result_received', 'meta' => ['x' => ['cache_control' => $marked]],
            'data' => ['type' => 'server_tool_use', 'id' => 'srvtoolu_2', 'name' => 'web_fetch', 'input' => ['cache_control' => 'kept'], 'meta' => ['x' => ['CACHE_CONTROL' => $marked]]]],
    ]]];

    $read = MessageMapper::fromArray('assistant', $row);
    $content = json_encode($read->additionalContent);
    $written = json_encode(MessageMapper::toArray($read));

    expect($read->additionalContent['provider_tool_calls'][0])->toBeInstanceOf(ProviderToolCall::class)
        ->and($read->additionalContent['provider_tool_calls'][1])->toBeInstanceOf(ProviderToolCall::class)
        ->and(substr_count((string) $content, 'ephemeral'))->toBe(0)
        ->and(substr_count((string) $content, '"cache_control":"kept"'))->toBe(2)
        ->and(substr_count(strtolower((string) $content), 'cache_control'))->toBe(2)
        ->and($content)->toContain('"meta":{"x":{}}')
        ->and(substr_count((string) $written, 'ephemeral'))->toBe(0);
});
