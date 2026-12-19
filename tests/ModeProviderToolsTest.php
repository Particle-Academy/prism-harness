<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\Context\CacheBreakpoints;
use Prism\Harness\Events\CacheMarksDropped;
use Prism\Harness\Exceptions\ProviderToolUndeclared;
use Prism\Harness\Modes\AgentMode;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ProviderTool;
use Prism\Prism\ValueObjects\ProviderToolCall;
use Tests\Fixtures\Participant;

// Provider tools (server tools such as Anthropic's web_fetch) on a mode, and a
// run's narrowing of them. OFF unless a mode declares them; the mode's list is
// the only allow-list; a run may narrow it and never add to it.

const PT_WEB_FETCH = ['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['max_uses' => 3, 'allowed_domains' => ['example.com']]];
const PT_WEB_SEARCH = ['type' => 'web_search_20250305', 'name' => 'web_search', 'options' => ['max_uses' => 2]];

function ptSetUp(array $mode = []): void
{
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'You are the support persona.');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    foreach ($mode as $key => $value) {
        config()->set('prism-harness.agent.modes.chat.'.$key, $value);
    }
    $tools = app(ToolRegistry::class);
    $tool = (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')->using(fn (string $city): string => 'sunny');
    in_array('weather', $tools->names(), true) ? $tools->replace($tool, 'legacy') : $tools->register($tool);
}

/** @return list<array<string, mixed>> */
function ptBodies(): array
{
    return array_map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true), Http::recorded()->all());
}

