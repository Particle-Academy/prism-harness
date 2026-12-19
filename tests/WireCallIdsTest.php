<?php

declare(strict_types=1);

// No provider request carries one tool-call id twice (nor, on OpenAI
// Responses, one item id twice), whatever ids the stored rows hold: a host
// step that reuses an id with other arguments, and two calls the model gives
// one id in one step, are each sent under an id of their own, and each is
// sent its OWN result. Stored rows keep the ids they were given. Output-only
// checks: the request bodies the provider received, and the stored rows.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\DuplicateToolCallId;
use Prism\Harness\Flow\PrismLlmClient;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\StepCalls;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Support\WireRequest;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Contracts\Thread as ThreadContract;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\BooleanSchema;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Structured\PendingRequest as StructuredPending;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Support\G360;
use Tests\Support\SentRequests;

const WIRE_ID_CAP = 64;

beforeEach(function (): void {
    Http::preventStrayRequests();
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['echo', 'weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class, SubagentRunner::class, RunTrees::class, Plans::class] as $class) {
        app()->forgetInstance($class);
    }
    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('echo')->for('Echo.')->withStringParameter('text', 'Text')
            ->using(function (string $text) use (&$ran): string {
                $ran[] = 'echo:'.$text;

                return 'echoed '.$text;
            }),
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = 'weather:'.$city;

                return 'Sunny in '.$city;
            }),
    ]);
});

/**
 * Every Responses request body the provider received: its calls (call_id =>
 * arguments, in order) and its outputs (call_id => output, in order).
 *
 * @return list<array{body: array<array-key, mixed>, calls: list<array{call_id: string, id: string, arguments: string}>, outputs: list<array{call_id: string, output: string}>}>
 */
function wireRequests(): array
{
    $out = [];
    foreach (Http::recorded() as [$request]) {
        $body = json_decode((string) $request->body(), true);
        $calls = [];
        $outputs = [];
        foreach ($body['input'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'function_call') {
                $calls[] = ['call_id' => (string) ($item['call_id'] ?? ''), 'id' => (string) ($item['id'] ?? ''), 'arguments' => (string) ($item['arguments'] ?? '')];
            }
            if (($item['type'] ?? null) === 'function_call_output') {
                $outputs[] = ['call_id' => (string) ($item['call_id'] ?? ''), 'output' => (string) ($item['output'] ?? '')];
            }
        }
        $out[] = ['body' => $body, 'calls' => $calls, 'outputs' => $outputs];
    }

    return $out;
}

/** The output each call received, by its arguments: what the model is told each call returned. */
function wireOwnResults(array $request): array
{
    $byId = [];
    foreach ($request['outputs'] as $output) {
        $byId[$output['call_id']][] = $output['output'];
    }
    $pairs = [];
    foreach ($request['calls'] as $call) {
        $pairs[] = [$call['arguments'], $byId[$call['call_id']] ?? []];
    }

    return $pairs;
}

/** Every id a request body carries twice, of any kind. */
function wireDuplicates(array $request): array
{
    return SentRequests::duplicateIds($request['body']);
}

function wireSession()
{
    return G360::session();
}

/** The stored tool call ids, oldest first. */
function wireStoredCallIds(): array
{
    $ids = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->get() as $row) {
        foreach (json_decode((string) $row->payload, true)['tool_calls'] ?? [] as $call) {
            $ids[] = $call['id'] ?? null;
        }
    }

    return $ids;
}

it('sends a host call that reuses an answered call id with other arguments under an id of its own, with its own result', function (string $shape): void {
    G360::raw([['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"one"}', 'call_id' => 'c1', 'name' => 'echo']]);
    G360::text('Done.');
    wireSession()->send('Echo one.');
    // The host's calls carry the model call's item id and call id.
    $original = new ToolCall('fc_1', 'echo', ['text' => 'one'], 'c1');
    $changed = new ToolCall('fc_1', 'echo', ['text' => 'two'], 'c1');
    $calls = $shape === 'changed' ? [$changed] : [$original, $changed];
    $results = $shape === 'changed'
        ? [new ToolResult('fc_1', 'echo', ['text' => 'two'], 'host two', 'c1')]
        : [new ToolResult('fc_1', 'echo', ['text' => 'one'], 'host one', 'c1'), new ToolResult('fc_1', 'echo', ['text' => 'two'], 'host two', 'c1')];
    wireSession()->thread()->record([new AssistantMessage('', $calls), new ToolResultMessage($results)]);
    G360::text('Next.');
    wireSession()->send('And?');
    $last = wireRequests()[array_key_last(wireRequests())];

    expect(wireDuplicates($last))->toBe([])
        ->and(collect(wireOwnResults($last))->map(fn (array $pair): array => [json_decode($pair[0], true)['text'] ?? null, $pair[1]])->all())
        ->toBe([['one', ['echoed one']], ['two', ['host two']]])
        ->and(wireStoredCallIds())->toBe($shape === 'changed' ? ['fc_1', 'fc_1'] : ['fc_1', 'fc_1', 'fc_1']);
})->with(['changed', 'original and changed']);

it('sends two calls the model gave one id in one step under ids of their own, each with its own result', function (): void {
    G360::raw([
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"one"}', 'call_id' => 'c1', 'name' => 'echo'],
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"two"}', 'call_id' => 'c1', 'name' => 'echo'],
    ]);
    G360::text('Done.');
    wireSession()->send('Echo both.');
    G360::text('Again.');
    wireSession()->send('And?');

    foreach (array_slice(wireRequests(), 1) as $request) {
        expect(wireDuplicates($request))->toBe([])
            ->and(collect(wireOwnResults($request))->map(fn (array $pair): array => [json_decode($pair[0], true)['text'] ?? null, $pair[1]])->all())
            ->toBe([['one', ['echoed one']], ['two', ['echoed two']]]);
    }
    // The same rows get the same wire ids whichever path sends them: the
    // run's own next step, and the next run's history.
    [, $inRun, $history] = wireRequests();
    expect(array_slice($history['calls'], 0, count($inRun['calls'])))->toBe($inRun['calls'])
        ->and(array_slice($history['outputs'], 0, count($inRun['outputs'])))->toBe($inRun['outputs'])
        ->and($this->ran)->toBe(['echo:one', 'echo:two'])
        ->and(wireStoredCallIds())->toBe(['fc_1', 'fc_1']);
});

