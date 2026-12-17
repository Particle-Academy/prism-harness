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
use Prism\Harness\Flow\PrismLlmClient;
use Prism\Harness\Models\Thread;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Support\MessageMapper;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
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