/** @param list<array<string, mixed>> $content */
function ptReply(array $content, string $stop = 'end_turn'): string
{
    return (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
}

/** The provider tools an Anthropic body carries: every tool entry that is not a function tool. */
function ptWireTools(array $body): array
{
    return array_values(array_filter($body['tools'] ?? [], fn (array $tool): bool => isset($tool['type']) && $tool['type'] !== 'custom' && ! isset($tool['input_schema'])));
}

function ptNothingRecorded(Participant $participant): void
{
    $session = app(PrismHarness::class)->for($participant)->session('chat');
    $state = $session->state();
    expect(iterator_to_array($session->thread()->messages(), false))->toBe([])
        ->and($state['run'] ?? null)->toBeNull()
        ->and($state['run_history'] ?? [])->toBe([]);
}

it('sends no provider tools when the mode declares none', function (): void {
    ptSetUp();
    $fake = Prism::fake([TextResponseFake::make()->withText('a')]);

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('hello');

    $fake->assertRequest(fn (array $requests) => expect($requests[0]->providerTools())->toBe([]));
    expect(app(ModeRegistry::class)->resolve('chat')->providerTools)->toBe([]);
});

it('puts the mode\'s provider tools on every model request of a run, sent, streamed and structured', function (): void {
    ptSetUp(['provider_tools' => [PT_WEB_FETCH]]);
    $fake = Prism::fake([
        TextResponseFake::make()->withText('a'),
        TextResponseFake::make()->withText('b'),
        StructuredResponseFake::make()->withText('{"text":"c"}')->withStructured(['text' => 'c']),
    ]);
    $ada = Participant::create(['name' => 'Ada']);

    app(PrismHarness::class)->for($ada)->session('chat')->send('first');
    foreach (app(PrismHarness::class)->for($ada->fresh())->session('chat')->stream('second') as $event) {
    }
    app(PrismHarness::class)->for($ada->fresh())->session('chat')
        ->sendStructured('third', new ObjectSchema('answer', 'The answer.', [new StringSchema('text', 'Text.')], ['text']));

    $fake->assertRequest(function (array $requests): void {
        expect($requests)->toHaveCount(3);
        foreach ($requests as $request) {
            $tools = $request->providerTools();
            expect($tools)->toHaveCount(1)
                ->and($tools[0])->toBeInstanceOf(ProviderTool::class)
                ->and([$tools[0]->type, $tools[0]->name, $tools[0]->options])->toBe(['web_fetch_20250910', 'web_fetch', PT_WEB_FETCH['options']]);
        }
    });
});

it('sends the provider tools on every step of a tool loop, over the wire', function (): void {
    ptSetUp(['provider_tools' => [PT_WEB_FETCH]]);
    Http::fakeSequence()
        ->push(ptReply([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'weather', 'input' => ['city' => 'Paris']]], 'tool_use'))
        ->push(ptReply([['type' => 'text', 'text' => 'It is sunny.']]));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Weather in Paris?');

    $bodies = ptBodies();
    expect($bodies)->toHaveCount(2);
    foreach ($bodies as $body) {
        expect(ptWireTools($body))->toBe([['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'max_uses' => 3, 'allowed_domains' => ['example.com']]]);
    }
});

it('passes a declared web_fetch version through unchanged, whichever version it is', function (string $type): void {
    $declared = ['type' => $type, 'name' => 'web_fetch', 'options' => ['max_uses' => 5]];
    ptSetUp(['provider_tools' => [$declared]]);
    Http::fakeSequence()->push(ptReply([['type' => 'text', 'text' => 'ok']]));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Fetch it.');

    expect(app(ModeRegistry::class)->resolve('chat')->providerTools)->toBe([$declared])
        ->and(ptWireTools(ptBodies()[0]))->toBe([['type' => $type, 'name' => 'web_fetch', 'max_uses' => 5]]);
})->with(['web_fetch_20250910', 'web_fetch_20260209']);

it('lets a run narrow the mode\'s provider tools to the ones it names', function (?array $names, array $expected): void {
    ptSetUp(['provider_tools' => [PT_WEB_FETCH, PT_WEB_SEARCH]]);
    $fake = Prism::fake([TextResponseFake::make()->withText('a')]);
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $session->usingProviderTools($names)->send('hello');

    $fake->assertRequest(fn (array $requests) => expect(array_map(fn (ProviderTool $tool): ?string => $tool->name, $requests[0]->providerTools()))->toBe($expected));
})->with([
    'no override: all the mode declares' => [null, ['web_fetch', 'web_search']],
    'one of them' => [['web_search'], ['web_search']],
    'none of them' => [[], []],
    'named twice, sent once, in the mode\'s order' => [['web_search', 'web_fetch', 'web_search'], ['web_fetch', 'web_search']],
]);

it('refuses a run that names a provider tool its mode does not declare, before anything is sent or recorded', function (string $entry, array $declared, string $name): void {
    ptSetUp(['provider_tools' => $declared]);
    Http::fakeSequence()->push(ptReply([['type' => 'text', 'text' => 'ok']]));
    $ada = Participant::create(['name' => 'Ada']);
    $session = app(PrismHarness::class)->for($ada)->session('chat')->usingProviderTools([$name]);

    try {
        match ($entry) {
            'send' => $session->send('Hello'),
            'structured' => $session->sendStructured('Hello', new ObjectSchema('answer', 'The answer.', [new StringSchema('text', 'Text.')], ['text'])),
            'stream' => iterator_to_array($session->stream('Hello'), false),
        };
        $this->fail('An undeclared provider tool was sent.');
    } catch (ProviderToolUndeclared $refused) {
        expect($refused->code())->toBe('provider_tool_undeclared')
            ->and($refused->getMessage())->toBe("The provider tool [{$name}] is not declared by this mode. A run may narrow its mode's provider tools, never add one.");
    }
    expect(Http::recorded())->toHaveCount(0);
    ptNothingRecorded($ada);
})->with(['send', 'structured', 'stream'])->with([
    // The adversarial names: the surface chooses the name, so a near miss must
    // be refused, never matched after trimming or folding.
    'a mode that declares none' => [[], 'web_fetch'],
    'another tool' => [[PT_WEB_FETCH], 'code_execution'],
    'padded' => [[PT_WEB_FETCH], 'web_fetch '],
    'case-folded' => [[PT_WEB_FETCH], 'Web_Fetch'],
    'a homoglyph' => [[PT_WEB_FETCH], "web_fet\u{0441}h"],
    'the type, not the name' => [[PT_WEB_FETCH], 'web_fetch_20250910'],
]);

it('refuses a run override that is not a list of names, so a run cannot supply a declaration of its own', function (mixed $names): void {
    ptSetUp(['provider_tools' => [PT_WEB_FETCH]]);
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    try {
        $session->usingProviderTools($names);
        $this->fail('A malformed override was accepted.');
    } catch (ProviderToolUndeclared $refused) {
        expect($refused->code())->toBe('provider_tool_undeclared')
            ->and($refused->getMessage())->toBe('A run names the provider tools it keeps as a list of declared tool names.');
    }
    expect($session->providerTools())->toBeNull();
})->with([
    'a declaration with wider options' => [[['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['allowed_domains' => ['*']]]]],
    'a core provider tool' => [[new ProviderTool('web_fetch_20250910', 'web_fetch')]],
    'a map' => [['web_fetch' => true]],
    'an empty name' => [['']],
]);

it('reads a stored override it cannot read as the narrowest one, no provider tools', function (): void {
    ptSetUp(['provider_tools' => [PT_WEB_FETCH]]);
    $fake = Prism::fake([TextResponseFake::make()->withText('a')]);
    $ada = Participant::create(['name' => 'Ada']);
    $session = app(PrismHarness::class)->for($ada)->session('chat');
    // A row written by something else: the stored override is not a list of names.
    (new ReflectionMethod($session, 'write'))->invoke($session, 'provider_tools', ['web_fetch' => ['type' => 'x']]);

    expect(app(PrismHarness::class)->for($ada)->session('chat')->providerTools())->toBe([]);
    app(PrismHarness::class)->for($ada)->session('chat')->send('hello');

    $fake->assertRequest(fn (array $requests) => expect($requests[0]->providerTools())->toBe([]));
});

it('refuses a malformed provider_tools declaration rather than running without it', function (mixed $declared): void {
    ptSetUp(['provider_tools' => $declared]);

    expect(fn () => app(ModeRegistry::class)->resolve('chat'))
        ->toThrow(InvalidArgumentException::class, 'Harness mode [chat] declares');
})->with([
    'not a list' => [['web_fetch' => PT_WEB_FETCH]],
    'a string' => ['web_fetch'],
    'no type' => [[['name' => 'web_fetch']]],
    'an empty type' => [[['type' => '', 'name' => 'web_fetch']]],
    'an empty name' => [[['type' => 'web_fetch_20250910', 'name' => '']]],
    'an unknown key' => [[['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'option' => []]]],
    'options as a list' => [[['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['a']]]],
    // Core spreads options over type and name: either key would send a tool
    // other than the one the allow-list matched.
    'options naming another tool' => [[['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['name' => 'code_execution']]]],
    'options retyping the tool' => [[['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['type' => 'code_execution_20250825']]]],
    'an object in the options' => [[['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['allowed_domains' => new ArrayObject(['example.com'])]]]],
    'a non-finite number' => [[['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['max_uses' => INF]]]],
    'the same name twice' => [[PT_WEB_FETCH, ['type' => 'web_fetch_20260209', 'name' => 'web_fetch']]],
]);

it('copies a host\'s provider tool objects to plain data once, at entry, and sends fresh ones', function (): void {
    $host = new ProviderTool('web_fetch_20260209', 'web_fetch', ['max_uses' => 1]);
    ptSetUp(['provider_tools' => [$host, ['type' => 'web_search_20250305']]]);
    $fake = Prism::fake([TextResponseFake::make()->withText('a')]);

    $mode = app(ModeRegistry::class)->resolve('chat');
    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('hello');

    expect($mode->providerTools)->toBe([
        ['type' => 'web_fetch_20260209', 'name' => 'web_fetch', 'options' => ['max_uses' => 1]],
        // No name: identified by its type.
        ['type' => 'web_search_20250305', 'name' => null, 'options' => []],
    ]);
    $fake->assertRequest(function (array $requests) use ($host): void {
        $sent = $requests[0]->providerTools();
        expect($sent)->toHaveCount(2)
            ->and($sent[0])->not->toBe($host)
            ->and([$sent[0]->type, $sent[0]->name, $sent[0]->options])->toBe(['web_fetch_20260209', 'web_fetch', ['max_uses' => 1]]);
    });
});

it('normalises a mode built directly, not only one read from config', function (): void {
    expect(fn () => new AgentMode('direct', '', [], [], 1, providerTools: [['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['x' => new stdClass]]]))
        ->toThrow(InvalidArgumentException::class, 'Harness mode [direct] declares');

    $mode = new AgentMode('direct', '', [], [], 1, providerTools: [new ProviderTool('web_fetch_20250910', 'web_fetch')]);
    expect($mode->providerTools)->toBe([['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => []]]);
});

it('counts a provider tool\'s cache mark against the four, and leaves its own marks out to make room', function (): void {
    $marked = fn (string $type, string $name): array => ['type' => $type, 'name' => $name, 'options' => ['cache_control' => ['type' => 'ephemeral']]];
    ptSetUp(['tools' => [], 'provider_tools' => [
        $marked('web_fetch_20250910', 'web_fetch'),
        $marked('web_search_20250305', 'web_search'),
        $marked('code_execution_20250825', 'code_execution'),
        $marked('bash_20250124', 'bash'),
    ]]);
    Event::fake([CacheMarksDropped::class]);
    Http::fakeSequence()->push(ptReply([['type' => 'text', 'text' => 'ok']]));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    $body = ptBodies()[0];
    $marks = 0;
    array_walk_recursive($body, function (mixed $value, string|int $key) use (&$marks): void {
        if ($key === 'type' && $value === 'ephemeral') {
            $marks++;
        }
    });
    expect($marks)->toBe(4)
        ->and($body)->not->toHaveKey('cache_control')
        ->and(json_encode($body['system']))->not->toContain('cache_control');
    Event::assertDispatched(CacheMarksDropped::class, fn (CacheMarksDropped $e): bool => $e->dropped === [
        ['mark' => 'conversation', 'reason' => 'budget'],
        ['mark' => 'system', 'reason' => 'budget'],
    ]);
});

it('reads a provider tool\'s cache mark as a host mark at the tools level', function (): void {
    $request = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withPrompt('x')
        ->withProviderTools([new ProviderTool('web_fetch_20250910', 'web_fetch', ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']])])
        ->toRequest();

    expect(CacheBreakpoints::hostMarks($request))->toBe([['at' => 'tools', 'ttl' => '1h']]);
});

it('stores a web_fetch result only through the existing rules: no cache mark kept, nothing stored beside the thread', function (): void {
    ptSetUp(['tools' => [], 'provider_tools' => [PT_WEB_FETCH]]);
    $marked = ['type' => 'ephemeral', 'ttl' => '1h'];
    Http::fakeSequence()
        ->push(ptReply([
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_fetch', 'input' => ['url' => 'https://example.com/a']],
            ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srvtoolu_1', 'cache_control' => $marked, 'content' => [
                'type' => 'web_fetch_result', 'url' => 'https://example.com/a', 'retrieved_at' => '2026-12-16T00:00:00Z',
                'content' => ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'Fetched page text.'], 'cache_control' => $marked],
            ]],
            ['type' => 'text', 'text' => 'The page says hello.'],
        ]))
        ->push(ptReply([['type' => 'text', 'text' => 'ok']]));
    $ada = Participant::create(['name' => 'Ada']);
    $session = app(PrismHarness::class)->for($ada)->session('chat');
    $tables = collect(Schema::getTables())->pluck('name')->sort()->values()->all();

    $session->send('What does example.com/a say?');
    app(PrismHarness::class)->for($ada->fresh())->session('chat')->send('Thanks');

    $stored = json_encode($session->thread()->storedMessages()->pluck('payload')->all());
    $replay = json_encode(ptBodies()[1]['messages']);
    expect($stored)->toContain('Fetched page text.')
        ->and($stored)->not->toContain('cache_control')
        // Replayed as stored, and still with no mark the caller did not place.
        ->and($replay)->toContain('web_fetch_tool_result')
        ->and($replay)->toContain('Fetched page text.')
        ->and($replay)->not->toContain('cache_control')
        // No new storage path: the same tables as before the run.
        ->and(collect(Schema::getTables())->pluck('name')->sort()->values()->all())->toBe($tables);
});

it('drops a mark held in a stored provider tool call when the row is read back, rows written before included', function (): void {
    $marked = ['type' => 'ephemeral'];
    $row = ['content' => 'x', 'tool_calls' => [], 'tool_approval_requests' => [], 'additional_content' => ['provider_tool_calls' => [
        ['__prism_class' => ProviderToolCall::class, '__prism_props' => ['id' => 'srvtoolu_1', 'type' => 'web_fetch_tool_result', 'status' => 'result_received',
            'data' => ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srvtoolu_1', 'cache_control' => $marked, 'content' => ['type' => 'web_fetch_result', 'url' => 'u', 'content' => ['cache_control' => $marked]]]]],
    ]]];

    $read = MessageMapper::fromArray('assistant', $row);
    $written = MessageMapper::toArray($read);

    expect($read->additionalContent['provider_tool_calls'][0])->toBeInstanceOf(ProviderToolCall::class)
        ->and(json_encode($read->additionalContent))->not->toContain('cache_control')
        ->and(json_encode($read->additionalContent))->toContain('web_fetch_result')
        ->and(json_encode($written))->not->toContain('cache_control');
});

it('caps the refused name at 128 characters and escapes control characters, so a host\'s name cannot forge a log line', function (string $name, string $shown): void {
    ptSetUp(['provider_tools' => [PT_WEB_FETCH]]);
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->usingProviderTools([$name]);

    try {
        $session->send('Hello');
        $this->fail('An undeclared provider tool was sent.');
    } catch (ProviderToolUndeclared $refused) {
        // Exact, never a substring: the whole 10 KB name would contain the cap.
        expect($refused->getMessage())->toBe("The provider tool [{$shown}] is not declared by this mode. A run may narrow its mode's provider tools, never add one.");
    }
})->with([
    'a newline' => ["web_fetch\nINFO forged", 'web_fetch\u000aINFO forged'],
    'a bidi override' => ["web_fetch\u{202E}hcte", 'web_fetch\u202ehcte'],
    'DEL, C1, separators, isolates and a BOM' => ["a\u{7F}b\u{85}c\u{2028}d\u{2029}e\u{2066}f\u{200F}g\u{FEFF}h", 'a\u007fb\u0085c\u2028d\u2029e\u2066f\u200fg\ufeffh'],
    'a 10 KB name' => [str_repeat('a', 10240), str_repeat('a', 128)],
    'capped before it is escaped' => [str_repeat('a', 127)."\n".str_repeat('b', 10), str_repeat('a', 127).'\u000a'],
    'counted in characters, not bytes' => [str_repeat('é', 200), str_repeat('é', 128)],
    'astral characters count once' => [str_repeat("\u{1F600}", 200), str_repeat("\u{1F600}", 128)],
]);
