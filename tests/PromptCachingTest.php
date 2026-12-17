<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Context\CacheBreakpoints;
use Prism\Harness\Context\CachePolicy;
use Prism\Harness\Context\ContextProvider;
use Prism\Harness\Context\DeclaresStability;
use Prism\Harness\Context\MemoryHooks;
use Prism\Harness\Context\PromptLayout;
use Prism\Harness\Events\CacheMarksDropped;
use Prism\Harness\Exceptions\CachePolicyWidened;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Enums\CacheStability;
use Prism\Prism\PrismManager;
use Prism\Prism\Providers\Anthropic\Anthropic;
use Prism\Prism\Providers\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// G-391.2: prompt caching through the harness. Every test enters where a host
// enters (Session::send) and reads the body that would go over the wire.

function cachingContext(callable $text, bool $stable = false): ContextProvider
{
    return $stable
        ? new class($text) implements ContextProvider, DeclaresStability
        {
            /** @var callable */
            private $text;

            public function __construct(callable $text)
            {
                $this->text = $text;
            }

            public function context(Session $session, string $prompt): string
            {
                return ($this->text)($session, $prompt);
            }

            public function stability(): CacheStability
            {
                return CacheStability::Stable;
            }
        }
    : new class($text) implements ContextProvider
    {
        /** @var callable */
        private $text;

        public function __construct(callable $text)
        {
            $this->text = $text;
        }

        public function context(Session $session, string $prompt): string
        {
            return ($this->text)($session, $prompt);
        }
    };
}

function cachingFixture(string $provider): string
{
    return (string) file_get_contents(__DIR__.'/Fixtures/'.$provider.'/text-reply.json');
}

function cachingSetUp(string $provider, string $model, array $mode = []): void
{
    config()->set('prism.providers.'.$provider.'.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $model);
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'You are the support persona.');
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup', 'weather']);
    foreach ($mode as $key => $value) {
        config()->set('prism-harness.agent.modes.chat.'.$key, $value);
    }
    $tools = app(ToolRegistry::class);
    foreach (['weather', 'lookup'] as $name) {
        $tool = (new Tool)->as($name)->for(ucfirst($name).'.')->withStringParameter('q', 'Query')->using(fn (string $q): string => 'ok');
        in_array($name, $tools->names(), true) ? $tools->replace($tool, 'legacy') : $tools->register($tool);
    }
}

/** @return list<array<string, mixed>> */
function cachingBodies(): array
{
    return array_map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true), Http::recorded()->all());
}

/** Every `cache_control` the Anthropic body carries, in render order, as where => ttl. */
function cachingMarks(array $body): array
{
    $marks = [];
    if (isset($body['cache_control'])) {
        $marks[] = ['auto', $body['cache_control']['ttl'] ?? '5m'];
    }
    foreach (['tools', 'system'] as $level) {
        foreach ($body[$level] ?? [] as $index => $block) {
            if (isset($block['cache_control'])) {
                $marks[] = [$level.'.'.$index, $block['cache_control']['ttl'] ?? '5m'];
            }
        }
    }
    foreach ($body['messages'] ?? [] as $index => $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
            if (isset($block['cache_control'])) {
                $marks[] = ['messages.'.$index, $block['cache_control']['ttl'] ?? '5m'];
            }
        }
    }

    return $marks;
}

it('marks the stable system block and the conversation tail on Anthropic, and nothing else, by default', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5');
    app(MemoryHooks::class)->provide(cachingContext(fn (): string => '<memory>Ada prefers tea.</memory>'));
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    $body = cachingBodies()[0];
    expect(cachingMarks($body))->toBe([['auto', '5m'], ['system.0', '5m']])
        ->and($body['system'][0]['text'])->toBe('You are the support persona.')
        // Anthropic cannot take a system message in `messages` yet (G-441):
        // the volatile context is its own system block, after the marked one.
        ->and($body['system'][1])->toBe(['type' => 'text', 'text' => '<memory>Ada prefers tea.</memory>'])
        ->and(json_encode($body['messages']))->not->toContain('Ada prefers tea');
});

