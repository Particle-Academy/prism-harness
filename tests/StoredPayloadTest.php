<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\StoredPayload;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Enums\Citations\CitationSourcePositionType;
use Prism\Prism\Enums\Citations\CitationSourceType;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\Citation;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolOutput;
use Tests\Fixtures\Participant;

// A stored turn is replayed to the provider as it was stored: an empty JSON
// object stays an object, a list stays a list, and a map that only looks like
// a stored value object is data, returned as it was.

function storedSetUp(): void
{
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'p');
    app(ToolRegistry::class)->registerMany([(new Tool)->as('lookup')->for('Look up')->using(fn (): string => 'found')]);
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup']);
}

function storedReply(string $text): string
{
    return (string) json_encode(['id' => 'msg_next', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
}

/**
 * Stores $rows (payloads given as JSON text, so `{}` and `[]` are exact),
 * sends a next turn, and returns core's request body decoded with objects kept.
 *
 * @param  list<array{0: string, 1: string}>  $rows  [type, payload JSON]
 */
function storedNextTurnBody(array $rows): stdClass
{
    storedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(storedReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    foreach ($rows as $index => [$type, $json]) {
        // The runtime's own rows: their provider content is replayed whole.
        $session->thread()->storedMessages()->create(['position' => $index + 1, 'type' => $type, 'payload' => json_decode($json)])
            ->forceFill(['harness_written' => true])->save();
    }

    $session->send('next');

    $body = json_decode((string) Http::recorded()->all()[0][0]->body());
    expect($body)->toBeInstanceOf(stdClass::class);

    return $body;
}

/** The replayed assistant content block of $type, as core sent it. */
function storedSentBlock(stdClass $body, string $type): stdClass
{
    foreach ($body->messages as $message) {
        if ($message->role === 'assistant' && is_array($message->content)) {
            foreach ($message->content as $block) {
                if ($block->type === $type) {
                    return $block;
                }
            }
        }
    }
    throw new RuntimeException("no replayed {$type} block was sent: ".json_encode($body->messages));
}

$userRow = fn (string $text): array => ['user', (string) json_encode(['content' => $text, 'additional_content' => [], 'additional_attributes' => []])];

it('replays a stored empty object as an object, and a stored list as a list', function () use ($userRow): void {
    $blocks = '[{"type":"thinking","thinking":"plan","signature":"EqQBCkgIARABGAIiQL+/sig=="},'
        .'{"type":"text","text":"Looking."},'
        .'{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":{}},'
        .'{"type":"web_search_tool_result","tool_use_id":"srvtoolu_1","content":[{"type":"web_search_result","url":"u","title":"t","encrypted_content":"x","page_age":null,"meta":{},"tags":[]}]}]';
    $body = storedNextTurnBody([
        $userRow('hi'),
        ['assistant', '{"content":"Looking.","tool_calls":[],"tool_approval_requests":[],"additional_content":{"content_blocks":'.$blocks.'}}'],
    ]);

    $result = storedSentBlock($body, 'web_search_tool_result')->content[0];
    expect($result->meta)->toBeInstanceOf(stdClass::class)
        ->and($result->tags)->toBe([])
        ->and(storedSentBlock($body, 'server_tool_use')->input)->toBeInstanceOf(stdClass::class)
        // A thinking block is sent byte for byte as signed.
        ->and(json_encode(storedSentBlock($body, 'thinking')))->toBe('{"type":"thinking","thinking":"plan","signature":"EqQBCkgIARABGAIiQL+\/sig=="}');
});

it('replays an empty object inside a stored tool result as an object', function () use ($userRow): void {
    $body = storedNextTurnBody([
        $userRow('hi'),
        ['assistant', '{"content":"","tool_calls":[{"id":"toolu_1","name":"lookup","arguments":{},"result_id":null,"reasoning_id":null,"reasoning_summary":null}],"tool_approval_requests":[],'
            .'"additional_content":{"content_blocks":[{"type":"tool_use","id":"toolu_1","name":"lookup","input":{}}]}}'],
        ['tool_result', '{"tool_results":[{"tool_call_id":"toolu_1","tool_name":"lookup","args":{},"result":{"rows":[],"meta":{}},"tool_call_result_id":null,"artifacts":[]}],"tool_approval_responses":[]}'],
    ]);

    $sent = null;
    foreach ($body->messages as $message) {
        foreach (is_array($message->content) ? $message->content : [] as $block) {
            if ($block->type === 'tool_result') {
                $sent = $block->content;
            }
        }
    }

    expect(json_encode($sent))->toBe('{"rows":[],"meta":{}}')
        ->and(storedSentBlock($body, 'tool_use')->input)->toBeInstanceOf(stdClass::class);
});

it('reads a map shaped like a stored value object back as data, wherever provider content holds one', function () use ($userRow): void {
    $usage = '{"__prism_class":"Prism\\\\Prism\\\\ValueObjects\\\\Usage","__prism_props":{"promptTokens":1,"completionTokens":2}}';
    $bogus = '{"__prism_class":"Prism\\\\Prism\\\\ValueObjects\\\\Usage","__prism_props":{"nope":"x"}}';
    $foreign = '{"__prism_class":"App\\\\Evil","__prism_props":{}}';
    $input = '{"q":'.$usage.',"r":'.$bogus.',"s":'.$foreign.'}';
    $body = storedNextTurnBody([
        $userRow('hi'),
        ['assistant', '{"content":"","tool_calls":[{"id":"toolu_1","name":"lookup","arguments":'.$input.',"result_id":null,"reasoning_id":null,"reasoning_summary":null}],"tool_approval_requests":[],'
            .'"additional_content":{"content_blocks":[{"type":"tool_use","id":"toolu_1","name":"lookup","input":'.$input.'},'
            .'{"type":"web_fetch_tool_result","tool_use_id":"srvtoolu_9","content":'.$foreign.'}]}}'],
        ['tool_result', '{"tool_results":[{"tool_call_id":"toolu_1","tool_name":"lookup","args":{},"result":"found","tool_call_result_id":null,"artifacts":[]}],"tool_approval_responses":[]}'],
    ]);

    // The input the model chose is replayed as it ran, byte for byte.
    expect(json_encode(storedSentBlock($body, 'tool_use')->input))->toBe(json_encode(json_decode($input)));
});

it('reads a class record in provider content as the same array, on its own', function (): void {
    $record = ['__prism_class' => 'Prism\Prism\ValueObjects\Usage', '__prism_props' => ['promptTokens' => 1, 'completionTokens' => 2]];
    $foreign = ['__prism_class' => 'App\Evil', '__prism_props' => []];
    $content = ['content_blocks' => [
        ['type' => 'tool_use', 'id' => 'c1', 'name' => 't', 'input' => ['q' => $record, 'f' => $foreign]],
        ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srv_1', 'content' => $record],
    ], 'output_items' => [['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'c1', 'name' => 't', 'arguments' => '{}', 'extra' => $foreign]]];
    $stored = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('', [], $content))), true);

    expect(MessageMapper::fromArray('assistant', $stored)->additionalContent)->toBe($content);
});

it('round-trips a stored value object at each position the harness writes one', function (): void {
    // additional_content.citations[i]: a citation part, its citations, and their enums.
    $part = new MessagePartWithCitations('cited', [new Citation(CitationSourceType::Url, 'https://example.test', 'text', 'title',
        CitationSourcePositionType::Character, 0, 4, ['raw' => ['__prism_class' => 'App\Evil', '__prism_props' => []]])], ['provider' => ['k' => 'v']]);
    $stored = json_decode((string) json_encode(MessageMapper::toArray(new AssistantMessage('cited', [], ['citations' => [$part]]))), true);

    $read = MessageMapper::fromArray('assistant', $stored)->additionalContent['citations'][0];

    expect($read)->toBeInstanceOf(MessagePartWithCitations::class)
        ->and($read->outputText)->toBe('cited')
        ->and($read->additionalContent)->toBe(['provider' => ['k' => 'v']])
        ->and($read->citations[0])->toBeInstanceOf(Citation::class)
        ->and($read->citations[0]->sourceType)->toBe(CitationSourceType::Url)
        ->and($read->citations[0]->sourcePositionType)->toBe(CitationSourcePositionType::Character)
        // A citation's own provider content is data, even when it looks like a record.
        ->and($read->citations[0]->additionalContent)->toBe(['raw' => ['__prism_class' => 'App\Evil', '__prism_props' => []]]);
});

it('stores a turn read back exactly as it was read, empty objects and lists included', function (): void {
    $assistant = '{"content":"x","tool_calls":[{"id":"toolu_1","name":"lookup","arguments":{},"result_id":null,"reasoning_id":null,"reasoning_summary":null}],'
        .'"additional_content":{"content_blocks":[{"type":"text","text":"x","citations":[]},{"type":"tool_use","id":"toolu_1","name":"lookup","input":{}},'
        .'{"type":"web_search_tool_result","tool_use_id":"srv_1","content":[{"type":"web_search_result","meta":{},"tags":[]}]}],'
        .'"output_items":[{"type":"function_call","id":"fc_1","call_id":"call_1","name":"lookup","arguments":"{}","extra":{}}]},"tool_approval_requests":[]}';
    $result = '{"tool_results":[{"tool_call_id":"toolu_1","tool_name":"lookup","args":{},"result":{"rows":[],"meta":{},"deep":[{"x":{}}]},"tool_call_result_id":null,"artifacts":[]}],"tool_approval_responses":[]}';

    foreach (['assistant' => $assistant, 'tool_result' => $result] as $type => $json) {
        $read = MessageMapper::fromArray($type, StoredPayload::decode($type, $json));

        expect(json_encode(MessageMapper::toArray($read)))->toBe(json_encode(json_decode($json)));
    }
});

it('refuses, with a code and nothing written, a host turn whose plain objects hold a value JSON cannot carry', function (Closure $content): void {
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    try {
        $session->thread()->record([new UserMessage('a'), new AssistantMessage('x', [], $content())]);
        $refusal = null;
    } catch (UnmappableContent $e) {
        $refusal = $e;
    }

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($refusal?->code())->toBe('unserialisable_value')
        ->and($session->thread()->storedMessages()->count())->toBe(0);
})->with([
    'a non-finite number in a plain object' => [fn (): array => ['content_blocks' => [['type' => 'text', 'text' => 'x', 'meta' => (object) ['f' => INF]]]]],
    'a resource in a plain object' => [fn (): array => ['content_blocks' => [['type' => 'text', 'text' => 'x', 'meta' => (object) ['r' => fopen('php://memory', 'r')]]]]],
    'a non-finite number in a host value object' => [fn (): array => ['citations' => [new MessagePartWithCitations('x', [], ['meta' => (object) ['f' => NAN]])]]],
]);

it('records a tool whose output holds a value JSON cannot carry as the tool failing, and the run carries on', function (): void {
    storedSetUp();
    config()->set('prism-harness.agent.modes.chat.tools', ['odd']);
    app(ToolRegistry::class)->register((new Tool)->as('odd')->for('Odd.')->withStringParameter('x', 'X')
        // A tool's text is a string; what else it returns travels in an artifact's metadata.
        ->using(fn (string $x): ToolOutput => new ToolOutput('LEAK text', [new Artifact('LEAK', 'text/plain', ['meta' => (object) ['f' => INF, 'tag' => 'LEAK']])])));
    Http::preventStrayRequests();
    Http::fakeSequence()
        ->push((string) json_encode(['id' => 'm1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'odd', 'input' => ['x' => 'y']]],
            'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]))
        ->push(storedReply('done'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $reply = $session->send('go');

    $results = [];
    foreach ($session->thread()->storedMessages()->orderBy('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            $results[] = $result['result'];
        }
    }
    $sent = implode('', array_map(fn (array $pair): string => (string) $pair[0]->body(), Http::recorded()->all()));

    expect($reply->text())->toBe('done')
        ->and($results)->toBe(["The tool's result could not be serialised, so it was not recorded."])
        ->and($sent)->not->toContain('LEAK');
});
