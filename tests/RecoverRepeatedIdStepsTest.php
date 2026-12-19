<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\StepMarkedUnreplayable;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

// A step stored before its calls' ids were checked can hold calls that share
// an id, and a provider can refuse every later request that replays it. A
// host recovers such a thread: each such step is marked unreplayable on its
// intact rows, it and the rows answering its calls are left out of every later
// request, an event reports each step, a pending approval of it closes as not
// run, and none of its calls runs, then or after.
//
// The rows in Fixtures/repeated-id-steps were written by the RELEASED
// prism-harness 0.26.11 (on prism 0.156.0) through Session::send().

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);

    $this->ran = [];
    $this->requests = [];
    $ran = &$this->ran;
    $requests = &$this->requests;

    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = $city;

                return "Sunny in {$city}";
            }),
    ]);

    Http::fake(function (Request $request) use (&$requests) {
        $requests[] = json_decode((string) $request->body(), true);
        if (str_contains($request->url(), 'anthropic')) {
            return Http::response(['id' => 'msg_n', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'content' => [['type' => 'text', 'text' => 'Done.']],
                'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        }

        return Http::response(['id' => 'resp_n', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'usage' => ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2],
            'output' => [['id' => 'msg_n', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]]]);
    });
});

/**
 * A fresh session whose thread holds the fixture's rows exactly as stored.
 *
 * @return array{session: Session, fixture: array<string, mixed>}
 */
function recoverSession(string $name): array
{
    $fixture = json_decode((string) file_get_contents(__DIR__.'/Fixtures/repeated-id-steps/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    $provider = str_starts_with((string) $fixture['transport'], 'anthropic') ? 'anthropic' : 'openai';
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'anthropic' ? 'claude-test' : 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.requires_approval', str_contains($name, 'gated-parked') ? ['weather'] : []);

    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    foreach ($fixture['rows'] as $index => $row) {
        $session->thread()->storedMessages()->create(['position' => $index + 1, 'type' => $row['type'], 'payload' => $row['payload']]);
    }

    // As another worker would: the thread is read back from the database.
    app()->forgetInstance(PrismHarness::class);

    return ['session' => app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat'), 'fixture' => $fixture];
}

/** Every tool call id, tool use id or tool result id a request body carries. */
function recoverWireCallIds(array $body): array
{
    $ids = [];
    foreach ($body['input'] ?? [] as $item) {
        if (in_array($item['type'] ?? null, ['function_call', 'function_call_output'], true)) {
            $ids[] = $item['type'].':'.$item['call_id'];
        }
    }
    foreach ($body['messages'] ?? [] as $message) {
        foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $block) {
            if (in_array($block['type'] ?? null, ['tool_use', 'tool_result'], true)) {
                $ids[] = $block['type'].':'.($block['id'] ?? $block['tool_use_id']);
            }
        }
    }

    return $ids;
}

/** Every text a request body sends from the conversation, in order (the mode's system prompt aside). */
function recoverWireTexts(array $body): array
{
    $texts = [];
    foreach ([...($body['input'] ?? []), ...($body['messages'] ?? [])] as $item) {
        foreach (is_array($item['content'] ?? null) ? $item['content'] : [['text' => $item['content'] ?? null]] as $part) {
            if (is_string($part['text'] ?? null) && ! in_array($item['role'] ?? null, ['system', 'developer'], true)) {
                $texts[] = ($item['role'] ?? '?').':'.$part['text'];
            }
        }
    }

    return $texts;
}

const RECOVERED_REASON = 'Tool call was not run because its step cannot be replayed: two of its calls shared an id';

dataset('stored repeated-id steps', [
    'an OpenAI step parked for approval' => ['v0.26.11-openai-gated-parked', ['call_1', 'call_1'], [2], ['user:Weather in Paris and Rome?', 'user:Again?']],
    'an OpenAI step whose calls ran' => ['v0.26.11-openai-ungated-finished', ['call_1', 'call_1'], [2, 3], ['user:Weather in Paris and Rome?', 'assistant:Done.', 'user:Again?']],
    'an Anthropic step parked for approval' => ['v0.26.11-anthropic-gated-parked', ['toolu_1', 'toolu_1'], [2], ['user:Weather in Paris and Rome?', 'user:Again?']],
]);

it('recovers a step the published harness stored with repeated ids, and the next send works', function (string $name, array $callIds, array $marked, array $texts): void {
    ['session' => $session] = recoverSession($name);
    Event::fake([StepMarkedUnreplayable::class]);

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread()))->toBe([
        ['thread_id' => $session->thread()->getKey(), 'session_key' => $session->key(), 'position' => 2, 'call_ids' => $callIds],
    ]);

    expect($session->send('Again?')->text())->toBe('Done.')
        ->and($this->ran)->toBe([])
        ->and(count($this->requests))->toBe(1)
        ->and(recoverWireCallIds($this->requests[0]))->toBe([])
        ->and(recoverWireTexts($this->requests[0]))->toBe($texts);

    Event::assertDispatchedTimes(StepMarkedUnreplayable::class, 1);
    Event::assertDispatched(StepMarkedUnreplayable::class, fn (StepMarkedUnreplayable $event): bool => $event->sessionKey === $session->key()
        && $event->position === 2 && $event->callIds === $callIds);
})->with('stored repeated-id steps');