it('sends a parked call and a host call that reuses its id with other arguments under ids of their own', function (): void {
    G360::raw([['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'c1', 'name' => 'weather']]);
    $approval = wireSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    G360::text('Done.');
    wireSession()->decide([new ToolApprovalResponse($approval, true)]);
    $thread = wireSession()->thread();
    $step = $thread->storedMessages()->where('type', 'assistant')->orderBy('position')->get()
        ->first(fn ($row): bool => ($row->payload['tool_calls'] ?? []) !== []);
    $payload = $step->payload;
    unset($payload['harness_tool_names'], $payload['harness_steps_used'], $payload['harness_steps_left'], $payload['harness_unsupplied']);
    $payload['tool_calls'] = [[...$payload['tool_calls'][0], 'arguments' => ['city' => 'Rome']]];
    $thread->record([MessageMapper::fromArray('assistant', $payload)]);
    G360::text('Next.');
    wireSession()->send('And?');

    foreach (wireRequests() as $request) {
        expect(wireDuplicates($request))->toBe([]);
    }
    expect($this->ran)->toBe(['weather:Paris']);
});

/** A thread's rows as a request sends them, mapped by core's Responses map. */
function wireReplay(array $rows): array
{
    $body = SentRequests::mapped(Thread::requestView($rows))['openai responses'];
    $calls = [];
    $outputs = [];
    foreach ($body['input'] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $calls[] = ['call_id' => (string) ($item['call_id'] ?? ''), 'id' => (string) ($item['id'] ?? ''), 'arguments' => (string) ($item['arguments'] ?? '')];
        }
        if (($item['type'] ?? null) === 'function_call_output') {
            $outputs[] = ['call_id' => (string) ($item['call_id'] ?? ''), 'output' => (string) ($item['output'] ?? '')];
        }
    }

    return ['body' => $body, 'calls' => $calls, 'outputs' => $outputs];
}

/** A runtime step of calls (id, token) and the row of results that answers it, each result naming its call's token. */
function wireStep(int $position, array $calls): array
{
    $toolCalls = [];
    $results = [];
    foreach ($calls as [$id, $token]) {
        $toolCalls[] = ['id' => $id, 'name' => 'echo', 'arguments' => ['text' => $token], 'result_id' => $id, 'reasoning_id' => null, 'reasoning_summary' => null];
        $results[] = ['tool_call_id' => $id, 'tool_name' => 'echo', 'args' => ['text' => $token], 'result' => 'r:'.$token, 'tool_call_result_id' => $id, 'artifacts' => []];
    }

    return [
        ['position' => $position, 'type' => 'assistant', 'run_id' => 'run_x', 'harness' => true,
            'payload' => ['content' => '', 'tool_calls' => $toolCalls, 'additional_content' => [], 'tool_approval_requests' => []]],
        ['position' => $position + 1, 'type' => 'tool_result', 'run_id' => 'run_x', 'harness' => true,
            'payload' => ['tool_results' => $results, 'tool_approval_responses' => [], 'harness_answers_step' => ['position' => $position]]],
    ];
}

/** Whether every call on the wire has a unique id of allowed characters within the cap, and its own result only. */
function wireHolds(array $request): ?string
{
    if (wireDuplicates($request) !== []) {
        return 'duplicate ids '.json_encode(wireDuplicates($request));
    }
    foreach ($request['calls'] as $call) {
        foreach ([$call['call_id'], $call['id']] as $id) {
            if ($id !== '' && (strlen($id) > WIRE_ID_CAP || preg_match('/^[A-Za-z0-9_-]+$/', $id) !== 1)) {
                return 'id '.$id.' is not a provider-valid id';
            }
        }
    }
    foreach (wireOwnResults($request) as [$arguments, $outputs]) {
        if ($outputs !== ['r:'.(json_decode($arguments, true)['text'] ?? '')]) {
            return 'call '.$arguments.' was sent '.json_encode($outputs);
        }
    }

    return null;
}

it('sends unique ids when an original id looks like a remapped one, at the cap, and past it', function (array $steps): void {
    $rows = [['position' => 1, 'type' => 'user', 'run_id' => null, 'harness' => false, 'payload' => ['content' => 'Go.', 'additional_content' => [], 'additional_attributes' => []]]];
    foreach ($steps as $calls) {
        $rows = [...$rows, ...wireStep(count($rows) + 1, $calls)];
    }

    expect(wireHolds(wireReplay($rows)))->toBeNull();
})->with([
    'an original c1_1 beside two c1' => [[[['c1_1', 'a']], [['c1', 'b']], [['c1', 'c']]]],
    'an original c1_1 after two c1' => [[[['c1', 'a']], [['c1', 'b']], [['c1_1', 'c']]]],
    'one id three times' => [[[['c1', 'a']], [['c1', 'b']], [['c1', 'c']]]],
    'an id at the cap' => [[[[str_repeat('a', WIRE_ID_CAP), 'a']], [[str_repeat('a', WIRE_ID_CAP), 'b']]]],
    'an id one short of the cap' => [[[[str_repeat('b', WIRE_ID_CAP - 1), 'a']], [[str_repeat('b', WIRE_ID_CAP - 1), 'b']], [[str_repeat('b', WIRE_ID_CAP - 1), 'c']]]],
]);

it('keeps every earlier request a prefix of the next', function (): void {
    G360::raw([
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"one"}', 'call_id' => 'c1', 'name' => 'echo'],
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"two"}', 'call_id' => 'c1', 'name' => 'echo'],
    ]);
    G360::text('Done.');
    wireSession()->send('Echo both.');
    wireSession()->thread()->record([new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'three'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'three'], 'host three', 'c1')])]);
    G360::text('Next.');
    wireSession()->send('And?');
    G360::text('Last.');
    wireSession()->send('More?');
    $requests = wireRequests();

    for ($k = 1; $k < count($requests) - 1; $k++) {
        $before = $requests[$k]['body']['input'];
        expect(array_slice($requests[$k + 1]['body']['input'], 0, count($before)))->toBe($before);
    }
    expect(count($requests))->toBe(4);
});

