<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\StoredItemKinds;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ProviderToolCall;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

// The one classification of stored provider content the harness applies
// (resources/stored-item-kinds.json, a byte-identical copy of the canonical
// file). Every kind's example and every vector is stored in a
// thread the harness wrote and sent through a session, and the assertions
// read only the refusal code, the request count and the bytes sent.

const STORED_ITEM_KINDS_SHA256 = 'b9257808cf35d97fe549d9ba82c58bd8df22cea0d2baa98ced9a7aa11b52ea1c';

function storedItemKinds(): array
{
    return json_decode((string) file_get_contents(StoredItemKinds::path()), true, 512, JSON_THROW_ON_ERROR);
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-ant-test');
    config()->set('prism-harness.agent.modes.chat.tools', []);
    $this->requests = [];
    $requests = &$this->requests;
    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = json_decode((string) $request->body(), true);
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                'content' => [['type' => 'text', 'text' => 'ok']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }
        if (str_contains($request->url(), 'chat/completions')) {
            return Http::response(['id' => 'c_1', 'object' => 'chat.completion', 'model' => 'gpt-4o',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
        }

        return Http::response(['id' => 'resp_n', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => [['id' => 'msg_n', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'ok', 'annotations' => []]]]]]);
    });
});

/**
 * Send a thread whose stored assistant turn (as the harness wrote it) holds
 * `$entries`, with the one tool call an entry may be, answered.
 *
 * @param  list<mixed>  $entries
 * @return array{code: ?string, requests: int, body: ?array<string, mixed>}
 */