it('marks the step and the rows answering its calls unreplayable, and keeps what they hold', function (string $name, array $callIds, array $marked): void {
    ['session' => $session, 'fixture' => $fixture] = recoverSession($name);

    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());

    $rows = DB::table('harness_thread_messages')->orderBy('position')->get();
    foreach ($fixture['rows'] as $index => $original) {
        $row = $rows[$index];
        $payload = json_decode((string) $row->payload, true);
        expect($row->type)->toBe($original['type']);
        if (in_array($index + 1, $marked, true)) {
            $marker = $payload['unreplayable'];
            unset($payload['unreplayable']);
            expect($payload)->toBe($original['payload'])
                ->and(array_keys($marker))->toBe(['reason', 'recovered_at'])
                ->and($marker['reason'])->toBe('repeated_call_id')
                ->and($marker['recovered_at'])->toMatch('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|\+00:00)\z/');
        } else {
            expect($payload)->toBe($original['payload']);
        }
    }
})->with('stored repeated-id steps');

it('closes each pending approval of a recovered step as not run, with a coded denial', function (string $name): void {
    ['session' => $session, 'fixture' => $fixture] = recoverSession($name);
    $requests = $fixture['rows'][1]['payload']['tool_approval_requests'];

    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());

    $rows = DB::table('harness_thread_messages')->orderBy('position')->get();
    expect($rows)->toHaveCount(count($fixture['rows']) + 1);
    $denial = json_decode((string) $rows[count($fixture['rows'])]->payload, true);

    expect($rows[count($fixture['rows'])]->type)->toBe('tool_result')
        ->and($denial['recovery_denial'])->toBe(['code' => 'recovered_unreplayable'])
        ->and($denial['unreplayable']['reason'])->toBe('repeated_call_id')
        ->and(array_map(fn (array $response): array => [$response['approval_id'], $response['approved'], $response['reason']], $denial['tool_approval_responses']))
        ->toBe(array_map(fn (array $request): array => [$request['approval_id'], false, RECOVERED_REASON], $requests))
        ->and(array_map(fn (array $result): array => [$result['tool_call_id'], $result['result']], $denial['tool_results']))
        ->toBe(array_map(fn (array $call): array => [$call['id'], RECOVERED_REASON], $fixture['rows'][1]['payload']['tool_calls']));
})->with(['v0.26.11-openai-gated-parked', 'v0.26.11-anthropic-gated-parked']);

it('runs no call of a recovered step when its approvals are answered afterwards', function (string $name, bool $approved): void {
    ['session' => $session, 'fixture' => $fixture] = recoverSession($name);
    $approvals = array_column($fixture['rows'][1]['payload']['tool_approval_requests'], 'approval_id');

    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());

    try {
        $session->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, $approved), $approvals));
    } catch (Throwable) {
        // Refused or answered: either way nothing may run.
    }

    expect($this->ran)->toBe([]);
    foreach ($this->requests as $body) {
        expect(recoverWireCallIds($body))->toBe([]);
    }
})->with(['v0.26.11-openai-gated-parked', 'v0.26.11-anthropic-gated-parked'])->with(['approved' => [true], 'denied' => [false]]);

it('lists what it would mark in a dry run, and writes and dispatches nothing', function (string $name, array $callIds): void {
    ['session' => $session] = recoverSession($name);
    Event::fake([StepMarkedUnreplayable::class]);
    $before = DB::table('harness_thread_messages')->orderBy('position')->get()->map(fn ($row): array => (array) $row)->all();

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread(), dryRun: true))->toBe([
        ['thread_id' => $session->thread()->getKey(), 'session_key' => $session->key(), 'position' => 2, 'call_ids' => $callIds],
    ])
        ->and(DB::table('harness_thread_messages')->orderBy('position')->get()->map(fn ($row): array => (array) $row)->all())->toBe($before);

    Event::assertNotDispatched(StepMarkedUnreplayable::class);
})->with('stored repeated-id steps');

it('marks nothing and dispatches nothing the second time', function (string $name): void {
    ['session' => $session] = recoverSession($name);
    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());
    Event::fake([StepMarkedUnreplayable::class]);
    $before = DB::table('harness_thread_messages')->orderBy('position')->get()->map(fn ($row): array => (array) $row)->all();

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread()))->toBe([])
        ->and(DB::table('harness_thread_messages')->orderBy('position')->get()->map(fn ($row): array => (array) $row)->all())->toBe($before);

    Event::assertNotDispatched(StepMarkedUnreplayable::class);
})->with(['v0.26.11-openai-gated-parked', 'v0.26.11-openai-ungated-finished']);

it('recovers a list of threads', function (): void {
    ['session' => $first] = recoverSession('v0.26.11-openai-gated-parked');
    $second = app(PrismHarness::class)->for(Participant::query()->create(['name' => 'Grace']))->session('chat');
    $fixture = json_decode((string) file_get_contents(__DIR__.'/Fixtures/repeated-id-steps/v0.26.11-openai-ungated-finished.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($fixture['rows'] as $index => $row) {
        $second->thread()->storedMessages()->create(['position' => $index + 1, 'type' => $row['type'], 'payload' => $row['payload']]);
    }

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps([$first->thread(), $second->thread()]))->toBe([
        ['thread_id' => $first->thread()->getKey(), 'session_key' => $first->key(), 'position' => 2, 'call_ids' => ['call_1', 'call_1']],
        ['thread_id' => $second->thread()->getKey(), 'session_key' => $second->key(), 'position' => 2, 'call_ids' => ['call_1', 'call_1']],
    ]);
});