it('sends unique ids, each call with its own result, whatever ids the stored rows hold', function (): void {
    $seed = (int) (getenv('PRISM_PROPERTY_SEED') ?: 20261217);
    mt_srand($seed);
    $pool = ['c1', 'c1_1', 'c1_2', 'c2', 'fc_1', str_repeat('z', WIRE_ID_CAP), str_repeat('y', WIRE_ID_CAP - 1)];
    for ($example = 0; $example < 300; $example++) {
        $rows = [['position' => 1, 'type' => 'user', 'run_id' => null, 'harness' => false, 'payload' => ['content' => 'Go.', 'additional_content' => [], 'additional_attributes' => []]]];
        $token = 0;
        for ($s = 0, $n = mt_rand(1, 4); $s < $n; $s++) {
            $calls = [];
            for ($c = 0, $m = mt_rand(1, 3); $c < $m; $c++) {
                $calls[] = [$pool[mt_rand(0, count($pool) - 1)], 't'.(++$token)];
            }
            $rows = [...$rows, ...wireStep(count($rows) + 1, $calls)];
        }
        $problem = wireHolds(wireReplay($rows));
        if ($problem !== null) {
            throw new RuntimeException('Wire ids do not hold (replay: PRISM_PROPERTY_SEED='.$seed.', example '.$example.'): '.$problem);
        }
    }
    expect(true)->toBeTrue();
});

/** One turn by the named route. */
function wireTurn(string $route, string $prompt): void
{
    match ($route) {
        'send' => wireSession()->send($prompt),
        'streamSteps' => iterator_to_array(wireSession()->streamSteps($prompt), false),
        'stream' => iterator_to_array(wireSession()->stream($prompt), false),
    };
}

it('sends each call under an id of its own, with its own result, on every route a run sends by', function (string $route, bool $capped): void {
    if ($capped) {
        // A run with a cost cap is priced step by step on its own route.
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing.openai.gpt-4o', ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]);
    }
    G360::raw([
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"one"}', 'call_id' => 'c1', 'name' => 'echo'],
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"two"}', 'call_id' => 'c1', 'name' => 'echo'],
    ]);
    G360::text('Done.');
    wireTurn($route, 'Echo both.');
    G360::text('Again.');
    wireTurn($route, 'And?');
    $requests = wireRequests();

    expect($requests)->toHaveCount(3);
    foreach (array_slice($requests, 1) as $request) {
        expect(wireDuplicates($request))->toBe([])
            ->and(collect(wireOwnResults($request))->map(fn (array $pair): array => [json_decode($pair[0], true)['text'] ?? null, $pair[1]])->all())
            ->toBe([['one', ['echoed one']], ['two', ['echoed two']]]);
    }
    expect($this->ran)->toBe(['echo:one', 'echo:two'])
        ->and(wireStoredCallIds())->toBe(['fc_1', 'fc_1']);
})->with(['send', 'streamSteps', 'stream'])->with(['uncapped' => false, 'capped' => true]);

it('sends a workflow model call over a session under the same wire ids', function (): void {
    G360::raw([
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"one"}', 'call_id' => 'c1', 'name' => 'echo'],
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"two"}', 'call_id' => 'c1', 'name' => 'echo'],
    ]);
    G360::text('Done.');
    wireSession()->send('Echo both.');
    G360::text('From the workflow.');

    (new PrismLlmClient('openai', 'gpt-4o', wireSession()))->complete('Summarise.');
    [, $inRun, $workflow] = wireRequests();

    expect(wireDuplicates($workflow))->toBe([])
        ->and($workflow['calls'])->toBe($inRun['calls'])
        ->and($workflow['outputs'])->toBe($inRun['outputs']);
});

it('answers each of two same-id host calls once, under ids of their own, when the host answered one', function (): void {
    G360::text('Hello.');
    wireSession()->send('Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('h1', 'echo', ['text' => 'a'], 'h1'), new ToolCall('h1', 'echo', ['text' => 'b'], 'h1')]),
        new ToolResultMessage([new ToolResult('h1', 'echo', ['text' => 'a'], 'host a', 'h1')]),
    ]);
    G360::text('Next.');
    wireSession()->send('And?');
    $last = wireRequests()[1];

    expect(wireDuplicates($last))->toBe([])
        ->and(array_map(fn (array $pair): int => count($pair[1]), wireOwnResults($last)))->toBe([1, 1])
        ->and(wireOwnResults($last)[0][1])->toBe(['host a'])
        ->and($this->ran)->toBe([]);
});

/** The code a refused turn carries, or null when the turn was not refused. */
function wireRefusal(Closure $turn): ?string
{
    try {
        $turn();
    } catch (Throwable $e) {
        if ($e instanceof HasErrorCode) {
            return $e->code();
        }

        throw $e;
    }

    return null;
}

/** One turn by any route a session sends by, a structured one included; its model answers with `$text`. */
function wireAnyTurn(string $route, string $prompt, string $text = 'Done.'): void
{
    if ($route === 'structured') {
        G360::text('{"ok":true}');
        wireSession()->sendStructured($prompt, new ObjectSchema('doc', 'A document.', [new BooleanSchema('ok', 'Ok.')], ['ok']));

        return;
    }
    G360::text($text);
    wireTurn($route, $prompt);
}

it('never sends one tool\'s result to a call of another tool that shares its id, on any route', function (string $route, array $args): void {
    wireAnyTurn($route, 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('x', 'echo', ['text' => 'a'], 'x'), new ToolCall('x', 'weather', ['city' => 'Paris'], 'x')]),
        new ToolResultMessage([new ToolResult('x', 'echo', $args, 'echo one', 'x'), new ToolResult('x', 'echo', $args, 'echo two', 'x')]),
    ]);

    expect(wireRefusal(fn () => wireAnyTurn($route, 'And?')))->toBe('duplicate_tool_call_id')
        ->and(Http::recorded())->toHaveCount(1)
        ->and($this->ran)->toBe([]);
})->with(['send', 'streamSteps', 'stream', 'structured'])->with([
    'the first call\'s arguments' => [['text' => 'a']],
    'no arguments' => [[]],
]);