it('keeps every byte through the cached system block identical when the memory changes between turns', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5');
    $turn = 0;
    app(MemoryHooks::class)->provide(cachingContext(function () use (&$turn): string {
        return '<memory>turn '.(++$turn).'</memory>';
    }));
    Http::fakeSequence()->push(cachingFixture('anthropic'))->push(cachingFixture('anthropic'));
    $ada = Participant::create(['name' => 'Ada']);

    app(PrismHarness::class)->for($ada)->session('chat')->send('First');
    app(PrismHarness::class)->for($ada->fresh())->session('chat')->send('Second');

    [$first, $second] = cachingBodies();
    expect($second['tools'])->toBe($first['tools'])
        ->and($second['system'][0])->toBe($first['system'][0])
        ->and($first['system'][1]['text'])->toBe('<memory>turn 1</memory>')
        ->and($second['system'][1]['text'])->toBe('<memory>turn 2</memory>');
});

it('puts OpenAI context after the newest user message as a system message, never records it, and keeps the prefix', function (): void {
    cachingSetUp('openai', 'gpt-4o');
    $turn = 0;
    app(MemoryHooks::class)->provide(cachingContext(function () use (&$turn): string {
        return '<memory>turn '.(++$turn).'</memory>';
    }));
    Http::fakeSequence()->push(cachingFixture('openai'))->push(cachingFixture('openai'));
    $ada = Participant::create(['name' => 'Ada']);

    app(PrismHarness::class)->for($ada)->session('chat')->send('First');
    $session = app(PrismHarness::class)->for($ada->fresh())->session('chat');
    $session->send('Second');

    [$first, $second] = cachingBodies();
    $roles = fn (array $body): array => array_map(fn (array $item): string => ($item['role'] ?? $item['type']).':'.json_encode($item['content'] ?? null), $body['input']);
    // Every byte before the history is the same; the context follows the new
    // user message as a SYSTEM item and is not replayed next turn.
    expect($second['input'][0])->toBe($first['input'][0])
        ->and($first['input'][0]['content'])->toBe('You are the support persona.')
        ->and($roles($first)[2] ?? null)->toBe('system:'.json_encode('<memory>turn 1</memory>'))
        ->and(json_encode($second['input']))->not->toContain('turn 1')
        ->and(end($second['input']))->toBe(['role' => 'system', 'content' => '<memory>turn 2</memory>'])
        ->and(json_encode(iterator_to_array($session->thread()->messages(), false)))->not->toContain('<memory>');
    // No user-role item ever carries the context.
    foreach ([$first, $second] as $body) {
        foreach ($body['input'] as $item) {
            if (($item['role'] ?? null) === 'user') {
                expect(json_encode($item))->not->toContain('<memory>');
            }
        }
    }
});

it('sends no prompt_cache_key and no session or participant identity to OpenAI', function (): void {
    cachingSetUp('openai', 'gpt-4o');
    Http::fakeSequence()->push(cachingFixture('openai'));
    $ada = Participant::create(['name' => 'Ada Lovelace']);
    $session = app(PrismHarness::class)->for($ada)->session('chat');

    $session->send('Hello');

    $raw = (string) Http::recorded()->first()[0]->body();
    // The core cannot carry the key yet (G-391.2 core track): no hint, never a
    // half-formed field.
    expect($raw)->not->toContain('prompt_cache')
        ->and($raw)->not->toContain($session->key())
        ->and($raw)->not->toContain('Ada Lovelace');
});

it('derives the prompt-cache key from the shared prefix only, never from who is asking', function (): void {
    $policy = CachePolicy::defaults();
    $build = fn (array $contexts): PromptLayout => PromptLayout::build('openai', 'gpt-4o', 'persona', $contexts, $policy, ['lookup', 'weather'], [], 'conversation', true);

    $ada = $build([['text' => 'Ada, tenant acme', 'stable' => true], ['text' => 'memory: tea', 'stable' => false]]);
    $bob = $build([['text' => 'Bob, tenant globex', 'stable' => true], ['text' => 'memory: coffee', 'stable' => false]]);

    // Even text a host wrongly declared Stable never reaches the key.
    expect($ada->promptCacheKey)->toBe($bob->promptCacheKey)
        ->and($ada->promptCacheKey)->toMatch('/^phk1_[0-9a-f]{32}$/')
        ->and($ada->prefixDigest)->not->toBe($bob->prefixDigest)
        ->and(PromptLayout::build('openai', 'gpt-4o', 'persona', [], new CachePolicy(key: 'off'), [], [], 'conversation', true)->promptCacheKey)->toBeNull()
        ->and(PromptLayout::build('anthropic', 'm', 'persona', [], $policy, [], [], 'conversation', true)->promptCacheKey)->toBeNull();
    // Length-prefixed, so a name cannot be shifted into the prompt.
    expect(PromptLayout::keyFor('openai', 'm', 'b', ['ab'], $policy))->not->toBe(PromptLayout::keyFor('openai', 'm', 'ab', ['a'], $policy));
});

