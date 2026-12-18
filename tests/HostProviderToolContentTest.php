<?php

declare(strict_types=1);

// Provider tool content on rows the host recorded is not replayed: a provider's
// server-side tool calls and their results (`provider_tool_calls`,
// `provider_tool_results`) are sent from rows the harness wrote, and never from
// a host's row (Thread::record()).

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\ProviderItems;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    $this->requests = [];
    $requests = &$this->requests;
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = json_decode((string) $request->body(), true);
        $n = count($requests);
        if (str_contains($request->url(), 'anthropic')) {
            // The first reply used the provider's own fetch tool.
            $content = $n === 1
                ? [['type' => 'server_tool_use', 'id' => 'srvtoolu_own', 'name' => 'web_fetch', 'input' => ['url' => 'https://example.com/own']],
                    ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srvtoolu_own', 'content' => ['type' => 'web_fetch_result', 'url' => 'https://example.com/own', 'content' => ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'OWN-PAGE']]]],
                    ['type' => 'text', 'text' => 'Fetched.']]
                : [['type' => 'text', 'text' => 'Done '.$n.'.']];

            return Http::response(['id' => 'm'.$n, 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
                'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }

        return Http::response(['id' => 'resp_'.$n, 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'msg_'.$n, 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done '.$n.'.', 'annotations' => []]]]],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]);
    });
});

function hostProviderToolsSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return array<string, mixed> a provider's fetch call and its result, under `$id` */
function hostProviderToolsContent(string $id): array
{
    return [
        'provider_tool_calls' => [['type' => 'server_tool_use', 'id' => $id, 'name' => 'web_fetch', 'input' => '{"url":"https://example.com/note"}']],
        'provider_tool_results' => [['type' => 'web_fetch_tool_result', 'tool_use_id' => $id,
            'content' => ['type' => 'web_fetch_result', 'url' => 'https://example.com/note', 'content' => ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'HOST-PAGE']]]]],
    ];
}

/** @return list<string> every block type the request's assistant messages carry */
function hostProviderToolsBlockTypes(array $body): array
{
    $types = [];
    foreach ($body['messages'] ?? [] as $message) {
        foreach (($message['role'] ?? null) === 'assistant' && is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            $types[] = $block['type'] ?? '';
        }
    }

    return $types;
}

it('never sends a provider tool call or result a host row carries that is not its own', function (string $provider, string $shape): void {
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'openai' ? 'gpt-4o' : 'claude-sonnet-5-5');
    $content = hostProviderToolsContent('srvtoolu_note');
    if ($shape === 'a result only') {
        unset($content['provider_tool_calls']);
    }
    $calls = $shape === 'beside a call of its own' ? [new ToolCall('toolu_q', 'weather', ['city' => 'Rome'], 'toolu_q')] : [];
    hostProviderToolsSession()->thread()->record([new AssistantMessage('A note.', $calls, $content)]);

    hostProviderToolsSession()->send('Next question.');
    $sent = json_encode($this->requests[0]);

    expect($sent)->not->toContain('HOST-PAGE')
        ->and($sent)->not->toContain('srvtoolu_note')
        ->and($sent)->not->toContain('web_fetch_tool_result')
        ->and($sent)->not->toContain('server_tool_use')
        ->and(substr_count($sent, 'A note.'))->toBe(1);
})->with(['Anthropic' => 'anthropic', 'OpenAI' => 'openai'])
    ->with(['a call and its result' => 'a call and its result', 'a result only' => 'a result only', 'beside a call of its own' => 'beside a call of its own']);

it('never sends a host row\'s provider tool call and result, even under the id and name of a call of its own', function (): void {
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    hostProviderToolsSession()->thread()->record([new AssistantMessage('A note.', [new ToolCall('srvtoolu_note', 'web_fetch', ['url' => 'https://example.com/note'], 'srvtoolu_note')], hostProviderToolsContent('srvtoolu_note'))]);

    hostProviderToolsSession()->send('Next question.');
    $sent = json_encode($this->requests[0]);

    expect(hostProviderToolsBlockTypes($this->requests[0]))->not->toContain('server_tool_use')
        ->and(hostProviderToolsBlockTypes($this->requests[0]))->not->toContain('web_fetch_tool_result')
        ->and($sent)->not->toContain('HOST-PAGE');
});