it('sends each result of a step whose calls share an id to its own call, placed by the tool name it was stored with', function (string $route): void {
    // One id for three calls; the middle one is gated, and denied.
    G360::raw([
        ['id' => 'fc_b', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"1"}', 'call_id' => 'b', 'name' => 'echo'],
        ['id' => 'fc_b', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Oslo"}', 'call_id' => 'b', 'name' => 'weather'],
        ['id' => 'fc_b', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"2"}', 'call_id' => 'b', 'name' => 'echo'],
    ]);
    $approvals = wireSession()->send('Go.')->pendingApprovals();
    G360::text('Done.');
    wireSession()->decide([new ToolApprovalResponse($approvals[0]->approvalId, false)]);
    wireAnyTurn($route, 'And?');
    $last = wireRequests()[array_key_last(wireRequests())];
    $told = collect(wireOwnResults($last))->map(fn (array $pair): array => [json_decode($pair[0], true), $pair[1]])->all();

    expect($approvals)->toHaveCount(1)
        ->and(wireDuplicates($last))->toBe([])
        ->and($told[0])->toBe([['text' => '1'], ['echoed 1']])
        ->and($told[1][0])->toBe(['city' => 'Oslo'])
        ->and($told[1][1])->toHaveCount(1)
        ->and($told[1][1][0])->not->toStartWith('echoed')
        ->and($told[2])->toBe([['text' => '2'], ['echoed 2']])
        ->and($this->ran)->toBe(['echo:1', 'echo:2']);
})->with(['send', 'streamSteps', 'stream', 'structured']);

it('sends each call under an id of its own, with its own result, on the structured route', function (bool $capped): void {
    if ($capped) {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing.openai.gpt-4o', ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]);
    }
    G360::raw([
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"one"}', 'call_id' => 'c1', 'name' => 'echo'],
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"two"}', 'call_id' => 'c1', 'name' => 'echo'],
    ]);
    wireAnyTurn('structured', 'Echo both.');
    wireAnyTurn('structured', 'And?');
    $requests = wireRequests();

    expect($requests)->toHaveCount(3);
    foreach (array_slice($requests, 1) as $request) {
        expect(wireDuplicates($request))->toBe([])
            ->and(collect(wireOwnResults($request))->map(fn (array $pair): array => [json_decode($pair[0], true)['text'] ?? null, $pair[1]])->all())
            ->toBe([['one', ['echoed one']], ['two', ['echoed two']]]);
    }
    expect($this->ran)->toBe(['echo:one', 'echo:two'])
        ->and(wireStoredCallIds())->toBe(['fc_1', 'fc_1']);
})->with(['uncapped' => false, 'capped' => true]);

it('refuses, on the structured route, a step whose same-id results contradict their calls, sending nothing', function (bool $capped): void {
    if ($capped) {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing.openai.gpt-4o', ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]);
    }
    wireAnyTurn('structured', 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('x', 'echo', ['text' => 'one'], 'x'), new ToolCall('x', 'echo', ['text' => 'two'], 'x')]),
        new ToolResultMessage([new ToolResult('x', 'echo', ['text' => 'two'], 'r2', 'x'), new ToolResult('x', 'echo', ['text' => 'one'], 'r1', 'x')]),
    ]);

    expect(wireRefusal(fn () => wireAnyTurn('structured', 'And?')))->toBe('duplicate_tool_call_id')
        ->and(Http::recorded())->toHaveCount(1);
})->with(['uncapped' => false, 'capped' => true]);

it('records the rows of a turn sent under wire ids with the ids they hold, once each, on every route', function (string $route): void {
    G360::raw([
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"one"}', 'call_id' => 'c1', 'name' => 'echo'],
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"two"}', 'call_id' => 'c1', 'name' => 'echo'],
    ]);
    wireAnyTurn($route, 'Echo both.');
    // The next turn's history is renamed on the wire, and its own step too.
    G360::raw([['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"three"}', 'call_id' => 'c1', 'name' => 'echo']]);
    wireAnyTurn($route, 'Once more.');
    $rows = DB::table('harness_thread_messages')->orderBy('position')->get();
    $requests = wireRequests();

    expect(wireStoredCallIds())->toBe(['fc_1', 'fc_1', 'fc_1'])
        ->and($rows->where('type', 'tool_result')->map(fn ($row): array => array_column(json_decode((string) $row->payload, true)['tool_results'], 'tool_call_id'))->values()->all())
        ->toBe([['fc_1', 'fc_1'], ['fc_1']])
        ->and($rows->where('type', 'user')->count())->toBe(2)
        ->and($rows->where('type', 'assistant')->count())->toBe(4)
        ->and(wireDuplicates($requests[array_key_last($requests)]))->toBe([])
        ->and(collect(wireOwnResults($requests[array_key_last($requests)]))->map(fn (array $pair): array => [json_decode($pair[0], true)['text'] ?? null, $pair[1]])->all())
        ->toBe([['one', ['echoed one']], ['two', ['echoed two']], ['three', ['echoed three']]]);
})->with(['send', 'streamSteps', 'stream', 'structured']);

it('leaves the generation, and the response, holding the messages it was given, after a send and after a failed one', function (string $kind, bool $fails): void {
    $messages = [
        new UserMessage('Go.'),
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'one'], 'c1'), new ToolCall('c1', 'echo', ['text' => 'two'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'one'], 'r1', 'c1'), new ToolResult('c1', 'echo', ['text' => 'two'], 'r2', 'c1')]),
    ];
    $generation = $kind === 'text' ? Prism::text()->using('openai', 'gpt-4o')->withMessages($messages)
        : Prism::structured()->using('openai', 'gpt-4o')->withMessages($messages)->withSchema(new ObjectSchema('doc', 'A document.', [new BooleanSchema('ok', 'Ok.')], ['ok']));
    $seen = null;
    $send = function () use ($generation, $fails, &$seen) {
        $seen = array_map(fn ($message) => $message instanceof AssistantMessage ? array_map(fn (ToolCall $call): string => $call->id, $message->toolCalls) : null,
            $generation->toRequest()->messages());
        if ($fails) {
            throw new RuntimeException('provider down');
        }

        return $generation instanceof StructuredPending ? $generation->asStructured() : $generation->asText();
    };
    if (! $fails) {
        G360::text('{"ok":true}');
    }

    $response = null;
    try {
        $response = $kind === 'text' ? WireRequest::text($generation, $send) : WireRequest::structured($generation, $send);
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('provider down');
    }

    expect($seen[1])->toBe(['c1', 'c1_1'])
        ->and($generation->toRequest()->messages())->toBe($messages);
    if (! $fails) {
        // The response's steps carry the messages the run holds, never their
        // renamed copies: what a run records, pairs or resumes keeps its ids.
        expect(array_slice($response?->steps->first()?->messages ?? [], 0, 3))->toBe($messages);
    }
})->with(['text', 'structured'])->with(['sent' => false, 'failed' => true]);

