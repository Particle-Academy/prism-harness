<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Context\CacheBreakpoints;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ProviderTool;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

// The harness counts cache marks from the request objects, never by
// projecting a live request. This corpus holds that reader to what Prism core
// 0.157's Anthropic map actually sends: for every source of a mark, the
// marks hostMarks() reports must be the marks in the projected body, in
// render order with their TTLs. Projection happens in this test only.
//
// The body is read by an oracle of its own, not core's breakpoint counter:
// a mark is a `cache_control` holding an array at a structural position
// (tools[i], system[i], messages[i].content[j], the top level).

/** @return list<string> the TTL of every mark in the body, in render order */
function readerWireMarks(array $body): array
{
    $ttl = static fn (array $control): string => ($control['ttl'] ?? null) === '1h' ? '1h' : '5m';
    $marks = [];
    foreach (['tools', 'system'] as $section) {
        foreach (is_array($body[$section] ?? null) ? $body[$section] : [] as $block) {
            if (is_array($block) && is_array($block['cache_control'] ?? null)) {
                $marks[] = $ttl($block['cache_control']);
            }
        }
    }
    foreach (is_array($body['messages'] ?? null) ? $body['messages'] : [] as $message) {
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            if (is_array($block) && is_array($block['cache_control'] ?? null)) {
                $marks[] = $ttl($block['cache_control']);
            }
        }
    }
    if (is_array($body['cache_control'] ?? null)) {
        $marks[] = $ttl($body['cache_control']);
    }

    return $marks;
}

function readerUser(string $text = 'hi', ?string $type = null, ?string $ttl = null): UserMessage
{
    $message = new UserMessage($text);

    return $type === null ? $message : $message->withProviderOptions(array_filter(['cacheType' => $type, 'cacheTtl' => $ttl]));
}

function readerStable(UserMessage $message, ?string $ttl = null): UserMessage
{
    return $message->withCacheHint(CacheStability::Stable, $ttl);
}

function readerCall(string $id = 'c1'): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall($id, 't', [])]);
}

function readerResults(array $results = ['out'], ?string $type = null): ToolResultMessage
{
    $message = new ToolResultMessage(array_map(
        static fn (mixed $result, int $index): ToolResult => new ToolResult('c'.($index + 1), 't', [], $result),
        $results, array_keys($results),
    ));

    return $type === null ? $message : $message->withProviderOptions(['cacheType' => $type]);
}

function readerTool(string $name, ?string $type = null, ?string $ttl = null): Tool
{
    $tool = (new Tool)->as($name)->for('Test')->using(fn (): string => 'ok');

    return $type === null ? $tool : $tool->withProviderOptions(array_filter(['cacheType' => $type, 'cacheTtl' => $ttl]));
}

/**
 * Each row: the request's parts, the 0.157 rule that produces its count, and
 * the TTLs the body carries.
 *
 * @return array<string, array{0: array<string, mixed>, 1: string, 2: list<string>}>
 */
