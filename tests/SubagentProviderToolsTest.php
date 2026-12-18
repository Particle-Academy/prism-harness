<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\SessionStoreManager;
use Tests\Fixtures\Participant;

// A subagent is offered only provider tools its parent run kept: a child run
// sends a tool its own mode declares only when the run that started it sent
// the SAME tool (type, name and options). The bound fails closed.

const SPT_FETCH = ['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['max_uses' => 3, 'allowed_domains' => ['example.com']]];
const SPT_SEARCH = ['type' => 'web_search_20250305', 'name' => 'web_search', 'options' => ['max_uses' => 2]];

/** @param list<array<string, mixed>> $parent @param list<array<string, mixed>> $child */
function sptSetUp(array $parent, array $child): void
{
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.system_prompt', 'You are the support persona.');
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.provider_tools', $parent);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => [], 'skills' => [], 'max_steps' => 4, 'provider_tools' => $child,
    ]);
}

/** @param list<array<string, mixed>> $content */
function sptReply(array $content, string $stop = 'end_turn'): string
{
    return (string) json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
        'content' => $content, 'stop_reason' => $stop, 'stop_sequence' => null, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);
}

/** The provider tools each request body carried, in order: parent step, child step, parent step. */
function sptRun(?array $narrowed = null, int $later = 0): array
{
    Http::preventStrayRequests();
    $sequence = Http::fakeSequence()
        ->push(sptReply([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'run_op', 'input' => ['task' => 'Run the billing Op']]], 'tool_use'))
        ->push(sptReply([['type' => 'text', 'text' => 'Op ran.']]))
        ->push(sptReply([['type' => 'text', 'text' => 'Done.']]));
    for ($turn = 0; $turn < $later; $turn++) {
        $sequence->push(sptReply([['type' => 'text', 'text' => 'Again.']]));
    }
    $session = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    if ($narrowed !== null) {
        $session->usingProviderTools($narrowed);
    }
    $session->send('go');

    $bodies = array_map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true), Http::recorded()->all());
    expect($bodies)->toHaveCount(3)
        ->and($bodies[1]['system'][0]['text'] ?? null)->toContain('You run one Op.');

    return array_map(fn (array $body): array => array_values(array_filter($body['tools'] ?? [],
        fn (array $tool): bool => isset($tool['type']) && $tool['type'] !== 'custom' && ! isset($tool['input_schema']))), $bodies);
}

it('offers a subagent none of its own provider tools when the parent run sent none', function (): void {
    sptSetUp([], [SPT_FETCH]);

    expect(sptRun()[1])->toBe([]);
});

it('offers a subagent none of the parent mode\'s tools the parent run narrowed away', function (): void {
    sptSetUp([SPT_FETCH], [SPT_FETCH]);

    $sent = sptRun([]);
    expect($sent[0])->toBe([])->and($sent[1])->toBe([]);
});