it('never sends a result of an earlier message\'s call recorded beside a later step\'s own result', function (string $shape): void {
    wireAnyTurn('send', 'Hi.');
    $late = $shape === 'same tool'
        ? [new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1')]), new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'a'], 'first', 'c1')]),
            new AssistantMessage('', [new ToolCall('c2', 'echo', ['text' => 'b'], 'c2')]), new ToolResultMessage([new ToolResult('c2', 'echo', ['text' => 'b'], 'second', 'c2'), new ToolResult('c1', 'echo', ['text' => 'a'], 'late', 'c1')])]
        : [new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1')]), new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'a'], 'first', 'c1')]),
            new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'b'], 'c1')]), new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'b'], 'second', 'c1'), new ToolResult('c1', 'echo', ['text' => 'a'], 'late', 'c1')])];
    wireSession()->thread()->record($late);
    $code = wireRefusal(fn () => wireAnyTurn('send', 'And?'));
    $last = wireRequests()[array_key_last(wireRequests())];

    expect($code === 'duplicate_tool_call_id' || count(wireRequests()) === 2)->toBeTrue();
    if ($code === null) {
        expect(wireDuplicates($last))->toBe([])
            ->and(collect(wireOwnResults($last))->map(fn (array $pair): array => [json_decode($pair[0], true)['text'] ?? null, $pair[1]])->all())
            ->toBe([['a', ['first']], ['b', ['second']]]);
    }
})->with(['same tool', 'same id']);

it('refuses a later step\'s result that states an earlier same-id call\'s arguments, on every route, sending nothing', function (string $route, string $earlier): void {
    if ($earlier === 'model') {
        // The model's call ran in its own turn.
        G360::raw([['id' => 'c1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"a"}', 'call_id' => 'c1', 'name' => 'echo']]);
        wireAnyTurn($route === 'structured' ? 'send' : $route, 'Echo a.');
    } else {
        wireAnyTurn($route, 'Hi.');
        wireSession()->thread()->record([
            new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1')]),
            new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'a'], 'ok a', 'c1')]),
        ]);
    }
    $sent = count(Http::recorded());
    $ran = $this->ran;
    // A later step whose one call reuses the id, answered with the earlier call's arguments.
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'b'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'a'], 'ok a again', 'c1')]),
    ]);

    expect(wireRefusal(fn () => wireAnyTurn($route, 'And?')))->toBe('duplicate_tool_call_id')
        ->and(Http::recorded())->toHaveCount($sent)
        ->and($this->ran)->toBe($ran);
})->with(['send', 'streamSteps', 'stream', 'structured'])->with(['host', 'model']);

it('refuses an earlier step\'s result that contradicts its call when a later step reuses the id, sending nothing', function (string $route, array $result): void {
    wireAnyTurn($route, 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', $result[0], $result[1], 'stated', 'c1')]),
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'b'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'b'], 'ok b', 'c1')]),
    ]);

    expect(wireRefusal(fn () => wireAnyTurn($route, 'And?')))->toBe('duplicate_tool_call_id')
        ->and(Http::recorded())->toHaveCount(1)
        ->and($this->ran)->toBe([]);
})->with(['send', 'stream'])->with([
    'other arguments' => [['echo', ['text' => 'z']]],
    'another tool' => [['weather', []]],
]);

it('sends each step its own result where a later step reuses an id and every result agrees with its call', function (string $route, array $args): void {
    wireAnyTurn($route, 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'a'], 'ok a', 'c1')]),
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'b'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', $args, 'ok b', 'c1')]),
    ]);

    expect(wireRefusal(fn () => wireAnyTurn($route, 'And?')))->toBeNull();
    $last = wireRequests()[array_key_last(wireRequests())];
    expect(Http::recorded())->toHaveCount(2)
        ->and(wireDuplicates($last))->toBe([])
        ->and(collect(wireOwnResults($last))->map(fn (array $pair): array => [json_decode($pair[0], true)['text'] ?? null, $pair[1]])->all())
        ->toBe([['a', ['ok a']], ['b', ['ok b']]]);
})->with(['send', 'stream'])->with([
    'its own arguments' => [['text' => 'b']],
    'no arguments' => [[]],
]);

it('refuses a run\'s request once the model calls an id a history result answered under another tool\'s name, sending nothing more', function (string $route, array $result): void {
    wireAnyTurn($route, 'Hi.');
    // History: the id is answered once, by a result naming another tool.
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', $result[0], $result[1], 'stated', 'c1')]),
    ]);
    $before = count(Http::recorded());
    // The run's model then calls the same id: only then does it repeat.
    G360::raw([['id' => 'c1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"b"}', 'call_id' => 'c1', 'name' => 'echo']]);

    expect(wireRefusal(fn () => wireAnyTurn($route, 'And?')))->toBe('duplicate_tool_call_id')
        // The run's first request (the id once) is sent; the next, carrying both calls, is not.
        ->and(Http::recorded())->toHaveCount($before + 1)
        // The model's ungated call ran inside its own step, as core runs it,
        // before any request carrying it was built: nothing else ran.
        ->and($this->ran)->toBe(['echo:b']);
})->with(['send', 'stream'])->with([
    'another tool' => [['weather', []]],
    'other arguments' => [['echo', ['text' => 'z']]],
]);