it('leaves its own marks out, conversation first, when the host marks fill the four', function (int $hostTools, array $expected, array $dropped): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', ['tools' => ['t1', 't2', 't3', 't4']]);
    $tools = app(ToolRegistry::class);
    foreach (['t1', 't2', 't3', 't4'] as $index => $name) {
        $tool = (new Tool)->as($name)->for('T.')->using(fn (): string => 'ok');
        if ($index < $hostTools) {
            $tool->withProviderOptions(['cacheType' => 'ephemeral']);
        }
        in_array($name, $tools->names(), true) ? $tools->replace($tool, 'legacy') : $tools->register($tool);
    }
    Event::fake([CacheMarksDropped::class]);
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    $marks = cachingMarks(cachingBodies()[0]);
    expect(count($marks))->toBeLessThanOrEqual(4)
        ->and(array_values(array_filter($marks, fn (array $m): bool => ! str_starts_with($m[0], 'tools.'))))->toBe($expected);
    $dropped === []
        ? Event::assertNotDispatched(CacheMarksDropped::class)
        : Event::assertDispatched(CacheMarksDropped::class, fn (CacheMarksDropped $e): bool => $e->dropped === $dropped);
})->with([
    'two host marks: both of ours fit' => [2, [['auto', '5m'], ['system.0', '5m']], []],
    'three host marks: B2 goes' => [3, [['system.0', '5m']], [['mark' => 'conversation', 'reason' => 'budget']]],
    'four host marks: both go' => [4, [], [['mark' => 'conversation', 'reason' => 'budget'], ['mark' => 'system', 'reason' => 'budget']]],
]);

it('never puts a one-hour system mark after a five-minute host tool mark', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', ['cache' => ['system' => '1h']]);
    app(ToolRegistry::class)->replace((new Tool)->as('lookup')->for('L.')->withStringParameter('q', 'Q')
        ->using(fn (string $q): string => 'ok')->withProviderOptions(['cacheType' => 'ephemeral']), 'legacy');
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    $marks = cachingMarks(cachingBodies()[0]);
    expect(array_column($marks, 1))->not->toContain('1h')
        ->and(array_column($marks, 0))->not->toContain('system.0');
});

it('places the one-hour system mark when nothing before it is shorter', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', ['cache' => ['system' => '1h']]);
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    expect(cachingMarks(cachingBodies()[0]))->toBe([['auto', '5m'], ['system.0', '1h']]);
});

it('does not add a second moving mark when the host set the automatic one', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', ['provider_options' => ['cache_control' => ['type' => 'ephemeral']]]);
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    expect(cachingMarks(cachingBodies()[0]))->toBe([['auto', '5m'], ['system.0', '5m']]);
});

it('sends no marks at all when the policy is off, and none for a sensitive mode\'s conversation', function (array $mode, array $expected): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', $mode);
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    expect(cachingMarks(cachingBodies()[0]))->toBe($expected);
})->with([
    'off' => [['cache' => ['system' => 'off', 'conversation' => 'off']], []],
    'sensitive' => [['sensitive' => true], [['system.0', '5m']]],
]);

it('never puts a sensitive mode\'s context before a cache mark, even context a host declared Stable', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', ['sensitive' => true]);
    app(MemoryHooks::class)->provide(cachingContext(fn (): string => '<memory>Ada, diagnosis</memory>', stable: true));
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    $body = cachingBodies()[0];
    // The only mark is on the mode's own prompt; the context comes after it,
    // unmarked, and nothing after the context is marked.
    expect(cachingMarks($body))->toBe([['system.0', '5m']])
        ->and($body['system'][0]['text'])->toBe('You are the support persona.')
        ->and($body['system'][1])->toBe(['type' => 'text', 'text' => '<memory>Ada, diagnosis</memory>'])
        ->and($body)->not->toHaveKey('cache_control');
});

