<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\InconsistentHostValue;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Harness\Flow\PrismLlmClient;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\ProviderItems;
use Prism\Harness\Support\StepRows;
use Prism\Harness\Support\StoredPayload;
use Prism\Harness\Support\ValueObjectMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Harness\Voice\VoiceExchange;
use Prism\Prism\Audio\AudioResponse;
use Prism\Prism\Enums\Citations\CitationSourcePositionType;
use Prism\Prism\Enums\Citations\CitationSourceType;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Providers\Anthropic\ValueObjects\LegacyAnthropicCitation;
use Prism\Prism\Providers\Anthropic\ValueObjects\LegacyAnthropicMessagePartWithCitations;
use Prism\Prism\Providers\Gemini\ValueObjects\MessagePartWithSearchGroundings;
use Prism\Prism\Providers\Gemini\ValueObjects\SearchGrounding;
use Prism\Prism\Providers\OpenAI\Maps\CitationsMapper;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\Citation;
use Prism\Prism\ValueObjects\GeneratedAudio;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ProviderToolCall;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolOutput;
use Prism\Prism\ValueObjects\ToolResult;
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

// End to end through the runtime's own write and read, on the database store
// (in-memory SQLite): a reply's server tool use with an empty input is stored
// by the run, read back, and sent on the next turn as an object (Anthropic
// requires one). An empty object inside its result is sent back as the same
// container core handed the harness: the store keeps what it was given, and
// core 0.157 hands it an object.
it('sends a server tool use input and an empty result object the run stored back as objects on the next turn', function (): void {
    storedSetUp();
    Http::preventStrayRequests();
    expect(config('prism-harness.stores.durable'))->toBe('database');
    $reply = '{"id":"msg_1","type":"message","role":"assistant","model":"claude-sonnet-5-5","content":['
        .'{"type":"server_tool_use","id":"srvtoolu_1","name":"web_search","input":{}},'
        .'{"type":"web_search_tool_result","tool_use_id":"srvtoolu_1","content":[{"type":"web_search_result","url":"u","title":"t","encrypted_content":"x","page_age":null,"meta":{}}]},'
        .'{"type":"text","text":"Found it."}],'
        .'"stop_reason":"end_turn","stop_sequence":null,"usage":{"input_tokens":3,"output_tokens":2}}';
    Http::fakeSequence()->push($reply)->push(storedReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $given = $session->send('look it up')->response->additionalContent['content_blocks'][1]['content'][0]['meta'] ?? null;
    $session->send('next');

    $body = json_decode((string) Http::recorded()->all()[1][0]->body());
    $sent = storedSentBlock($body, 'web_search_tool_result')->content[0]->meta;
    expect($body)->toBeInstanceOf(stdClass::class)
        ->and(storedSentBlock($body, 'server_tool_use')->input)->toBeInstanceOf(stdClass::class)
        ->and($given === [] ? $sent : get_debug_type($sent))->toBe($given === [] ? [] : get_debug_type($given));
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

// ONE refusal for every value a host turn holds that JSON cannot carry,
// wherever in the turn it sits: the same code and the same sentence, and no
// row of the turn written.
it('refuses any host turn holding a value JSON cannot carry, with one code and one sentence, and writes none of it', function (Closure $messages): void {
    storedSetUp();
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $session->thread()->record([new UserMessage('before')]);
    $before = $session->thread()->storedMessages()->orderBy('position')->get()->map(fn ($row): array => [$row->type, $row->payload])->all();

    try {
        $session->thread()->record($messages());
        $refusal = null;
    } catch (Throwable $e) {
        $refusal = $e;
    }

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        // A consumer branching on the coded-failure contract catches it.
        ->and($refusal)->toBeInstanceOf(HasErrorCode::class)
        ->and($refusal instanceof UnmappableContent ? $refusal->code() : null)->toBe('unserialisable_value')
        ->and($refusal?->getMessage())->toBe('A value in this message cannot be stored as JSON, so the message was not recorded.')
        ->and($session->thread()->storedMessages()->orderBy('position')->get()->map(fn ($row): array => [$row->type, $row->payload])->all())->toBe($before);
})->with([
    'a user turn whose attributes hold a non-finite number' => [fn (): array => [new UserMessage('u', [], ['a' => INF])]],
    'an assistant turn whose text is not UTF-8' => [fn (): array => [new AssistantMessage("bad \xB1\x31")]],
    'a tool result whose arguments hold a non-finite number' => [fn (): array => [
        new AssistantMessage('', [new ToolCall('c9', 'lookup', [])]),
        new ToolResultMessage([new ToolResult('c9', 'lookup', ['x' => INF], 'ok')]),
    ]],
    'a good turn before a bad one' => [fn (): array => [new UserMessage('u2'), new UserMessage('u3', [], ['a' => NAN])]],
    'a non-finite number in additional content' => [fn (): array => [new AssistantMessage('x', [], ['k' => (object) ['f' => INF]])]],
]);

// A call's arguments are the one place a value JSON cannot carry is not a
// refusal: core reads such arguments as malformed, and the call is stored as
// core stores a malformed call, with the value nowhere in the row.
it('stores a host tool call whose arguments hold a non-finite number as core stores a malformed call', function (): void {
    storedSetUp();
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $session->thread()->record([new UserMessage('u'), new AssistantMessage('', [new ToolCall('c1', 'lookup', ['x' => INF])])]);

    $call = $session->thread()->storedMessages()->where('type', 'assistant')->first()?->payload['tool_calls'][0] ?? null;
    expect($call['arguments'] ?? null)->toBe(']')
        ->and($call['arguments_malformed'] ?? null)->toBeTrue();
});

// The citation position holds citation parts and what a citation part holds,
// and nothing else: a host cannot have the harness rebuild any other class
// there, so a send never reads a file a stored record names.
function storedRecord(string $class, array $props): array
{
    return ['__prism_class' => $class, '__prism_props' => $props];
}

it('refuses a host turn naming at the citation position anything a citation part cannot hold, before anything is written', function (Closure $citation): void {
    $secret = sys_get_temp_dir().'/stored-payload-secret.txt';
    file_put_contents($secret, 'STOREDSECRETBYTES');
    storedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(storedReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    try {
        $session->thread()->record([new UserMessage('hi'), new AssistantMessage('a', [], ['citations' => [$citation($secret)]])]);
        $refusal = null;
    } catch (Throwable $e) {
        $refusal = $e;
    }
    @unlink($secret);

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($refusal instanceof UnmappableContent ? $refusal->code() : null)->toBe('unmappable_content')
        ->and($session->thread()->storedMessages()->count())->toBe(0)
        ->and(Http::recorded()->all())->toBe([]);
})->with([
    'an image with a local path' => [fn (string $secret): array => storedRecord('Prism\Prism\ValueObjects\Media\Image', ['localPath' => $secret, 'mimeType' => 'text/plain'])],
    'an image object' => [fn (string $secret): object => Image::fromLocalPath($secret, 'text/plain')],
    'an enum with no backing value' => [fn (): array => storedRecord('Prism\Prism\Enums\ToolChoice', ['value' => 'auto'])],
    'a citation enum on its own' => [fn (): array => storedRecord('Prism\Prism\Enums\Citations\CitationSourceType', ['value' => 'url'])],
    'a message' => [fn (): array => storedRecord('Prism\Prism\ValueObjects\Messages\UserMessage', ['content' => 'x'])],
    'an image inside a citation part' => [fn (string $secret): array => storedRecord(MessagePartWithCitations::class, ['outputText' => 'x',
        'citations' => [storedRecord('Prism\Prism\ValueObjects\Media\Image', ['localPath' => $secret, 'mimeType' => 'text/plain'])]])],
    'a pure enum as a citation source type' => [fn (): array => storedRecord(MessagePartWithCitations::class, ['outputText' => 'x',
        'citations' => [storedRecord(Citation::class, ['sourceType' => storedRecord('Prism\Prism\Enums\ToolChoice', ['value' => 'auto']), 'source' => 's'])]])],
]);

it('refuses on read a stored row naming at the citation position anything a citation part cannot hold', function (string $class): void {
    $row = ['content' => '', 'tool_calls' => [], 'tool_approval_requests' => [],
        'additional_content' => ['citations' => [storedRecord($class, ['value' => 'auto', 'localPath' => '/etc/hosts', 'mimeType' => 'text/plain'])]]];

    try {
        MessageMapper::fromArray('assistant', StoredPayload::decode('assistant', (string) json_encode($row)));
        $refusal = null;
    } catch (Throwable $e) {
        $refusal = $e;
    }

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($refusal instanceof UnmappableContent ? $refusal->code() : null)->toBe('unmappable_content');
})->with([
    'Prism\Prism\Enums\ToolChoice',
    'Prism\Prism\Enums\StructuredMode',
    'Prism\Prism\Enums\Citations\CitationSourceType',
    'Prism\Prism\ValueObjects\Media\Media',
    'Prism\Prism\ValueObjects\Media\Image',
    'Prism\Prism\ValueObjects\Messages\UserMessage',
    'Prism\Prism\ValueObjects\Usage',
    'Prism\Prism\Providers\Anthropic\Anthropic',
    'App\Elsewhere',
]);

it('still rebuilds every citation part core stores, with what it holds', function (Closure $part): void {
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $session->thread()->record([new UserMessage('hi'), new AssistantMessage('a', [], ['citations' => [$part()]])]);

    $row = $session->thread()->storedMessages()->where('type', 'assistant')->first();
    $read = MessageMapper::fromArray('assistant', $row?->payload ?? []);

    expect($read->additionalContent['citations'][0])->toEqual($part());
})->with([
    'a citation part' => [fn (): object => new MessagePartWithCitations('x', [new Citation(CitationSourceType::Url, 'https://a', sourcePositionType: CitationSourcePositionType::Character, sourceStartIndex: 1, sourceEndIndex: 2)])],
    'a legacy Anthropic citation part' => [fn (): object => new LegacyAnthropicMessagePartWithCitations('x', [new LegacyAnthropicCitation('char_location', 'c', 0, 1, 0, 'Doc', 'https://a')])],
    'a search grounding part' => [fn (): object => new MessagePartWithSearchGroundings('x', 0, 1, [new SearchGrounding('t', 'https://a', 0.5)])],
]);

// Text that is not UTF-8 has no JSON form either. Wherever a host's turn or
// decision holds it, the write is the same coded refusal, and nothing of it is
// stored or sent.
function storedUtf8Refusal(Closure $act): array
{
    try {
        $act();
    } catch (Throwable $e) {
        return [$e, $e instanceof HasErrorCode ? $e->code() : null, $e->getMessage()];
    }

    return [null, null, null];
}

function storedPayloadRows(Session $session): array
{
    return $session->thread()->storedMessages()->orderBy('position')->get()->map(fn ($row): array => [$row->type, $row->payload])->all();
}

it('refuses a host turn whose text is not UTF-8, wherever it sits, with nothing written and nothing sent', function (Closure $messages): void {
    storedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(storedReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $session->thread()->record([new UserMessage('before')]);
    $before = storedPayloadRows($session);

    [$refusal, $code, $message] = storedUtf8Refusal(fn () => $session->thread()->record($messages()));

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($code)->toBe('unserialisable_value')
        ->and($message)->toBe('A value in this message cannot be stored as JSON, so the message was not recorded.')
        ->and(storedPayloadRows($session))->toBe($before)
        ->and(Http::recorded()->all())->toBe([]);
})->with([
    'a user turn' => [fn (): array => [new UserMessage("bad \xB1\x31")]],
    'an assistant turn' => [fn (): array => [new AssistantMessage("bad \xB1\x31")]],
    'an assistant turn\'s additional content' => [fn (): array => [new AssistantMessage('x', [], ['content_blocks' => [['type' => 'text', 'text' => "bad \xB1\x31"]]])]],
]);

it('refuses a send whose text is not UTF-8, with nothing written and nothing sent', function (): void {
    storedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(storedReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    [$refusal, $code] = storedUtf8Refusal(fn () => $session->send("bad \xB1\x31"));

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($code)->toBe('unserialisable_value')
        ->and($session->thread()->storedMessages()->count())->toBe(0)
        ->and(Http::recorded()->all())->toBe([]);
});

it('refuses a decision whose reason is not UTF-8, with nothing written and the approval still pending', function (string $route): void {
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('search')->for('Search.')->withStringParameter('query', 'Query')->using(fn (string $query): string => 'today at 3pm'),
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')->using(fn (string $city): string => 'sunny'),
    ]);
    $fixture = fn (string $name): string => (string) file_get_contents(__DIR__.'/Fixtures/openai/'.$name.'.json');
    Http::preventStrayRequests();
    Http::fakeSequence()->push($fixture('tool-calls'))->push($fixture('after-tools'))->push($fixture('text-reply'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $pending = $session->send('What time is the game, and do I need a coat?')->pendingApprovals()[0];
    $before = storedPayloadRows($session);
    $sent = count(Http::recorded()->all());

    [$refusal, $code] = storedUtf8Refusal(fn () => $route === 'deny'
        ? $session->deny($pending, "bad \xB1\x31")
        : $session->decide([new ToolApprovalResponse($pending->approvalId, false, "bad \xB1\x31")]));

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($code)->toBe('unserialisable_value')
        ->and(storedPayloadRows($session))->toBe($before)
        ->and(count(Http::recorded()->all()))->toBe($sent)
        ->and($session->send('again')->pendingApprovals())->toBeArray();
})->with(['deny', 'decide']);

it('refuses a flow completion whose prompt or system text is not UTF-8, before any lock, row, lease or request', function (string $client, string $where): void {
    storedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(storedReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $llm = $client === 'session'
        ? $session->flowTools()->llmClient('anthropic', 'claude-sonnet-5-5')
        : new PrismLlmClient('anthropic', 'claude-sonnet-5-5');
    expect(Schema::hasTable('harness_run_leases'))->toBeTrue();
    $leases = fn (): int => DB::table('harness_run_leases')->count();

    [$refusal, $code, $message] = storedUtf8Refusal(fn () => $where === 'prompt'
        ? $llm->complete("bad \xB1\x31")
        : $llm->complete('fine', ['system' => "bad \xB1\x31"]));

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($code)->toBe('unserialisable_value')
        ->and($message)->toBe('A value in this message cannot be stored as JSON, so the message was not recorded.')
        ->and(Http::recorded()->all())->toBe([])
        ->and($session->thread()->storedMessages()->count())->toBe(0)
        ->and($leases())->toBe(0);
})->with(['session', 'no session'])->with(['prompt', 'system']);

it('refuses speech whose text is not UTF-8, before any request', function (): void {
    Http::preventStrayRequests();
    $fake = Prism::fake([new AudioResponse(audio: new GeneratedAudio(base64_encode('spoken'), 'audio/mpeg'))]);

    [$refusal, $code] = storedUtf8Refusal(fn () => (new VoiceExchange)->speak("bad \xB1\x31"));

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($code)->toBe('unserialisable_value')
        ->and(Http::recorded()->all())->toBe([]);
    $fake->assertCallCount(0);
});

/** Decodes a stored assistant row whose citations list is $citations; returns the refusal, or null. */
function storedCitationRead(array $citations): ?Throwable
{
    $row = ['content' => '', 'tool_calls' => [], 'tool_approval_requests' => [], 'additional_content' => ['citations' => $citations]];
    try {
        MessageMapper::fromArray('assistant', StoredPayload::decode('assistant', (string) json_encode($row)));
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

// A refusal names a class a stored row or a caller gave it, so it writes the
// name as core writes such text into a log: one quoted line, nothing in it as
// itself, and never longer than a short line.
it('names a stored class in a refusal as one quoted line, whatever the row holds', function (string $class, string $where): void {
    $refusal = $where === 'citation part'
        ? storedCitationRead([storedRecord($class, [])])
        : storedCitationRead([storedRecord(MessagePartWithCitations::class, ['outputText' => 'x', 'citations' => [
            storedRecord(Citation::class, ['sourceType' => storedRecord($class, ['value' => 'url']), 'source' => 's'])]])]);
    $message = $refusal?->getMessage() ?? '';

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($message)->not->toMatch('/[\x00-\x1F\x7F]/')
        ->and($message)->not->toContain("\u{2028}")
        ->and($message)->not->toContain("\u{202E}")
        ->and(strlen($message))->toBeLessThan(700)
        ->and(preg_match('//u', $message))->toBe(1);
})->with([
    'a newline' => "Evil\nINJECTED LOG LINE secret=abc",
    'a carriage return and a tab' => "Evil\r\tINJECTED",
    'a line separator' => "Evil\u{2028}INJECTED",
    'a bidi override' => "Evil\u{202E}DETCEJNI",
    '10 KB' => str_repeat('A', 10 * 1024),
])->with(['citation part', 'nested']);

// Each list inside a citation part holds only what that part holds: a
// citation part's citations are citations, a legacy part's are legacy
// citations, a grounding part's are groundings. Anything else there, a part
// included, is a malformed record.
it('refuses on read a citation part whose list holds anything but its own kind', function (Closure $part): void {
    $refusal = storedCitationRead([$part()]);

    expect($refusal)->toBeInstanceOf(UnmappableContent::class);
})->with([
    'a string among citations' => [fn (): array => storedRecord(MessagePartWithCitations::class, ['outputText' => 'x', 'citations' => ['evil']])],
    'a plain map among citations' => [fn (): array => storedRecord(MessagePartWithCitations::class, ['outputText' => 'x', 'citations' => [['a' => 1]]])],
    'citations as a map' => [fn (): array => storedRecord(MessagePartWithCitations::class, ['outputText' => 'x', 'citations' => ['k' => storedRecord(Citation::class, ['sourceType' => storedRecord(CitationSourceType::class, ['value' => 'url']), 'source' => 's'])]])],
    'a grounding part among citations' => [fn (): array => storedRecord(MessagePartWithCitations::class, ['outputText' => 'x', 'citations' => [
        storedRecord(MessagePartWithSearchGroundings::class, ['text' => 't', 'startIndex' => 0, 'endIndex' => 1, 'groundings' => []])]])],
    'a part among citations' => [fn (): array => storedRecord(MessagePartWithCitations::class, ['outputText' => 'x', 'citations' => [
        storedRecord(MessagePartWithCitations::class, ['outputText' => 'y', 'citations' => []])]])],
    'a legacy citation among citations' => [fn (): array => storedRecord(MessagePartWithCitations::class, ['outputText' => 'x', 'citations' => [
        storedRecord(LegacyAnthropicCitation::class, ['type' => 't', 'citedText' => 'c', 'startIndex' => 0, 'endIndex' => 1, 'documentIndex' => 0])]])],
    'a citation among a legacy part\'s citations' => [fn (): array => storedRecord(LegacyAnthropicMessagePartWithCitations::class, ['text' => 'x', 'citations' => [
        storedRecord(Citation::class, ['sourceType' => storedRecord(CitationSourceType::class, ['value' => 'url']), 'source' => 's'])]])],
    'a citation among groundings' => [fn (): array => storedRecord(MessagePartWithSearchGroundings::class, ['text' => 't', 'startIndex' => 0, 'endIndex' => 1, 'groundings' => [
        storedRecord(Citation::class, ['sourceType' => storedRecord(CitationSourceType::class, ['value' => 'url']), 'source' => 's'])]])],
    'a string among groundings' => [fn (): array => storedRecord(MessagePartWithSearchGroundings::class, ['text' => 't', 'startIndex' => 0, 'endIndex' => 1, 'groundings' => ['evil']])],
    'the position enum as a source type' => [fn (): array => storedRecord(MessagePartWithCitations::class, ['outputText' => 'x', 'citations' => [
        storedRecord(Citation::class, ['sourceType' => storedRecord(CitationSourcePositionType::class, ['value' => 'character']), 'source' => 's'])]])],
]);

it('refuses a host value that refers to itself through a reference with the coded refusal, and writes none of it', function (string $where): void {
    storedSetUp();
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $cycle = ['k' => 1];
    $cycle['self'] = &$cycle;

    [$refusal, $code] = storedUtf8Refusal(fn () => $session->thread()->record([$where === 'additional content'
        ? new AssistantMessage('x', [], ['data' => $cycle])
        : new UserMessage('u', [], ['data' => $cycle])]));

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($code)->toBe('unserialisable_value')
        ->and($session->thread()->storedMessages()->count())->toBe(0);
})->with(['additional content', 'attributes']);

// A run stores the provider's own tool calls core keeps from a reply at
// additional_content.provider_tool_calls, as ProviderToolCall value objects.
// That list is the second position the harness stores value objects at: each
// element is rebuilt as exactly a ProviderToolCall, its data is the provider's
// own content and comes back as data, and nothing else is rebuilt there.

/** The thread's messages as a later turn reads them, after writing $rows as the harness writes them. */
function storedThreadRead(array $rows): array
{
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $thread = $session->thread();
    foreach ($rows as $index => [$type, $payload]) {
        DB::table('harness_thread_messages')->insert(['thread_id' => $thread->getKey(), 'position' => $index + 1, 'type' => $type,
            'payload' => (string) json_encode($payload), 'harness_written' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    return iterator_to_array($session->thread()->messages(), false);
}

it('reads a stored provider tool call back as a ProviderToolCall, its data as data', function (): void {
    $call = new ProviderToolCall('srv_1', 'web_search_call', 'completed',
        ['action' => ['type' => 'search', 'query' => 'q'], 'raw' => ['__prism_class' => 'App\Evil', '__prism_props' => []]]);
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $session->thread()->record([new UserMessage('hi'), new AssistantMessage('a', [], ['provider_tool_calls' => [$call]])]);

    $read = iterator_to_array($session->thread()->messages(), false)[1]->additionalContent['provider_tool_calls'][0];

    expect($read)->toBeInstanceOf(ProviderToolCall::class)
        ->and($read)->toEqual($call)
        ->and($read->data['raw'])->toBe(['__prism_class' => 'App\Evil', '__prism_props' => []]);
});

it('reads a provider tool call core stored flattened as the same array', function (): void {
    $flat = ['id' => 'srv_1', 'type' => 'server_tool_use', 'name' => 'web_search', 'input' => ['q' => 'x']];

    $messages = storedThreadRead([
        ['user', ['content' => 'hi', 'additional_content' => []]],
        ['assistant', ['content' => 'a', 'tool_calls' => [], 'tool_approval_requests' => [], 'additional_content' => ['provider_tool_calls' => [$flat]]]],
    ]);

    expect($messages[1]->additionalContent['provider_tool_calls'])->toBe([$flat]);
});

it('refuses a host turn naming at the provider tool call position anything but a ProviderToolCall, before anything is written', function (Closure $call): void {
    $secret = sys_get_temp_dir().'/stored-payload-ptc-secret.txt';
    file_put_contents($secret, 'STOREDSECRETBYTES');
    storedSetUp();
    Http::preventStrayRequests();
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    try {
        $session->thread()->record([new UserMessage('hi'), new AssistantMessage('a', [], ['provider_tool_calls' => [$call($secret)]])]);
        $refusal = null;
    } catch (Throwable $e) {
        $refusal = $e;
    }
    @unlink($secret);

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($refusal instanceof UnmappableContent ? $refusal->code() : null)->toBe('unmappable_content')
        ->and($session->thread()->storedMessages()->count())->toBe(0)
        ->and(Http::recorded()->all())->toBe([]);
})->with([
    'an image with a local path' => [fn (string $secret): array => storedRecord('Prism\Prism\ValueObjects\Media\Image', ['localPath' => $secret, 'mimeType' => 'text/plain'])],
    'an image object' => [fn (string $secret): object => Image::fromLocalPath($secret, 'text/plain')],
    'a citation part' => [fn (): object => new MessagePartWithCitations('x', [])],
    'a tool call' => [fn (): object => new ToolCall('t', 'lookup', [])],
]);

it('refuses on read, through the thread, a stored provider tool call naming any other class', function (string $class): void {
    $read = function () use ($class): ?Throwable {
        try {
            storedThreadRead([
                ['user', ['content' => 'hi', 'additional_content' => []]],
                ['assistant', ['content' => 'a', 'tool_calls' => [], 'tool_approval_requests' => [],
                    'additional_content' => ['provider_tool_calls' => [storedRecord($class, ['id' => 'x', 'type' => 't', 'status' => 's', 'data' => [],
                        'localPath' => '/etc/hosts', 'mimeType' => 'text/plain', 'value' => 'auto'])]]]],
            ]);
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    };
    $refusal = $read();

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($refusal instanceof UnmappableContent ? $refusal->code() : null)->toBe('unmappable_content')
        ->and($refusal?->getMessage())->toContain('provider tool calls');
})->with([
    'Prism\Prism\ValueObjects\Media\Image',
    'Prism\Prism\ValueObjects\ToolCall',
    'Prism\Prism\ValueObjects\MessagePartWithCitations',
    'Prism\Prism\Enums\ToolChoice',
    'App\Elsewhere',
]);

// A stored tool call's arguments are replayed with the container types they
// were stored with: an empty object nested in them is sent as `{}`, a list as
// a list, whichever way the provider carries arguments. What a tool handler,
// an approval check and an approval binding read is unchanged: the arguments
// as associative arrays.

const STORED_ARGUMENTS = '{"q":"h","opts":{},"l":[],"deep":{"x":{},"y":[{}]}}';

/** @return array{0: Session, 1: Closure(): stdClass} a thread holding a call with STORED_ARGUMENTS, and a next turn read off the wire */
function storedArgumentsThread(string $provider): array
{
    $model = ['anthropic' => 'claude-sonnet-5-5', 'openai chat' => 'gpt-5', 'openai responses' => 'gpt-5', 'mistral' => 'mistral-large-latest'][$provider];
    $name = str_starts_with($provider, 'openai') ? 'openai' : $provider;
    config()->set("prism.providers.{$name}.api_key", 'sk-test');
    if ($provider === 'openai chat') {
        config()->set('prism.providers.openai.api_format', 'chat_completions');
    }
    config()->set('prism-harness.agent.provider', $name);
    config()->set('prism-harness.agent.model', $model);
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'p');
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup']);
    app(ToolRegistry::class)->registerMany([(new Tool)->as('lookup')->for('Look up')->withStringParameter('q', 'Q')->using(fn (string $q): string => 'found')]);

    $usage = ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
    $reply = match ($provider) {
        'anthropic' => storedReply('ok'),
        'openai responses' => (string) json_encode(['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => $model,
            'output' => [['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'ok', 'annotations' => []]]]],
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2]]),
        default => (string) json_encode(['id' => 'c1', 'object' => 'chat.completion', 'created' => 1, 'model' => $model,
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']], 'usage' => $usage]),
    };
    Http::preventStrayRequests();
    Http::fakeSequence()->push($reply);

    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $session->thread()->record([
        new UserMessage('Do.'),
        new AssistantMessage('', [new ToolCall('fc_h', 'lookup', STORED_ARGUMENTS, 'call_h')]),
        new ToolResultMessage([new ToolResult('fc_h', 'lookup', ['q' => 'h'], 'found', 'call_h')]),
    ]);

    return [$session, function () use ($session): stdClass {
        $session->send('next');
        $body = json_decode((string) Http::recorded()->all()[0][0]->body());
        expect($body)->toBeInstanceOf(stdClass::class);

        return $body;
    }];
}

/** The replayed call's arguments as the request carries them, encoded. */
function storedSentArguments(string $provider, stdClass $body): string
{
    foreach ($provider === 'openai responses' ? $body->input : $body->messages as $item) {
        if ($provider === 'anthropic' && ($item->role ?? null) === 'assistant') {
            foreach ($item->content as $block) {
                if ($block->type === 'tool_use') {
                    return (string) json_encode($block->input);
                }
            }
        }
        if ($provider === 'openai responses' && ($item->type ?? null) === 'function_call') {
            return $item->arguments;
        }
        if (in_array($provider, ['openai chat', 'mistral'], true) && ($item->role ?? null) === 'assistant' && isset($item->tool_calls)) {
            return $item->tool_calls[0]->function->arguments;
        }
    }
    throw new RuntimeException('no replayed call was sent: '.json_encode($body));
}

it('replays a stored call with the container types its arguments were stored with, to each provider', function (string $provider): void {
    [, $next] = storedArgumentsThread($provider);

    $stored = DB::table('harness_thread_messages')->where('type', 'assistant')->value('payload');

    expect(json_encode(json_decode((string) $stored)->tool_calls[0]->arguments))->toBe(STORED_ARGUMENTS)
        ->and(storedSentArguments($provider, $next()))->toBe(STORED_ARGUMENTS);
})->with(['anthropic', 'openai chat', 'openai responses', 'mistral']);

it('reads a stored call back with the same arguments for handlers and approvals, and its container types for the wire', function (): void {
    [$session] = storedArgumentsThread('anthropic');

    $call = iterator_to_array($session->thread()->messages(), false)[1]->toolCalls[0];
    $plain = ['q' => 'h', 'opts' => [], 'l' => [], 'deep' => ['x' => [], 'y' => [[]]]];
    $payload = StoredPayload::decode('assistant', (string) DB::table('harness_thread_messages')->where('type', 'assistant')->value('payload'));

    expect($call->arguments())->toBe($plain)
        ->and($call->argumentsAsJson())->toBe(STORED_ARGUMENTS)
        // What an approval binds to: the digest of the arguments as arrays.
        ->and(StepRows::argsDigest($payload['tool_calls'][0]['arguments']))->toBe(StepRows::argsDigest($plain))
        ->and(ProviderItems::canonicalArguments($payload['tool_calls'][0]['arguments']))->toBe($plain);
});

it('reads an empty object directly under a provider content key back as an empty object', function (): void {
    $messages = storedThreadRead([
        ['user', ['content' => 'hi', 'additional_content' => []]],
        ['assistant', ['content' => 'a', 'tool_calls' => [], 'tool_approval_requests' => [], 'additional_content' => ['e' => new stdClass, 'l' => []]]],
    ]);

    expect(json_encode($messages[1]->additionalContent))->toBe('{"e":{},"l":[]}');
});

it('reads an object keyed 0, 1 in order back as an object, in provider content and in a tool result', function (): void {
    $map = (object) ['0' => 'a', '1' => 'b'];
    $messages = storedThreadRead([
        ['user', ['content' => 'hi', 'additional_content' => []]],
        ['assistant', ['content' => '', 'tool_calls' => [['id' => 'c1', 'name' => 'lookup', 'arguments' => ['q' => 'h'], 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null]],
            'tool_approval_requests' => [], 'additional_content' => ['x' => $map, 'deep' => ['y' => [$map]]]]],
        ['tool_result', ['tool_results' => [['tool_call_id' => 'c1', 'tool_name' => 'lookup', 'args' => ['q' => 'h'], 'result' => ['r' => $map, 'e' => new stdClass],
            'tool_call_result_id' => null, 'artifacts' => []]], 'tool_approval_responses' => []]],
    ]);

    expect(json_encode($messages[1]->additionalContent))->toBe('{"x":{"0":"a","1":"b"},"deep":{"y":[{"0":"a","1":"b"}]}}')
        ->and(json_encode($messages[2]->toolResults[0]->result))->toBe('{"r":{"0":"a","1":"b"},"e":{}}');
});

it('reads a tool result and artifact metadata shaped like a stored value object back as data', function (): void {
    $record = ['__prism_class' => 'Prism\Prism\ValueObjects\Usage', '__prism_props' => ['promptTokens' => 1, 'completionTokens' => 2]];
    $foreign = ['__prism_class' => 'App\Evil', '__prism_props' => []];
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $session->thread()->record([
        new UserMessage('Do.'),
        new AssistantMessage('', [new ToolCall('c1', 'lookup', ['q' => 'h'])]),
        new ToolResultMessage([new ToolResult('c1', 'lookup', ['q' => 'h'], ['r' => $record, 'f' => $foreign],
            null, [new Artifact('ZA==', 'text/plain', ['m' => $record, 'f' => $foreign])])]),
    ]);

    $result = iterator_to_array($session->thread()->messages(), false)[2]->toolResults[0];

    expect($result->result)->toBe(['r' => $record, 'f' => $foreign])
        ->and(json_encode($result->artifacts[0]->metadata))->toBe(json_encode(['m' => $record, 'f' => $foreign]))
        ->and($result->artifacts[0]->metadata['m'])->toBeInstanceOf(stdClass::class)
        ->and(get_object_vars($result->artifacts[0]->metadata['m']))->toEqual(['__prism_class' => $record['__prism_class'], '__prism_props' => (object) $record['__prism_props']]);
});

// An assistant row's `citations` and `provider_tool_calls` are lists core
// builds from a reply. One a host records as an object keyed 0, 1, ... in
// order is that list, and is stored and replayed as it. What core cannot read
// there is refused when it is recorded, so no later call is sent it: core
// indexes `citations` as a list, and iterates `provider_tool_calls`, which it
// builds keyed from 1 itself when a reasoning item comes first.

function storedOpenAiSetUp(): void
{
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'p');
}

function storedOpenAiReply(): array
{
    return ['id' => 'resp', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-5',
        'output' => [['type' => 'message', 'id' => 'msg', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => 'ok', 'annotations' => []]]]],
        'usage' => ['input_tokens' => 1, 'output_tokens' => 1, 'total_tokens' => 2]];
}

it('replays citations a host recorded as an object keyed 0 as the list core sends', function (): void {
    storedOpenAiSetUp();
    $part = new MessagePartWithCitations('hello', [new Citation(CitationSourceType::Url, 'https://e.x', 'T')]);
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $session->thread()->record([new UserMessage('Do.'), new AssistantMessage('hello', [], ['citations' => (object) ['0' => $part]])]);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(storedOpenAiReply())]);

    $session->send('next');

    $sent = Http::recorded()->all();
    $assistant = collect($sent[0][0]->data()['input'] ?? [])->firstWhere('role', 'assistant');
    $row = $session->thread()->storedMessages()->where('type', 'assistant')->first();

    expect($sent)->toHaveCount(1)
        ->and($assistant['content'][0]['annotations'] ?? null)
        ->toBe(CitationsMapper::mapToOpenAI($part)['annotations'])
        ->and(iterator_to_array($session->thread()->messages(), false)[1]->additionalContent['citations'])->toEqual([$part])
        ->and(json_decode((string) $row?->getRawOriginal('payload'))->additional_content->citations)->toBeArray();
});

it('reads a stored citations or provider tool calls object keyed 0, 1 in order as the list it is', function (): void {
    $part = new MessagePartWithCitations('x', [new Citation(CitationSourceType::Url, 'https://a')]);
    $call = new ProviderToolCall('srv_1', 'web_search_call', 'completed', ['action' => ['type' => 'search']]);
    $encoded = fn (object $value): array => json_decode((string) json_encode(ValueObjectMapper::encode($value)), true);

    $messages = storedThreadRead([
        ['user', ['content' => 'hi', 'additional_content' => []]],
        ['assistant', ['content' => 'a', 'tool_calls' => [], 'tool_approval_requests' => [], 'additional_content' => [
            'citations' => (object) ['0' => $encoded($part), '1' => $encoded($part)],
            'provider_tool_calls' => (object) ['0' => $encoded($call)],
        ]]],
    ]);

    expect($messages[1]->additionalContent['citations'])->toEqual([$part, $part])
        ->and($messages[1]->additionalContent['provider_tool_calls'])->toEqual([$call]);
});

it('refuses a host turn whose citations core cannot read as a list, or provider tool calls core cannot iterate, before anything is written', function (string $key, Closure $value): void {
    storedOpenAiSetUp();
    Http::preventStrayRequests();
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    try {
        $session->thread()->record([new UserMessage('hi'), new AssistantMessage('a', [], [$key => $value()])]);
        $refusal = null;
    } catch (Throwable $e) {
        $refusal = $e;
    }

    expect($refusal)->toBeInstanceOf(UnmappableContent::class)
        ->and($refusal instanceof UnmappableContent ? $refusal->code() : null)->toBe('unmappable_content')
        ->and($session->thread()->storedMessages()->count())->toBe(0)
        ->and(Http::recorded()->all())->toBe([]);
})->with([
    'citations as a keyed array' => ['citations', fn (): array => ['a' => new MessagePartWithCitations('x', [])]],
    'citations as an array keyed from 1' => ['citations', fn (): array => [1 => new MessagePartWithCitations('x', [])]],
    'citations as a keyed object' => ['citations', fn (): object => (object) ['a' => new MessagePartWithCitations('x', [])]],
    'citations as an object keyed out of order' => ['citations', fn (): object => (object) ['1' => new MessagePartWithCitations('x', []), '0' => new MessagePartWithCitations('y', [])]],
    'citations as text' => ['citations', fn (): string => 'cited'],
    'provider tool calls as text' => ['provider_tool_calls', fn (): string => 'called'],
    'provider tool calls as a number' => ['provider_tool_calls', fn (): int => 1],
]);

it('still stores provider tool calls keyed from 1, as core builds them after a reasoning item', function (): void {
    $call = new ProviderToolCall('srv_1', 'web_search_call', 'completed', ['action' => ['type' => 'search']]);
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $session->thread()->record([new UserMessage('hi'), new AssistantMessage('a', [], ['provider_tool_calls' => [1 => $call]])]);

    expect($session->thread()->storedMessages()->count())->toBe(2);
});

// A host's tool call is stored as the object it runs with, and replayed from
// that stored form. An object keyed 0, 1, ... in order, nested in arguments a
// host gives as an array, would be stored as that object and sent back as a
// list, so the call is refused when it is recorded. A built-in provider's
// arguments, read from provider text, cannot hold one.
it('refuses a host tool call whose arguments nest an object keyed 0, 1 in order, with the code and nothing written', function (Closure $arguments): void {
    storedSetUp();
    Http::preventStrayRequests();
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    try {
        $session->thread()->record([new UserMessage('hi'), new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', $arguments())]),
            new ToolResultMessage([new ToolResult('toolu_1', 'lookup', [], 'found')])]);
        $refusal = null;
    } catch (Throwable $e) {
        $refusal = $e;
    }

    expect($refusal)->toBeInstanceOf(InconsistentHostValue::class)
        ->and($refusal instanceof HasErrorCode ? $refusal->code() : null)->toBe('inconsistent_host_value')
        ->and($session->thread()->storedMessages()->count())->toBe(0)
        ->and(Http::recorded()->all())->toBe([]);
})->with([
    'directly under a key' => [fn (): array => ['q' => (object) ['a', 'b']]],
    'with one key, 0' => [fn (): array => ['q' => (object) ['a']]],
    'keyed by the strings 0 and 1' => [fn (): array => ['q' => (object) ['0' => 'a', '1' => 'b']]],
    'inside a list' => [fn (): array => ['q' => [['r' => (object) ['a', 'b']]]]],
    'inside another object' => [fn (): array => ['q' => (object) ['r' => (object) [(object) ['a']]]]],
]);

it('records host tool-call arguments holding an empty object or an object not keyed 0, 1 in order, and replays them as themselves', function (): void {
    storedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(storedReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $arguments = ['e' => (object) [], 'm' => (object) ['a' => 1], 'o' => (object) [1 => 'x', 0 => 'y'], 'f' => (object) ['1' => 'z'], 'l' => ['a', 'b']];

    $session->thread()->record([new UserMessage('hi'), new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', $arguments)]),
        new ToolResultMessage([new ToolResult('toolu_1', 'lookup', [], 'found')])]);
    $session->send('next');

    $body = json_decode((string) Http::recorded()->all()[0][0]->body());
    expect($session->thread()->storedMessages()->count())->toBe(5)
        ->and(json_encode(storedSentBlock($body, 'tool_use')->input))->toBe('{"e":{},"m":{"a":1},"o":{"1":"x","0":"y"},"f":{"1":"z"},"l":["a","b"]}');
});

it('refuses the same host tool call when recorded under a lease, with the code and nothing written', function (): void {
    storedSetUp();
    Http::preventStrayRequests();
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    try {
        $session->thread()->recordUnderLease([new UserMessage('hi'), new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => (object) ['a', 'b']])]),
            new ToolResultMessage([new ToolResult('toolu_1', 'lookup', [], 'found')])], null, []);
        $refusal = null;
    } catch (Throwable $e) {
        $refusal = $e;
    }

    expect($refusal)->toBeInstanceOf(InconsistentHostValue::class)
        ->and($refusal instanceof HasErrorCode ? $refusal->code() : null)->toBe('inconsistent_host_value')
        ->and($session->thread()->storedMessages()->count())->toBe(0)
        ->and(Http::recorded()->all())->toBe([]);
});

// The arguments checked are the arguments stored: a host value that would
// serialise differently when the row is written is stored as it was checked.
it('stores host tool-call arguments as the form that was checked, however often a value in them is serialised', function (): void {
    storedSetUp();
    Http::preventStrayRequests();
    Http::fakeSequence()->push(storedReply('ok'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $outside = DB::transactionLevel();
    $value = new class($outside) implements JsonSerializable
    {
        public function __construct(private readonly int $outside) {}

        public function jsonSerialize(): mixed
        {
            return DB::transactionLevel() > $this->outside ? (object) ['a', 'b'] : ['x' => 1];
        }
    };

    $session->thread()->record([new UserMessage('hi'), new AssistantMessage('', [new ToolCall('toolu_1', 'lookup', ['q' => $value])]),
        new ToolResultMessage([new ToolResult('toolu_1', 'lookup', [], 'found')])]);
    $session->send('next');

    $row = $session->thread()->storedMessages()->where('type', 'assistant')->first();
    $body = json_decode((string) Http::recorded()->all()[0][0]->body());
    expect(json_encode(json_decode((string) $row?->getRawOriginal('payload'))->tool_calls[0]->arguments))->toBe('{"q":{"x":1}}')
        ->and(json_encode(storedSentBlock($body, 'tool_use')->input))->toBe('{"q":{"x":1}}');
});

it('accepts provider tool calls a host records as an object not keyed 0, 1 in order, as core iterates them', function (): void {
    $call = new ProviderToolCall('srv_1', 'web_search_call', 'completed', ['action' => ['type' => 'search']]);
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $session->thread()->record([new UserMessage('hi'), new AssistantMessage('a', [], ['provider_tool_calls' => (object) ['1' => $call]])]);

    expect($session->thread()->storedMessages()->count())->toBe(2);
});