it('records the call a refused resume ran, sends nothing, and never runs it again on a retry', function (string $route, string $retry): void {
    wireAnyTurn('send', 'Hi.');
    // History: the id is answered once, by a result naming another tool.
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'weather', [], 'stated', 'c1')]),
    ]);
    // The model calls the gated tool under the same id, and the run parks.
    G360::raw([['id' => 'c1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Oslo"}', 'call_id' => 'c1', 'name' => 'weather']]);
    $approvals = wireSession()->send('And?')->pendingApprovals();
    $sent = count(Http::recorded());
    $decision = [new ToolApprovalResponse($approvals[0]->approvalId, true)];
    $decide = fn () => $route === 'decide' ? wireSession()->decide($decision) : iterator_to_array(wireSession()->streamDecision($decision), false);

    // The resume runs the approved call (PHP keeps this order), then its
    // request is refused: nothing is sent, and the call's result is recorded.
    expect($approvals)->toHaveCount(1)
        ->and(wireRefusal($decide))->toBe('duplicate_tool_call_id')
        ->and(Http::recorded())->toHaveCount($sent)
        ->and($this->ran)->toBe(['weather:Oslo'])
        ->and(DB::table('harness_thread_messages')->where('type', 'tool_result')->get()
            ->filter(fn ($row): bool => str_contains((string) $row->payload, 'Sunny in Oslo'))->count())->toBe(1);

    // A retry never runs it again, and is refused as well.
    wireRefusal(match ($retry) {
        'decide again' => $decide,
        'send' => fn () => wireSession()->send(''),
        'stream' => fn () => iterator_to_array(wireSession()->stream(''), false),
        'resume twice' => function (): void {
            wireRefusal(fn () => wireSession()->send(''));
            wireSession()->send('');
        },
    });
    expect(Http::recorded())->toHaveCount($sent)
        ->and($this->ran)->toBe(['weather:Oslo'])
        ->and(DB::table('harness_thread_messages')->where('type', 'tool_result')->get()
            ->filter(fn ($row): bool => str_contains((string) $row->payload, 'Sunny in Oslo'))->count())->toBe(1);
})->with(['decide', 'streamDecision'])->with(['decide again', 'send', 'stream', 'resume twice']);

it('refuses a step whose same-id results carry no tool name and stand in the other order, never placing them by arguments', function (string $route): void {
    wireAnyTurn($route, 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('x', 'echo', ['text' => 'a'], 'x'), new ToolCall('x', 'weather', ['city' => 'Paris'], 'x')]),
        new ToolResultMessage([new ToolResult('x', '', ['city' => 'Paris'], 'WEATHER-OUT', 'x'), new ToolResult('x', '', ['text' => 'a'], 'ECHO-OUT', 'x')]),
    ]);

    expect(wireRefusal(fn () => wireAnyTurn($route, 'And?')))->toBe('duplicate_tool_call_id')
        ->and(Http::recorded())->toHaveCount(1)
        ->and($this->ran)->toBe([]);
})->with(['send', 'stream']);

it('replays a result of a same-id call with the tool name it was stored with, not one the readers chose', function (): void {
    $rows = [
        ['position' => 1, 'type' => 'user', 'run_id' => null, 'harness' => true, 'payload' => MessageMapper::toArray(new UserMessage('Go.'))],
        ['position' => 2, 'type' => 'assistant', 'run_id' => null, 'harness' => true, 'payload' => MessageMapper::toArray(
            new AssistantMessage('', [new ToolCall('x', 'echo', ['text' => 'a'], 'x'), new ToolCall('x', 'weather', ['city' => 'Paris'], 'x')]))],
        ['position' => 3, 'type' => 'tool_result', 'run_id' => null, 'harness' => true, 'payload' => MessageMapper::toArray(
            new ToolResultMessage([new ToolResult('x', '', [], 'R1', 'x'), new ToolResult('x', '', [], 'R2', 'x')]))],
    ];
    $results = Thread::requestView(json_decode((string) json_encode($rows), true))[2]->toolResults;

    expect(array_map(fn (ToolResult $result): array => [$result->toolName, $result->result], $results))->toBe([['', 'R1'], ['', 'R2']]);
});

it('sends each replayed item of a stored step with its own call by its arguments, after a direct store edit reverses them', function (): void {
    G360::raw([
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"one"}', 'call_id' => 'c1', 'name' => 'echo'],
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"two"}', 'call_id' => 'c1', 'name' => 'echo'],
    ]);
    G360::text('Done.');
    wireSession()->send('Echo both.');
    $row = DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->get()
        ->first(fn ($row): bool => (json_decode((string) $row->payload, true)['tool_calls'] ?? []) !== []);
    $payload = json_decode((string) $row->payload, true);
    $items = $payload['additional_content']['output_items'];
    $calls = array_values(array_filter($items, fn (array $item): bool => $item['type'] === 'function_call'));
    $payload['additional_content']['output_items'] = [...array_filter($items, fn (array $item): bool => $item['type'] !== 'function_call'), ...array_reverse($calls)];
    DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
    G360::text('Again.');
    wireSession()->send('And?');
    $last = wireRequests()[array_key_last(wireRequests())];

    expect(wireDuplicates($last))->toBe([])
        ->and(collect(wireOwnResults($last))->map(fn (array $pair): array => [json_decode($pair[0], true)['text'] ?? null, $pair[1]])->sort()->values()->all())
        ->toBe([['one', ['echoed one']], ['two', ['echoed two']]]);
});

it('stores a host step\'s provider items with their own arguments where two calls share an id and the items are in the other order', function (): void {
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('fc_x', 'echo', ['text' => 'a'], 'x'), new ToolCall('fc_x', 'weather', ['city' => 'Paris'], 'x')], ['output_items' => [
            ['id' => 'fc_x', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'x', 'name' => 'weather'],
            ['id' => 'fc_x', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"a"}', 'call_id' => 'x', 'name' => 'echo'],
        ]]),
    ]);
    $stored = json_decode((string) DB::table('harness_thread_messages')->where('type', 'assistant')->value('payload'), true);

    expect(array_map(fn (array $item): array => [$item['name'], json_decode($item['arguments'], true)], $stored['additional_content']['output_items']))
        ->toBe([['weather', ['city' => 'Paris']], ['echo', ['text' => 'a']]]);
});

it('sends each replayed host item with its own call where two calls share an id and the items are in the other order', function (): void {
    wireAnyTurn('send', 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('fc_x', 'echo', ['text' => 'a'], 'x'), new ToolCall('fc_x', 'weather', ['city' => 'Paris'], 'x')], ['output_items' => [
            ['id' => 'fc_x', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'x', 'name' => 'weather'],
            ['id' => 'fc_x', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"a"}', 'call_id' => 'x', 'name' => 'echo'],
        ]]),
        new ToolResultMessage([new ToolResult('fc_x', 'echo', ['text' => 'a'], 'ECHO-OUT', 'x'), new ToolResult('fc_x', 'weather', ['city' => 'Paris'], 'WEATHER-OUT', 'x')]),
    ]);
    wireAnyTurn('send', 'And?');
    $body = wireRequests()[array_key_last(wireRequests())]['body'];
    $outputs = [];
    foreach ($body['input'] as $item) {
        if (($item['type'] ?? null) === 'function_call_output') {
            $outputs[$item['call_id']] = $item['output'];
        }
    }
    $told = [];
    foreach ($body['input'] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $told[] = [$item['name'], json_decode($item['arguments'], true), $outputs[$item['call_id']] ?? null];
        }
    }
    sort($told);

    expect(wireDuplicates(wireRequests()[array_key_last(wireRequests())]))->toBe([])
        ->and($told)->toBe([['echo', ['text' => 'a'], 'ECHO-OUT'], ['weather', ['city' => 'Paris'], 'WEATHER-OUT']]);
});