function readerRows(): array
{
    $marked = ['type' => 'ephemeral'];

    return [
        'tool cacheType' => [['tools' => [readerTool('a', 'ephemeral'), readerTool('b')]],
            'own mark: a tool\'s cacheType', ['5m']],
        'provider tool option' => [['providerTools' => [new ProviderTool('web_search_20250305', 'web_search', options: ['cache_control' => $marked])]],
            'provider tool options spread onto tools[i]', ['5m']],
        'provider tools render before tools' => [['providerTools' => [new ProviderTool('web_search_20250305', 'web_search', options: ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']])], 'tools' => [readerTool('a', 'ephemeral')]],
            'provider tools first, then tools', ['1h', '5m']],
        'system cacheType' => [['system' => [(new SystemMessage('s'))->withProviderOptions(['cacheType' => 'ephemeral', 'cacheTtl' => '1h'])]],
            'own mark: a system prompt\'s cacheType', ['1h']],
        'system hint' => [['system' => [(new SystemMessage('a'))->withCacheHint(CacheStability::Stable), (new SystemMessage('b'))->withCacheHint(CacheStability::Stable, '2h'), (new SystemMessage('c'))->withCacheHint(CacheStability::Volatile)]],
            'system-prompt hint: last Stable before the first Volatile, over 5 minutes is 1h', ['1h']],
        'system hint on a marked prompt' => [['system' => [(new SystemMessage('a'))->withCacheHint(CacheStability::Stable)->withProviderOptions(['cacheType' => 'ephemeral'])]],
            'system-prompt hint skipped: its block is already marked', ['5m']],
        'user cacheType with media' => [['messages' => [(new UserMessage('look', [Image::fromBase64('YWJj', 'image/png')]))->withProviderOptions(['cacheType' => 'ephemeral']), readerUser('go')]],
            'own mark: on the message\'s final block only', ['5m']],
        'tool result cacheType' => [['messages' => [readerUser('go'), readerCall(), readerResults(['one', 'two'], 'ephemeral')]],
            'own mark: on the last tool result only', ['5m']],
        'hint and tool_result_cache_type' => [['messages' => [readerStable(readerUser('stable prefix')), readerCall(), readerResults(), readerUser('go')], 'options' => ['tool_result_cache_type' => 'ephemeral']],
            'hint placement merges with the tool-result option', ['5m', '5m']],
        'tool_result_cache_type on the hinted block' => [['messages' => [readerUser('go'), readerCall(), readerResults()->withCacheHint(CacheStability::Stable)], 'options' => ['tool_result_cache_type' => 'ephemeral']],
            'hint placement: the option replaces the derived mark on the same block', ['5m']],
        'tool_result_cache_type without a tool result' => [['messages' => [readerUser('go')], 'options' => ['tool_result_cache_type' => 'ephemeral']],
            'the tool-result option needs a tool result', []],
        'hint beside an explicit mark' => [['messages' => [readerStable(readerUser('a')), readerUser('b', 'ephemeral'), readerUser('go')]],
            'hint placement merges with the caller\'s marks', ['5m', '5m']],
        'hint on a marked message' => [['messages' => [readerStable(readerUser('a', 'ephemeral')), readerUser('go')]],
            'hint placement skipped: its block is already marked', ['5m']],
        'hint stops at the first volatile' => [['messages' => [readerStable(readerUser('a')), readerStable(readerUser('b'), '2h'), readerUser('c')->withCacheHint(CacheStability::Volatile), readerStable(readerUser('d'))]],
            'hint placement: last Stable before the first Volatile, over 5 minutes is 1h', ['1h']],
        'replayed text block mark' => [['messages' => [readerUser('hi'), new AssistantMessage('x', [], ['content_blocks' => [['type' => 'text', 'text' => 'x', 'cache_control' => $marked]]]), readerUser('go')]],
            'replayed content_blocks: a block-level mark came from upstream and is removed', []],
        'replayed marked blocks under the own mark' => [['messages' => [readerUser('hi'), (new AssistantMessage('x', [], ['content_blocks' => [
            ['type' => 'text', 'text' => 'x', 'cache_control' => $marked],
            ['type' => 'text', 'text' => 'y', 'cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']],
        ]]))->withProviderOptions(['cacheType' => 'ephemeral']), readerUser('go')]],
            'replayed content_blocks: upstream marks removed, the own cacheType placed on the last block', ['5m']],
        'replayed provider tool call mark' => [['messages' => [readerUser('hi'), new AssistantMessage('x', [], [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => '{"q":"x"}', 'cache_control' => $marked]],
        ]), readerUser('go')]],
            'replayed provider tool calls: a block-level mark came from upstream and is removed', []],
        'replayed server tool result mark' => [['messages' => [readerUser('hi'), new AssistantMessage('x', [], ['content_blocks' => [
            ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => ['q' => 'x']],
            ['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [['type' => 'web_search_result', 'url' => 'https://example.test', 'cache_control' => $marked]], 'cache_control' => $marked],
            ['type' => 'text', 'text' => 'x'],
        ]]), readerUser('go')]],
            'ToolOutputMarks strip: replayed *_tool_result blocks carry no mark', []],
        'replayed thinking block mark' => [['messages' => [readerUser('hi'), new AssistantMessage('x', [], ['thinking_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 's', 'cache_control' => $marked]]]), readerUser('go')]],
            'replayed thinking_blocks are sent as stored, but for a block-level mark', []],
        'replayed provider tool result' => [['messages' => [readerUser('hi'), new AssistantMessage('x', [], [
            'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => '{"q":"x"}']],
            'provider_tool_results' => [['type' => 'web_search_tool_result', 'tool_use_id' => 'srv_1', 'content' => [['type' => 'web_search_result', 'cache_control' => $marked]], 'cache_control' => $marked]],
        ]), readerUser('go')]],
            'ToolOutputMarks strip, and provider tool results map fixed keys only', []],
        'client tool output mark' => [['messages' => [readerUser('go'), readerCall(), readerResults([['rows' => [['cache_control' => $marked]]]])]],
            'ToolOutputMarks strip: tool output is data', []],
        'tool input mark' => [['messages' => [readerUser('go'), new AssistantMessage('', [new ToolCall('c1', 't', ['cache_control' => $marked])]), readerResults()]],
            'a mark inside tool input is data, not a position', []],
        'assistant turn of thinking only' => [['messages' => [readerUser('hi'), (new AssistantMessage('', [], ['content_blocks' => [['type' => 'thinking', 'thinking' => 't', 'signature' => 's']]]))->withProviderOptions(['cacheType' => 'ephemeral']), readerUser('go')]],
            'own mark: no block that can carry one', []],
        'empty assistant turn' => [['messages' => [readerUser('hi'), (new AssistantMessage(''))->withProviderOptions(['cacheType' => 'ephemeral']), readerUser('go')]],
            'an empty assistant turn is left out', []],
        'automatic' => [['messages' => [readerUser('go')], 'options' => ['cache_control' => ['type' => 'ephemeral']]],
            'the top-level automatic mark', ['5m']],
        'budget: automatic gives way' => [['tools' => [readerTool('a', 'ephemeral'), readerTool('b', 'ephemeral'), readerTool('c', 'ephemeral'), readerTool('d', 'ephemeral')], 'messages' => [readerUser('go')], 'options' => ['cache_control' => ['type' => 'ephemeral']]],
            'budget enforce: over four, the automatic mark goes first', ['5m', '5m', '5m', '5m']],
        'budget: derived gives way' => [['tools' => [readerTool('a', 'ephemeral'), readerTool('b', 'ephemeral'), readerTool('c', 'ephemeral'), readerTool('d', 'ephemeral')], 'messages' => [readerStable(readerUser('a')), readerUser('go')]],
            'budget enforce: over four, a derived mark goes next', ['5m', '5m', '5m', '5m']],
        'budget: last-block TTL' => [['messages' => [readerUser('go', 'ephemeral', '1h')], 'options' => ['cache_control' => ['type' => 'ephemeral']]],
            'budget enforce: the automatic mark gives way to a different TTL on the last block', ['1h']],
        'budget: TTL order' => [['tools' => [readerTool('a', 'ephemeral')], 'messages' => [readerStable(readerUser('a'), '2h'), readerUser('go')]],
            'budget enforce: a derived 1h mark may not follow a 5m one', ['5m']],
    ];
}

/** @param  array<string, mixed>  $parts */
function readerRequest(array $parts, bool $structured = false): TextRequest|StructuredRequest
{
    $pending = $structured
        ? Prism::structured()->withSchema(new ObjectSchema('a', 'A', [new StringSchema('x', 'X')], ['x']))
        : Prism::text();
    $pending = $pending->using('anthropic', 'reader-model', ['api_key' => 'offline-only'])
        ->withSystemPrompts($parts['system'] ?? [])
        ->withMessages($parts['messages'] ?? [readerUser('go')])
        ->withTools($parts['tools'] ?? [])
        ->withProviderTools($parts['providerTools'] ?? [])
        ->withProviderOptions($parts['options'] ?? []);

    return $pending->toRequest();
}

it('reads every cache mark core 0.157 sends, as the body carries it, without projecting', function (array $parts, string $rule, array $expected): void {
    Http::preventStrayRequests();
    $request = readerRequest($parts);
    $body = Prism::text()->using('anthropic', 'reader-model', ['api_key' => 'offline-only'])->provider()->projectPayload($request, 'text');

    expect(readerWireMarks($body))->toBe($expected, $rule)
        ->and(array_column(CacheBreakpoints::hostMarks($request), 'ttl'))->toBe($expected, $rule);
    Http::assertNothingSent();
})->with(readerRows());

it('reads a structured request that core answers through a tool, where core appends the last message', function (): void {
    Http::preventStrayRequests();
    // The appended message is the last block, so a 1h mark on the request's
    // own last message no longer meets the automatic mark there.
    $request = readerRequest(['messages' => [readerUser('go', 'ephemeral', '1h')], 'options' => ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h'], 'use_tool_calling' => true]], structured: true);
    $body = Prism::structured()->using('anthropic', 'reader-model', ['api_key' => 'offline-only'])->provider()->projectPayload($request, 'structured');

    expect(readerWireMarks($body))->toBe(['1h', '1h'])
        ->and(array_column(CacheBreakpoints::hostMarks($request), 'ttl'))->toBe(['1h', '1h']);
});

it('reports more than four marks when the caller set them all, the request core refuses', function (): void {
    Http::preventStrayRequests();
    $request = readerRequest(['tools' => array_map(fn (string $name): Tool => readerTool($name, 'ephemeral'), ['a', 'b', 'c', 'd', 'e'])]);

    expect(fn () => Prism::text()->using('anthropic', 'reader-model', ['api_key' => 'offline-only'])->provider()->projectPayload($request, 'text'))
        ->toThrow(PrismException::class)
        ->and(CacheBreakpoints::hostMarks($request))->toHaveCount(5);
});

it('never reads a mark from data: the body carries the key, the reader counts nothing', function (): void {
    Http::preventStrayRequests();
    $request = readerRequest(['messages' => [readerUser('go'), new AssistantMessage('', [new ToolCall('c1', 't', ['cache_control' => ['type' => 'ephemeral']])]), readerResults()]]);
    $body = Prism::text()->using('anthropic', 'reader-model', ['api_key' => 'offline-only'])->provider()->projectPayload($request, 'text');

    expect(json_encode($body))->toContain('"cache_control"')
        ->and(readerWireMarks($body))->toBe([])
        ->and(CacheBreakpoints::hostMarks($request))->toBe([]);
});