function storedItemKindsSend(string $provider, array $entries): array
{
    $anthropic = $provider === 'anthropic';
    config()->set('prism-harness.agent.provider', $anthropic ? 'anthropic' : 'openai');
    config()->set('prism-harness.agent.model', $anthropic ? 'claude-sonnet-5-5' : 'gpt-4o');
    $calls = [];
    foreach ($entries as $entry) {
        if (is_array($entry) && $anthropic && ($entry['type'] ?? null) === 'tool_use') {
            $calls[] = new ToolCall((string) $entry['id'], (string) $entry['name'], $entry['input'], null);
        }
        if (is_array($entry) && ! $anthropic && ($entry['type'] ?? null) === 'function_call') {
            $calls[] = new ToolCall((string) ($entry['id'] ?? ''), (string) ($entry['name'] ?? ''), (string) ($entry['arguments'] ?? ''), isset($entry['call_id']) ? (string) $entry['call_id'] : null);
        }
    }
    // The row's own text is the text its content carries.
    $text = '';
    foreach ($entries as $entry) {
        if (is_array($entry) && $anthropic && ($entry['type'] ?? null) === 'text' && is_string($entry['text'] ?? null)) {
            $text .= $entry['text'];
        }
        if (is_array($entry) && ! $anthropic && ($entry['type'] ?? null) === 'message' && ($entry['role'] ?? 'assistant') === 'assistant') {
            foreach (is_array($entry['content'] ?? null) ? $entry['content'] : [] as $part) {
                $text .= is_array($part) && is_string($part['text'] ?? null) ? $part['text'] : '';
            }
        }
    }
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $rows = [['user', ['content' => 'q', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', [...MessageMapper::toArray(new AssistantMessage($text, $calls, [])), 'additional_content' => [StoredItemKinds::FIELDS[$anthropic ? 'anthropic' : 'openai_responses'] => $entries]]]];
    if ($calls !== []) {
        $rows[] = ['tool_result', MessageMapper::toArray(new ToolResultMessage(array_map(fn (ToolCall $call): ToolResult => new ToolResult($call->id, $call->name, [], 'ok', $call->resultId), $calls)))];
    }
    foreach ($rows as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->forgetInstance(PrismHarness::class);
    $before = count(test()->requests);
    try {
        app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('e');
    } catch (Throwable $failure) {
        return ['code' => $failure instanceof HasErrorCode ? $failure->code() : 'raw:'.$failure::class, 'requests' => count(test()->requests) - $before, 'body' => null];
    }

    return ['code' => null, 'requests' => count(test()->requests) - $before, 'body' => test()->requests[$before] ?? null];
}

/** What reached the wire as the stored turn's content. */
function storedItemKindsOnWire(string $provider, array $body): array
{
    if ($provider === 'anthropic') {
        foreach ($body['messages'] ?? [] as $message) {
            if (($message['role'] ?? null) === 'assistant') {
                return is_array($message['content']) ? $message['content'] : [];
            }
        }

        return [];
    }

    return array_values(array_filter($body['input'] ?? [], fn (array $item): bool => ($item['role'] ?? null) !== 'user' && ($item['role'] ?? null) !== 'system' && ($item['type'] ?? null) !== 'function_call_output'));
}

function storedItemKindsExpect(string $provider, mixed $item, string $expected, array $alongside = []): void
{
    $outcome = storedItemKindsSend($provider, [...$alongside, $item]);
    // The arguments of a call are written anew: their value is compared, not their text.
    $read = static fn (mixed $entry): mixed => is_array($entry) && is_string($entry['arguments'] ?? null)
        ? [...$entry, 'arguments' => json_decode($entry['arguments'], true, flags: JSON_THROW_ON_ERROR)] : $entry;
    if (in_array($expected, ['replayed', 'provider_run_replayed'], true)) {
        expect($outcome['code'])->toBeNull()->and($outcome['requests'])->toBe(1)
            ->and(array_map($read, storedItemKindsOnWire($provider, $outcome['body'])))->toContain($read($item));
    } elseif ($expected === 'provider_run_not_sent') {
        expect($outcome['code'])->toBeNull()->and($outcome['requests'])->toBe(1)
            ->and(json_encode($outcome['body']))->not->toContain(json_encode($item['type']));
    } else {
        expect($outcome['code'])->toBe('unreplayable_stored_content')->and($outcome['requests'])->toBe(0);
    }
}

it('has the canonical bytes of the shared classification', function (): void {
    expect(hash_file('sha256', StoredItemKinds::path()))->toBe(STORED_ITEM_KINDS_SHA256);
});

it('names only its own classes', function (): void {
    $list = storedItemKinds();
    foreach ($list['providers'] as $provider) {
        foreach ($provider['kinds'] as $kind) {
            expect($list['classes'])->toContain($kind['class']);
        }
    }
    foreach ($list['vectors'] as $vector) {
        expect($list['classes'])->toContain($vector['expected']);
    }
});

dataset('stored item kinds', function (): array {
    $rows = [];
    foreach (storedItemKinds()['providers'] as $provider => $rules) {
        foreach ($rules['kinds'] as $i => $kind) {
            $rows["{$provider} {$i} {$kind['kind']} ".($kind['when'] ?? '')] = [$provider, $kind['example'], $kind['class'], $kind['with'] ?? []];
        }
    }

    return $rows;
});

dataset('stored item vectors', function (): array {
    $rows = [];
    foreach (storedItemKinds()['vectors'] as $i => $vector) {
        $rows["vector {$i} {$vector['provider']} ".json_encode($vector['item'])] = [$vector['provider'], $vector['item'], $vector['expected'], []];
    }

    return $rows;
});

it('handles each kind as its class when a thread holding it is sent', function (string $provider, mixed $item, string $expected, array $alongside): void {
    storedItemKindsExpect($provider, $item, $expected, $alongside);
})->with('stored item kinds');

it('handles each vector as its expected class when a thread holding it is sent', function (string $provider, mixed $item, string $expected, array $alongside): void {
    storedItemKindsExpect($provider, $item, $expected, $alongside);
})->with('stored item vectors');

it('marks for recovery a stored step holding a call the client would run beside its content, and sends the thread once recovered', function (): void {
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $computer = ['id' => 'cu_1', 'type' => 'computer_call', 'status' => 'completed', 'call_id' => 'call_7', 'action' => ['type' => 'click', 'x' => 1, 'y' => 1], 'pending_safety_checks' => []];
    $rows = [['user', ['content' => 'q', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', MessageMapper::toArray(new AssistantMessage('Done.', [], ['provider_tool_calls' => [new ProviderToolCall('cu_1', 'computer_call', 'completed', $computer)]]))]];
    foreach ($rows as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->forgetInstance(PrismHarness::class);
    $send = function (): ?string {
        app()->forgetInstance(PrismHarness::class);
        try {
            app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('e');
        } catch (Throwable $failure) {
            return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
        }

        return null;
    };

    expect($send())->toBe('unreplayable_stored_content')->and($this->requests)->toBe([]);

    $marked = app(PrismHarness::class)->recoverRepeatedIdSteps(Thread::query()->firstOrFail());

    expect(array_column($marked, 'position'))->toBe([2])
        ->and($send())->toBeNull()
        ->and(json_encode($this->requests))->not->toContain('computer_call');
});

// Written here by hand rather than read from the shared file, so that an edit
// to the file that turns a refused kind into a sent one, or a sent one into a
// refused one, fails here as well as on the file's bytes.
dataset('kinds refused whatever the shared file says', [
    'an Anthropic tool result' => ['anthropic', ['type' => 'tool_result', 'tool_use_id' => 'toolu_9', 'content' => 'x']],
    'an Anthropic image' => ['anthropic', ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/a.png']]],
    'an Anthropic document' => ['anthropic', ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'x']]],
    'an Anthropic search result' => ['anthropic', ['type' => 'search_result', 'source' => 's', 'title' => 't', 'content' => [['type' => 'text', 'text' => 'x']]]],
    'a Responses message from the user' => ['openai_responses', ['type' => 'message', 'role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'x']]]],
    'a Responses function call output' => ['openai_responses', ['type' => 'function_call_output', 'call_id' => 'call_9', 'output' => 'x']],
    'a Responses computer call' => ['openai_responses', ['type' => 'computer_call', 'id' => 'cu_9', 'call_id' => 'call_9', 'status' => 'completed', 'action' => ['type' => 'click', 'x' => 1, 'y' => 1], 'pending_safety_checks' => []]],
    'a Responses computer call output' => ['openai_responses', ['type' => 'computer_call_output', 'call_id' => 'call_9', 'output' => ['type' => 'computer_screenshot', 'image_url' => 'https://example.com/a.png']]],
    'a Responses local shell call' => ['openai_responses', ['type' => 'local_shell_call', 'id' => 'ls_9', 'call_id' => 'call_9', 'status' => 'completed', 'action' => ['type' => 'exec', 'command' => ['ls'], 'env' => []]]],
    'a Responses local shell call output' => ['openai_responses', ['type' => 'local_shell_call_output', 'id' => 'ls_9', 'output' => 'x']],
    'a Responses apply patch call' => ['openai_responses', ['type' => 'apply_patch_call', 'id' => 'ap_9', 'call_id' => 'call_9', 'status' => 'completed', 'operation' => ['type' => 'delete_file', 'path' => 'a']]],
    'a Responses apply patch call output' => ['openai_responses', ['type' => 'apply_patch_call_output', 'call_id' => 'call_9', 'status' => 'completed']],
    'a Responses custom tool call' => ['openai_responses', ['type' => 'custom_tool_call', 'id' => 'ct_9', 'call_id' => 'call_9', 'name' => 'n', 'input' => 'x']],
    'a Responses custom tool call output' => ['openai_responses', ['type' => 'custom_tool_call_output', 'call_id' => 'call_9', 'output' => 'x']],
    'a Responses MCP approval response' => ['openai_responses', ['type' => 'mcp_approval_response', 'approval_request_id' => 'mr_9', 'approve' => true]],
    'a Responses shell call run by the client' => ['openai_responses', ['type' => 'shell_call', 'id' => 'sh_9', 'call_id' => 'call_9', 'status' => 'completed', 'action' => ['commands' => ['ls']], 'environment' => ['type' => 'local']]],
    'a Responses tool search run by the client' => ['openai_responses', ['type' => 'tool_search_call', 'id' => 'ts_9', 'call_id' => 'call_9', 'status' => 'completed', 'execution' => 'client', 'arguments' => []]],
]);

it('refuses with a code and sends nothing for a stored kind the client runs or only a user sends', function (string $provider, array $item): void {
    $outcome = storedItemKindsSend($provider, [$item]);

    expect($outcome['code'])->toBe('unreplayable_stored_content')->and($outcome['requests'])->toBe(0);
})->with('kinds refused whatever the shared file says');

dataset('kinds sent back whatever the shared file says', [
    'Anthropic text' => ['anthropic', ['type' => 'text', 'text' => 'Done.']],
    'Anthropic thinking' => ['anthropic', ['type' => 'thinking', 'thinking' => 't', 'signature' => 's']],
    'Anthropic redacted thinking' => ['anthropic', ['type' => 'redacted_thinking', 'data' => 'd']],
    'a Responses assistant message' => ['openai_responses', ['type' => 'message', 'id' => 'msg_9', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]],
    'Responses reasoning' => ['openai_responses', ['type' => 'reasoning', 'id' => 'rs_9', 'summary' => []]],
]);

it('sends back as stored a kind its own turn writes', function (string $provider, array $item): void {
    $outcome = storedItemKindsSend($provider, [$item]);

    expect($outcome['code'])->toBeNull()->and($outcome['requests'])->toBe(1)
        ->and(storedItemKindsOnWire($provider, $outcome['body']))->toContain($item);
})->with('kinds sent back whatever the shared file says');

/**
 * Send a chat to OpenAI whose last answer came from Anthropic and keeps
 * `$calls` beside its text. Returns the refusal code, or null when it is sent.
 *
 * @param  list<mixed>  $calls
 */
function storedItemKindsMovedToOpenAi(string $format, array $calls): ?string
{
    config()->set('prism.providers.openai.api_format', $format);
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $blocks = [
        ['type' => 'mcp_tool_use', 'id' => 'mcptoolu_1', 'name' => 'thermometer', 'server_name' => 's', 'input' => ['place' => 'Bonn']],
        ['type' => 'mcp_tool_result', 'tool_use_id' => 'mcptoolu_1', 'is_error' => false, 'content' => [['type' => 'text', 'text' => 'READ BY THE TOOL']]],
        ['type' => 'text', 'text' => 'It is 21 degrees.'],
    ];
    $rows = [['user', ['content' => 'q', 'additional_content' => [], 'additional_attributes' => []]],
        ['assistant', MessageMapper::toArray(new AssistantMessage('It is 21 degrees.', [], ['content_blocks' => $blocks, 'provider_tool_calls' => $calls]))]];
    foreach ($rows as $i => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $session->thread()->getKey(), 'position' => $i + 1, 'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->forgetInstance(PrismHarness::class);
    try {
        app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('e');
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : 'raw:'.$failure::class;
    }

    return null;
}

it('sends the text of an answer in which Anthropic ran a tool to OpenAI, and nothing of the tool', function (array $calls, string $format): void {
    expect(storedItemKindsMovedToOpenAi($format, $calls))->toBeNull()
        ->and($this->requests)->toHaveCount(1);

    $sent = (string) json_encode($this->requests[0]);
    expect($sent)->toContain('It is 21 degrees.');
    foreach (['toolu_', 'thermometer', 'web_search', 'READ BY THE TOOL', 'mcp_tool', 'server_tool_use'] as $ofTheTool) {
        expect($sent)->not->toContain($ofTheTool);
    }
})->with([
    'a call' => [[['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"weather"}']]],
    'a result' => [[new ProviderToolCall('mcptoolu_1', 'mcp_tool_result', 'completed',
        ['type' => 'mcp_tool_result', 'tool_use_id' => 'mcptoolu_1', 'is_error' => false, 'content' => [['type' => 'text', 'text' => 'READ BY THE TOOL']]])]],
])->with(['responses', 'chat_completions']);

it('sends nothing to OpenAI when what is kept beside the text is anything else', function (array $kept, string $format): void {
    // Beside a call Anthropic ran, which alone does not stop the chat.
    $calls = [['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => '{"query":"weather"}'], $kept];

    expect(storedItemKindsMovedToOpenAi($format, $calls))->toBe('unreplayable_stored_content')
        ->and($this->requests)->toBe([]);
})->with([
    'a kind no list names' => [['type' => 'weather_report', 'text' => 'x']],
    'a kind no list names, shaped like a tool result' => [['type' => 'weather_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]],
    'a call for the application' => [['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'pay', 'input' => ['to' => 'ALICE']]],
    'a result from the application' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_9', 'content' => 'x']],
    'a call for a computer the client runs' => [['type' => 'computer_call', 'id' => 'cu_9', 'call_id' => 'call_9', 'status' => 'completed']],
    'an entry with no type' => [['id' => 'srvtoolu_2', 'name' => 'web_search', 'input' => '{}']],
    'an entry whose type key is not plain' => [['Type' => 'server_tool_use', 'id' => 'srvtoolu_2', 'name' => 'web_search', 'input' => '{}']],
])->with(['responses', 'chat_completions']);