/** Nothing of a refused run was written: no thread row, no run, no run history. */
function cachingNothingRecorded(Participant $participant): void
{
    // Read back through a new session object, never the one that was refused.
    $session = app(PrismHarness::class)->for($participant)->session('chat');
    $state = $session->state();
    expect(iterator_to_array($session->thread()->messages(), false))->toBe([])
        ->and($state['run'] ?? null)->toBeNull()
        ->and($state['run_history'] ?? [])->toBe([]);
}

it('refuses a sensitive run whose context would sit before a host cache mark, before anything is sent or recorded', function (string $entry, array $options): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', ['sensitive' => true, 'provider_options' => $options]);
    app(MemoryHooks::class)->provide(cachingContext(fn (): string => '<memory>Ada, diagnosis</memory>'));
    Http::fakeSequence()->push(cachingFixture('anthropic'));
    $ada = Participant::create(['name' => 'Ada']);
    $session = app(PrismHarness::class)->for($ada)->session('chat');

    try {
        match ($entry) {
            'send' => $session->send('Hello'),
            'structured' => $session->sendStructured('Hello', new ObjectSchema('answer', 'The answer.', [new StringSchema('text', 'Text.')], ['text'])),
            'stream' => iterator_to_array($session->stream('Hello'), false),
        };
        $this->fail('A sensitive context before a host mark was sent.');
    } catch (CachePolicyWidened $refused) {
        expect($refused->code())->toBe('cache_policy_widened');
    }
    expect(Http::recorded())->toHaveCount(0);
    cachingNothingRecorded($ada);
})->with(['send', 'structured', 'stream'])->with([
    'automatic' => [['cache_control' => ['type' => 'ephemeral']]],
    // Core sends any value that is not null, so every form is a mark.
    'automatic as an object' => [['cache_control' => (object) ['type' => 'ephemeral']]],
    'automatic as an object with a TTL' => [['cache_control' => (object) ['type' => 'ephemeral', 'ttl' => '1h']]],
    'automatic as a string' => [['cache_control' => 'ephemeral']],
    'tool results' => [['tool_result_cache_type' => 'ephemeral']],
]);

it('refuses a host mark after a sensitive mode\'s prompt whatever the provider is called', function (string $provider, string $entry, array $options): void {
    // Decided by what the request would carry, never by the provider's name:
    // the stock Anthropic map registered under another name marks the same.
    if ($provider === 'my-claude') {
        app(PrismManager::class)->extend('my-claude', static fn ($app, array $config): Provider => new Anthropic('sk-test', '2023-06-01', 'https://api.anthropic.com/v1'));
    }
    cachingSetUp($provider, 'claude-sonnet-5-5', ['sensitive' => true, 'provider_options' => $options]);
    Http::fakeSequence()->push(cachingFixture('anthropic'));
    $ada = Participant::create(['name' => 'Ada']);
    $session = app(PrismHarness::class)->for($ada)->session('chat');

    try {
        match ($entry) {
            'send' => $session->send('Hello'),
            'structured' => $session->sendStructured('Hello', new ObjectSchema('answer', 'The answer.', [new StringSchema('text', 'Text.')], ['text'])),
            'stream' => iterator_to_array($session->stream('Hello'), false),
        };
        $this->fail('A sensitive context before a host mark was sent.');
    } catch (CachePolicyWidened $refused) {
        expect($refused->code())->toBe('cache_policy_widened');
    }
    expect(Http::recorded())->toHaveCount(0);
    cachingNothingRecorded($ada);
})->with(['openrouter', 'requesty', 'my-claude'])->with(['send', 'structured', 'stream'])->with([
    'automatic' => [['cache_control' => ['type' => 'ephemeral']]],
    'automatic as an object' => [['cache_control' => (object) ['type' => 'ephemeral']]],
    'tool results' => [['tool_result_cache_type' => 'ephemeral']],
]);