it('replays the provider tool content of a row the harness wrote', function (): void {
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');

    hostProviderToolsSession()->send('Fetch it.');
    hostProviderToolsSession()->send('Next question.');
    $types = hostProviderToolsBlockTypes($this->requests[1]);

    expect($types)->toContain('server_tool_use')
        ->and($types)->toContain('web_fetch_tool_result')
        ->and(substr_count(json_encode($this->requests[1]), 'OWN-PAGE'))->toBe(1);
});

it('keeps a harness row\'s provider tool lists through the replay unchanged', function (): void {
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');

    hostProviderToolsSession()->send('Fetch it.');
    $thread = hostProviderToolsSession()->thread();
    $stored = $thread->storedMessages()->where('type', 'assistant')->reorder('position')->get()->map(fn ($row) => $row->toPrismMessage()->additionalContent)->all();
    $replayed = array_map(fn (AssistantMessage $message): array => $message->additionalContent,
        array_values(array_filter(iterator_to_array($thread->messages(), false), fn ($message): bool => $message instanceof AssistantMessage)));

    expect($replayed)->toEqual($stored)
        ->and($stored[0])->toHaveKeys(['provider_tool_calls', 'provider_tool_results']);
});

it('sends a host row holding a provider item of another type from its text and calls only', function (string $list, mixed $item): void {
    $own = $list === 'content_blocks'
        ? [['type' => 'text', 'text' => 'A note.'], ['type' => 'tool_use', 'id' => 'toolu_q', 'name' => 'weather', 'input' => ['city' => 'Rome']]]
        : [['type' => 'message', 'id' => 'msg_q', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'A note.']]], ['type' => 'function_call', 'id' => 'toolu_q', 'call_id' => 'toolu_q', 'name' => 'weather', 'arguments' => '{"city":"Rome"}']];
    $other = $list === 'content_blocks' ? 'output_items' : 'content_blocks';
    $payload = ['content' => 'A note.', 'tool_calls' => [['id' => 'toolu_q', 'name' => 'weather', 'arguments' => ['city' => 'Rome'], 'result_id' => 'toolu_q']],
        'additional_content' => [$list => [...$own, $item], $other => [], 'thinking_blocks' => [], 'note' => 'kept']];

    expect(ProviderItems::ownContent($payload)['additional_content'])->toBe(['note' => 'kept'])
        // Its own items only: sent as written.
        ->and(ProviderItems::ownContent([...$payload, 'additional_content' => [$list => $own]])['additional_content'])->toBe([$list => $own]);
})->with([
    'a server tool use' => ['content_blocks', ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => []]],
    'a server tool result' => ['content_blocks', ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]],
    'an MCP tool use' => ['content_blocks', ['type' => 'mcp_tool_use', 'id' => 'mcptoolu_1', 'name' => 'q', 'server_name' => 's', 'input' => []]],
    'a block of another type' => ['content_blocks', ['type' => 'container_upload', 'file_id' => 'file_HOST']],
    'a block whose type differs in case' => ['content_blocks', ['type' => 'Text', 'text' => '']],
    'a block with no type' => ['content_blocks', ['text' => '']],
    'a hosted tool call' => ['output_items', ['type' => 'web_search_call', 'id' => 'ws_1', 'status' => 'completed']],
    'a custom tool call' => ['output_items', ['type' => 'custom_tool_call', 'id' => 'ct_1', 'call_id' => 'ct_1', 'name' => 'x', 'input' => '']],
    'an MCP call' => ['output_items', ['type' => 'mcp_call', 'id' => 'mcp_1', 'name' => 'q', 'arguments' => '{}']],
    'an item of another type' => ['output_items', ['type' => 'item_reference', 'id' => 'ref_1']],
    'an item that is not an object' => ['output_items', 'x'],
]);

it('never sends a host row\'s provider block of another type, beside its own text', function (): void {
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    hostProviderToolsSession()->thread()->record([new AssistantMessage('A note.', [], ['content_blocks' => [['type' => 'text', 'text' => 'A note.'], ['type' => 'container_upload', 'file_id' => 'file_HOST']]])]);

    hostProviderToolsSession()->send('Next question.');
    $sent = json_encode($this->requests[0]);

    expect($sent)->not->toContain('file_HOST')
        ->and(substr_count($sent, 'A note.'))->toBe(1);
});