it('sends a run\'s request where the model calls an id a history result answered as its own call', function (string $route): void {
    wireAnyTurn($route, 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'a'], 'stated', 'c1')]),
    ]);
    G360::raw([['id' => 'c1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"b"}', 'call_id' => 'c1', 'name' => 'echo']]);

    expect(wireRefusal(fn () => wireAnyTurn($route, 'And?')))->toBeNull();
    $last = wireRequests()[array_key_last(wireRequests())];
    expect(wireDuplicates($last))->toBe([])
        ->and(collect(wireOwnResults($last))->map(fn (array $pair): array => [json_decode($pair[0], true)['text'] ?? null, $pair[1]])->all())
        ->toBe([['a', ['stated']], ['b', ['echoed b']]]);
})->with(['send', 'stream']);

/**
 * Messages replaying a stored function_call item that holds no call, and the
 * result recorded for it; then a later step whose one call shares the
 * item's id (or only its call_id), answered with `$later`.
 *
 * @param  array<string, string>  $stated  the arguments the stored item's result states
 * @param  array<string, string>  $later  the arguments the later call's result states
 * @return list<Message>
 */
function wireStoredItemThenLaterCall(string $shares, array $stated, array $later): array
{
    [$itemId, $callId, $laterId] = $shares === 'its id' ? ['c1', 'c1', 'c1'] : ['fc_s', 'call_x', 'fc_2'];

    return [
        new UserMessage('Go.'),
        new AssistantMessage('', [], ['output_items' => [[
            'id' => $itemId, 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"a"}', 'call_id' => $callId, 'name' => 'echo',
        ]]]),
        new ToolResultMessage([new ToolResult($itemId, 'echo', $stated, 'ok a', $callId)]),
        new AssistantMessage('', [new ToolCall($laterId, 'echo', ['text' => 'b'], $callId)]),
        new ToolResultMessage([new ToolResult($laterId, 'echo', $later, 'ok b', $callId)]),
        new UserMessage('Again.'),
    ];
}

/** One model request a run sends by its step calls (text or stream), of exactly `$messages`. */
function wireStepCall(string $route, array $messages): void
{
    G360::text('Done.');
    $generation = Prism::text()->using('openai', 'gpt-4o')->withMessages($messages);
    $run = RunContext::root('wire-stored-'.$route, new RunBudget(3));
    $calls = new StepCalls;
    $route === 'text'
        ? $calls->text($generation, $run, function (): void {}, function (): void {})
        : iterator_to_array($calls->stream($generation, $run, function (): void {}, function (): void {}), false);
}

it('refuses a request whose result contradicts a replayed stored item holding no call, or the later call sharing its id, sending nothing', function (string $route, string $shares, array $stated, array $later): void {
    expect(wireRefusal(fn () => wireStepCall($route, wireStoredItemThenLaterCall($shares, $stated, $later))))->toBe('duplicate_tool_call_id')
        ->and(Http::recorded())->toHaveCount(0);
})->with(['text', 'stream'])->with(['its id', 'only its call_id'])->with([
    'the later result states the stored item\'s arguments' => [[], ['text' => 'a']],
    'the stored item\'s result states the later call\'s arguments' => [['text' => 'b'], []],
    'the stored item\'s result names another tool' => [['city' => 'Oslo'], []],
]);

it('sends a replayed stored item holding no call and a later call sharing its id when every result agrees, under ids of their own', function (string $route, string $shares): void {
    expect(wireRefusal(fn () => wireStepCall($route, wireStoredItemThenLaterCall($shares, ['text' => 'a'], ['text' => 'b']))))->toBeNull()
        ->and(Http::recorded())->toHaveCount(1)
        ->and(wireDuplicates(wireRequests()[0]))->toBe([]);
})->with(['text', 'stream'])->with(['its id', 'only its call_id']);

it('never sends a host row\'s stored item that holds no call, whatever its result states, so a later call sharing its id is sent alone', function (string $route): void {
    wireAnyTurn($route, 'Hi.');
    $messages = wireStoredItemThenLaterCall('its id', [], ['text' => 'a']);
    wireSession()->thread()->record(array_slice($messages, 1, 4));
    wireAnyTurn($route, 'And?');
    $last = wireRequests()[array_key_last(wireRequests())];

    expect(wireDuplicates($last))->toBe([])
        ->and(array_column($last['calls'], 'arguments'))->toBe(['{"text":"b"}']);
})->with(['send', 'stream']);

it('refuses a request that carries a prompt or a thread beside its messages when it would send an id twice, sending nothing', function (string $route, string $carries): void {
    $history = [
        new UserMessage('Go.'),
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'one'], 'c1'), new ToolCall('c1', 'echo', ['text' => 'two'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'one'], 'r1', 'c1'), new ToolResult('c1', 'echo', ['text' => 'two'], 'r2', 'c1')]),
    ];
    $thread = new class($history) implements ThreadContract
    {
        public function __construct(private readonly array $history) {}

        public function messages(): array
        {
            return $this->history;
        }
    };
    $generation = Prism::text()->using('openai', 'gpt-4o')->withThread($thread);
    if ($carries === 'a prompt') {
        $generation->withPrompt('And?');
    }
    G360::text('Done.');
    $run = RunContext::root('wire-'.$route, new RunBudget(3));
    $calls = new StepCalls;

    expect(wireRefusal(fn () => $route === 'text'
        ? $calls->text($generation, $run, function (): void {}, function (): void {})
        : iterator_to_array($calls->stream($generation, $run, function (): void {}, function (): void {}), false)))->toBe('duplicate_tool_call_id')
        ->and(Http::recorded())->toHaveCount(0);
})->with(['text', 'stream'])->with(['a prompt', 'only a thread']);