it('counts a host automatic mark in any form toward the four', function (mixed $automatic): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', ['tools' => ['t1', 't2', 't3'], 'provider_options' => ['cache_control' => $automatic]]);
    $tools = app(ToolRegistry::class);
    foreach (['t1', 't2', 't3'] as $name) {
        $tool = (new Tool)->as($name)->for('T.')->using(fn (): string => 'ok')->withProviderOptions(['cacheType' => 'ephemeral']);
        in_array($name, $tools->names(), true) ? $tools->replace($tool, 'legacy') : $tools->register($tool);
    }
    Event::fake([CacheMarksDropped::class]);
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    // Three host tool marks and the host's automatic one fill the four, so
    // the harness places neither of its own.
    $marks = cachingMarks(cachingBodies()[0]);
    expect($marks)->toHaveCount(4)
        ->and(array_values(array_filter($marks, fn (array $m): bool => ! str_starts_with($m[0], 'tools.'))))->toBe([['auto', '5m']]);
    Event::assertDispatched(CacheMarksDropped::class, fn (CacheMarksDropped $e): bool => in_array(['mark' => 'system', 'reason' => 'budget'], $e->dropped, true));
})->with([
    'an array' => [['type' => 'ephemeral']],
    'an object' => [(object) ['type' => 'ephemeral']],
]);

it('keeps a sensitive mode\'s context out of the cache key and the cached prefix on OpenAI', function (): void {
    $policy = CachePolicy::defaults(true);
    $build = fn (string $text): PromptLayout => PromptLayout::build('openai', 'gpt-4o', 'persona', [['text' => $text, 'stable' => true]], $policy, ['t'], [], 'conversation', true, true);
    $ada = $build('Ada, diagnosis');
    $bob = $build('Bob, diagnosis');

    expect($ada->promptCacheKey)->toBe($bob->promptCacheKey)
        // Stable was declared, but a sensitive mode never puts context in the prefix.
        ->and($ada->prefixDigest)->toBe($bob->prefixDigest)
        ->and($ada->systemBlocks)->toBe([['text' => 'persona', 'stable' => true, 'cacheTtl' => null]])
        ->and($ada->contextMessages)->toBe(['Ada, diagnosis']);
});

it('lets a run narrow the mode\'s policy and refuses one that widens it', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5');
    Http::fakeSequence()->push(cachingFixture('anthropic'));
    $ada = Participant::create(['name' => 'Ada']);

    app(PrismHarness::class)->for($ada)->cache(new CachePolicy('off', 'off', 'off'))->session('chat')->send('Hello');
    expect(cachingMarks(cachingBodies()[0]))->toBe([]);

    $bob = Participant::create(['name' => 'Bob']);
    $wider = app(PrismHarness::class)->for($bob)->cache(new CachePolicy('1h', 'on', 'auto'))->session('chat');
    expect(fn () => $wider->send('Again'))->toThrow(CachePolicyWidened::class);
    expect(Http::recorded())->toHaveCount(1);
    cachingNothingRecorded($bob);
});

it('puts everything back in one unmarked system prompt for a mode that opts back', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', ['context_position' => 'system_prompt']);
    app(MemoryHooks::class)->provide(cachingContext(fn (): string => '<memory>tea</memory>'));
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    $body = cachingBodies()[0];
    expect($body['system'])->toBe([['type' => 'text', 'text' => "You are the support persona.\n\n<memory>tea</memory>"]])
        ->and(cachingMarks($body))->toBe([['auto', '5m']]);
});

it('joins a Stable provider\'s text to the cached block and leaves the volatile one out of it', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5');
    app(MemoryHooks::class)->provide(cachingContext(fn (): string => '<memory>tea</memory>'));
    app(MemoryHooks::class)->provide(cachingContext(fn (): string => '<handbook>shared</handbook>', stable: true));
    Http::fakeSequence()->push(cachingFixture('anthropic'));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello');

    $system = cachingBodies()[0]['system'];
    expect($system[0]['text'])->toBe("You are the support persona.\n\n<handbook>shared</handbook>")
        ->and($system[0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and($system[1])->toBe(['type' => 'text', 'text' => '<memory>tea</memory>']);
});

it('sends tools in the mode\'s order, whatever order they were registered in', function (): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', ['tools' => ['weather', 'lookup']]);
    Http::fakeSequence()->push(cachingFixture('anthropic'))->push(cachingFixture('anthropic'));
    $ada = Participant::create(['name' => 'Ada']);

    app(PrismHarness::class)->for($ada)->session('chat')->send('One');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'lookup', 'weather']);
    app(PrismHarness::class)->for($ada->fresh())->session('chat')->send('Two');

    [$first, $second] = cachingBodies();
    expect(array_column($first['tools'], 'name'))->toBe(['weather', 'lookup'])
        ->and($second['tools'])->toBe($first['tools']);
});