it('offers a subagent a provider tool its parent run sent, declared identically', function (): void {
    sptSetUp([SPT_FETCH, SPT_SEARCH], [SPT_FETCH]);

    expect(sptRun()[1])->toBe([['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'max_uses' => 3, 'allowed_domains' => ['example.com']]]);
});

it('never passes a child provider tool that shares only the parent tool\'s name', function (array $child): void {
    sptSetUp([SPT_FETCH], [$child]);

    expect(sptRun()[1])->toBe([]);
})->with([
    'wider allowed_domains' => [['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['max_uses' => 3, 'allowed_domains' => ['example.com', 'evil.test']]]],
    'no allowed_domains at all' => [['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['max_uses' => 3]]],
    'more max_uses' => [['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['max_uses' => 50, 'allowed_domains' => ['example.com']]]],
    'another type' => [['type' => 'web_search_20250305', 'name' => 'web_fetch', 'options' => ['max_uses' => 3, 'allowed_domains' => ['example.com']]]],
]);

it('compares a tool\'s options as data, a map\'s key order aside', function (): void {
    sptSetUp([SPT_FETCH], [['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['allowed_domains' => ['example.com'], 'max_uses' => 3]]]);

    expect(sptRun()[1])->toBe([['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'allowed_domains' => ['example.com'], 'max_uses' => 3]]);
});

it('bounds a grandchild by what the child sent, not by what the child\'s mode declares', function (): void {
    sptSetUp([SPT_FETCH], [SPT_FETCH, SPT_SEARCH]);
    config()->set('prism-harness.agent.modes.op_runner.subagents', [
        'run_deep' => ['description' => 'Go deeper.', 'mode' => 'deep_runner', 'max_steps' => 2],
    ]);
    config()->set('prism-harness.agent.modes.deep_runner', [
        'system_prompt' => 'You go deeper.', 'tools' => [], 'skills' => [], 'max_steps' => 2, 'provider_tools' => [SPT_FETCH, SPT_SEARCH],
    ]);
    Http::preventStrayRequests();
    Http::fakeSequence()
        ->push(sptReply([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'run_op', 'input' => ['task' => 'Run it']]], 'tool_use'))
        ->push(sptReply([['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'run_deep', 'input' => ['task' => 'Deeper']]], 'tool_use'))
        ->push(sptReply([['type' => 'text', 'text' => 'Deep done.']]))
        ->push(sptReply([['type' => 'text', 'text' => 'Op ran.']]))
        ->push(sptReply([['type' => 'text', 'text' => 'Done.']]));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('go');

    $bodies = array_map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true), Http::recorded()->all());
    expect($bodies)->toHaveCount(5)
        ->and(array_column(sptProviderTools($bodies[1]), 'name'))->toBe(['web_fetch'])
        ->and($bodies[2]['system'][0]['text'] ?? null)->toContain('You go deeper.')
        ->and(array_column(sptProviderTools($bodies[2]), 'name'))->toBe(['web_fetch']);
});

it('keeps the bound on every later turn on the child: a new message sends only what the parent run sent', function (array $parent, array $expected): void {
    sptSetUp($parent, [SPT_FETCH, SPT_SEARCH]);
    sptRun(later: 1);

    app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat::sub::run_op')->send('again');

    $bodies = array_map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true), Http::recorded()->all());
    expect($bodies)->toHaveCount(4)
        ->and($bodies[3]['system'][0]['text'] ?? null)->toContain('You run one Op.')
        ->and(array_column(sptProviderTools($bodies[3]), 'name'))->toBe($expected);
})->with([
    'the parent sent none' => [[], []],
    'the parent sent web_fetch' => [[SPT_FETCH], ['web_fetch']],
]);

it('fails closed for a child whose saved record holds no bound it can read: no provider tool', function (string $how): void {
    sptSetUp([SPT_FETCH], [SPT_FETCH]);
    sptRun(later: 1);
    $key = app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat::sub::run_op')->key().':child';
    $durable = app(SessionStoreManager::class)->durable();
    $record = $durable->get($key);
    expect($record['child_binding']['provider_tools'] ?? null)->toBe([SPT_FETCH]);
    match ($how) {
        'missing' => $record['child_binding'] = array_diff_key($record['child_binding'], ['provider_tools' => true]),
        'null' => $record['child_binding']['provider_tools'] = null,
        'not a list' => $record['child_binding']['provider_tools'] = ['web_fetch' => SPT_FETCH],
        'a list of names' => $record['child_binding']['provider_tools'] = ['web_fetch'],
        'a malformed declaration' => $record['child_binding']['provider_tools'] = [['type' => 'web_fetch_20250910', 'name' => 'web_fetch', 'options' => ['type' => 'x']]],
    };
    $durable->put($key, $record);

    app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat::sub::run_op')->send('again');

    $bodies = array_map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true), Http::recorded()->all());
    expect($bodies)->toHaveCount(4)
        ->and(sptProviderTools($bodies[3]))->toBe([]);
})->with(['missing', 'null', 'not a list', 'a list of names', 'a malformed declaration']);

it('reads a linked child with no record at all as bounded to none', function (): void {
    sptSetUp([SPT_FETCH], [SPT_FETCH]);
    sptRun();
    $child = app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat::sub::run_op');
    app(SessionStoreManager::class)->durable()->forget($child->key().':child');

    expect($child->childProviderTools())->toBe([]);
});

it('bounds a session no runner started by its own mode alone', function (): void {
    sptSetUp([], [SPT_FETCH]);
    Http::preventStrayRequests();
    Http::fakeSequence()->push(sptReply([['type' => 'text', 'text' => 'Mine.']]));

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('own')->usingMode('op_runner')->send('go');

    $bodies = array_map(fn (array $pair): array => json_decode((string) $pair[0]->body(), true), Http::recorded()->all());
    expect(array_column(sptProviderTools($bodies[0]), 'name'))->toBe(['web_fetch']);
});

/** The provider tools an Anthropic body carries. */
function sptProviderTools(array $body): array
{
    return array_values(array_filter($body['tools'] ?? [], fn (array $tool): bool => isset($tool['type']) && $tool['type'] !== 'custom' && ! isset($tool['input_schema'])));
}