it('sends a request that carries a prompt or a thread beside its messages when its only want is a call id, as it was given', function (string $route, string $carries): void {
    $history = [
        new UserMessage('Go.'),
        new AssistantMessage('', [new ToolCall('h1', 'echo', ['text' => 'one'])]),
        new ToolResultMessage([new ToolResult('h1', 'echo', ['text' => 'one'], 'r1')]),
    ];
    $thread = new class($history) implements ThreadContract
    {
        public function __construct(private readonly array $history) {}

        public function messages(): array
        {
            return $this->history;
        }
    };
    $generation = Prism::text()->using('openai', 'gpt-4o')->withThread($thread);
    if ($carries === 'a prompt') {
        $generation->withPrompt('And?');
    }
    G360::text('Done.');
    $run = RunContext::root('wire-'.$route, new RunBudget(3));
    $calls = new StepCalls;

    expect(wireRefusal(fn () => $route === 'text'
        ? $calls->text($generation, $run, function (): void {}, function (): void {})
        : iterator_to_array($calls->stream($generation, $run, function (): void {}, function (): void {}), false)))->toBeNull()
        ->and(Http::recorded())->toHaveCount(1);
})->with(['text', 'stream'])->with(['a prompt', 'only a thread']);

it('never replays a host row\'s stored item stating other arguments than the row\'s call, so the call is sent with its own', function (): void {
    wireAnyTurn('send', 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('fc_h', 'echo', ['text' => 'a'], 'h')], ['output_items' => [
            ['id' => 'fc_h', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"b"}', 'call_id' => 'h', 'name' => 'echo'],
        ]]),
        new ToolResultMessage([new ToolResult('fc_h', 'echo', ['text' => 'a'], 'A-OUT', 'h')]),
    ]);

    expect(wireRefusal(fn () => wireAnyTurn('send', 'And?')))->toBeNull();
    $last = wireRequests()[array_key_last(wireRequests())];

    expect(wireOwnResults($last))->toBe([['{"text":"a"}', ['A-OUT']]]);
});

it('sends a replayed item\'s call id under its call\'s wire id where the call carries no result id', function (): void {
    wireAnyTurn('send', 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a']), new ToolCall('c1', 'echo', ['text' => 'b'])], ['output_items' => [
            ['id' => 'c1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"a"}', 'call_id' => 'c1', 'name' => 'echo'],
            ['id' => 'c1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"text":"b"}', 'call_id' => 'c1', 'name' => 'echo'],
        ]]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'a'], 'A-OUT'), new ToolResult('c1', 'echo', ['text' => 'b'], 'B-OUT')]),
    ]);
    wireAnyTurn('send', 'And?');
    $last = wireRequests()[array_key_last(wireRequests())];

    expect(wireDuplicates($last))->toBe([])
        ->and(array_map(fn (array $call): array => [$call['id'], $call['call_id'], $call['arguments']], $last['calls']))
        ->toBe([['c1', 'c1', '{"text":"a"}'], ['c1_1', 'c1_1', '{"text":"b"}']]);
});

it('names the stored row and the call id a refused request comes from, and sends nothing', function (string $route): void {
    wireAnyTurn('send', 'Hi.');
    wireSession()->thread()->record([
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1'), new ToolCall('c1', 'echo', ['text' => 'b'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'b'], 'r1', 'c1'), new ToolResult('c1', 'echo', ['text' => 'a'], 'r2', 'c1')]),
    ]);
    $position = (int) DB::table('harness_thread_messages')->where('type', 'tool_result')->max('position');
    $before = count(Http::recorded());
    $refused = null;
    try {
        G360::text('Done.');
        wireTurn($route, 'And?');
    } catch (DuplicateToolCallId $e) {
        $refused = $e;
    }

    expect($refused?->code())->toBe('duplicate_tool_call_id')
        ->and($refused?->rowPosition())->toBe($position)
        ->and($refused?->callId())->toBe('c1')
        ->and($refused?->getMessage())->toBe('A tool result in this request cannot be paired with exactly one call, so the request was not sent. (stored row '.$position.', call c1)')
        ->and(count(Http::recorded()))->toBe($before);
})->with(['send', 'stream']);

it('names no stored row for a refused request whose messages are not stored rows', function (): void {
    $refused = null;
    try {
        WireRequest::thread(new class implements ThreadContract
        {
            public function messages(): array
            {
                return [
                    new UserMessage('Go.'),
                    new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'a'], 'c1'), new ToolCall('c1', 'echo', ['text' => 'b'], 'c1')]),
                    new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'b'], 'r1', 'c1'), new ToolResult('c1', 'echo', ['text' => 'a'], 'r2', 'c1')]),
                ];
            }
        })->messages();
    } catch (DuplicateToolCallId $e) {
        $refused = $e;
    }

    expect($refused?->rowPosition())->toBeNull()
        ->and($refused?->getMessage())->toBe('A tool result in this request cannot be paired with exactly one call, so the request was not sent.');
});

it('sends a new turn under wire ids after a step refused for its arguments and then decided, the run keeping its own messages', function (string $route): void {
    $session = wireSession();
    $session->thread()->record([
        new UserMessage('Go.'),
        new AssistantMessage('', [new ToolCall('c1', 'echo', ['text' => 'one'], 'c1'), new ToolCall('c1', 'echo', ['text' => 'two'], 'c1')]),
        new ToolResultMessage([new ToolResult('c1', 'echo', ['text' => 'one'], 'r1', 'c1'), new ToolResult('c1', 'echo', ['text' => 'two'], 'r2', 'c1')]),
        new UserMessage('Weather?'),
        new AssistantMessage('', [new ToolCall('fc_w', 'weather', '{"city": ', 'call_w')], [], [new ToolApprovalRequest('apr_w', 'fc_w')]),
    ]);
    G360::text('Decided.');
    try {
        wireSession()->approve('apr_w');
    } catch (HasErrorCode) {
    }
    $before = count(Http::recorded());
    G360::text('Again.');

    expect(wireRefusal(fn () => wireTurn($route, 'And?')))->toBeNull()
        ->and(count(Http::recorded()))->toBe($before + 1)
        ->and($this->ran)->toBe([]);
    $last = wireRequests()[array_key_last(wireRequests())];
    $ids = array_column($last['calls'], 'id');
    // Each call under an id of its own; the run's rows keep the ids they hold.
    expect(wireDuplicates($last))->toBe([])
        ->and(array_slice($ids, 0, 2))->toBe(['c1', 'c1_1'])
        ->and(array_values(array_unique(wireStoredCallIds())))->toBe(['c1', 'fc_w']);
})->with(['send', 'stream']);