it('refuses a capped run that writes a one-hour cache without a one-hour write price', function (array $price, bool $refused): void {
    cachingSetUp('anthropic', 'budget-model', ['cache' => ['system' => '1h']]);
    $run = RunContext::root('cache-1h', new RunBudget(2, 1.0, maxOutputTokensPerCall: 10), [
        'anthropic' => ['budget-model' => ['inputPerMTok' => 1, 'outputPerMTok' => 1, 'cacheWritePerMTok' => 1.25, 'toolOverheadTokens' => 286, ...$price]],
    ]);
    Http::fakeSequence()->push(cachingFixture('anthropic'));
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');

    $send = fn () => $session->send('Hello', context: $run);

    if ($refused) {
        expect($send)->toThrow(fn (RunNotPermitted $e) => expect($e->code())->toBe('budget_unpriced'));
        expect(Http::recorded())->toHaveCount(0);
    } else {
        $send();
        expect(Http::recorded())->toHaveCount(1);
    }
})->with([
    'no one-hour price' => [[], true],
    'one-hour price set' => [['cacheWrite1hPerMTok' => 2], false],
]);

it('refuses a malformed cache declaration rather than caching anyway', function (array $mode): void {
    cachingSetUp('anthropic', 'claude-sonnet-5-5', $mode);

    expect(fn () => app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('Hello'))
        ->toThrow(InvalidArgumentException::class, 'malformed cache');
})->with([
    'unknown ttl' => [['cache' => ['system' => '2h']]],
    'unknown key' => [['cache' => ['conversaton' => 'off']]],
    'string sensitive' => [['sensitive' => 'false']],
    'unknown position' => [['context_position' => 'user']],
    'list' => [['cache' => ['5m']]],
    'sensitive conversation on' => [['sensitive' => true, 'cache' => ['conversation' => 'on']]],
]);

it('produces the reference layout for every corpus vector, the bytes the ports must match', function (): void {
    $corpus = json_decode((string) file_get_contents(__DIR__.'/Fixtures/prompt-cache-layout.json'), true);
    expect($corpus)->not->toBeEmpty();
    foreach ($corpus as $name => $case) {
        $in = $case['input'];
        $build = fn (): PromptLayout => PromptLayout::build($in['provider'], $in['model'], $in['base'], $in['contexts'],
            new CachePolicy(...$in['policy']), $in['toolNames'], $in['hostMarks'], $in['position'], $in['newUserTurn'], $in['sensitive'] ?? false);
        if (isset($case['error'])) {
            try {
                $build();
                $this->fail($name.' built a layout the reference refuses.');
            } catch (CachePolicyWidened $refused) {
                expect($refused->code())->toBe($case['error'], $name);
            }

            continue;
        }
        expect(json_encode($build()->toArray()))->toBe(json_encode($case['layout']), $name);
    }
});

// Defence in depth: core's OpenRouter and Requesty maps send a message's
// cacheType as a mark. The harness has no route for a host to put one there
// today, but should one appear, a sensitive mode refuses it as on Anthropic.
it('refuses a host mark after a sensitive mode\'s prompt on every provider core marks messages for', function (string $provider): void {
    foreach (['messages', 'last', 'auto'] as $at) {
        expect(fn () => CacheBreakpoints::refuseSensitive($provider, true, [['at' => $at, 'ttl' => '5m']]))
            ->toThrow(CachePolicyWidened::class);
    }
    CacheBreakpoints::refuseSensitive($provider, true, [['at' => 'tools', 'ttl' => '5m']]);
    CacheBreakpoints::refuseSensitive($provider, false, [['at' => 'messages', 'ttl' => '5m']]);
})->with(['anthropic', 'openrouter', 'requesty', 'OpenRouter']);
