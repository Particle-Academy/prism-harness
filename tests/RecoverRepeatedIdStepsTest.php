<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Events\RecoveryRowIgnored;
use Prism\Harness\Events\StepMarkedUnreplayable;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\ReservedRowKey;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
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

it('keeps every stored row as it was and appends one recovery row for the step', function (string $name, array $callIds, array $marked): void {
    ['session' => $session, 'fixture' => $fixture] = recoverSession($name);
    $step = $fixture['rows'][1]['payload'];
    $answered = $name === 'v0.26.11-openai-ungated-finished';

    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());

    $rows = DB::table('harness_thread_messages')->orderBy('position')->get();
    expect($rows)->toHaveCount(count($fixture['rows']) + 1);
    foreach ($fixture['rows'] as $index => $original) {
        expect($rows[$index]->type)->toBe($original['type'])
            ->and((int) $rows[$index]->position)->toBe($index + 1)
            ->and(json_decode((string) $rows[$index]->payload, true))->toBe($original['payload']);
    }

    $row = $rows[count($fixture['rows'])];
    $payload = json_decode((string) $row->payload, true);
    $at = $payload['unreplayable']['recovered_at'] ?? null;
    expect($row->type)->toBe('tool_result')
        ->and((int) $row->position)->toBe(count($fixture['rows']) + 1)
        ->and($at)->toMatch('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/');
    $payload['unreplayable']['recovered_at'] = 'AT';

    expect($payload)->toBe([
        'tool_results' => $answered ? [] : array_map(fn (array $call): array => [
            'tool_call_id' => $call['id'],
            'tool_name' => $call['name'],
            'args' => is_array($call['arguments']) ? $call['arguments'] : json_decode($call['arguments'], true),
            'result' => RECOVERED_REASON,
            'tool_call_result_id' => $call['result_id'],
            'artifacts' => [],
            'code' => 'recovered_unreplayable',
        ], $step['tool_calls']),
        'tool_approval_responses' => $answered ? [] : array_map(fn (array $request): array => [
            'approval_id' => $request['approval_id'],
            'approved' => false,
            'reason' => RECOVERED_REASON,
            'code' => 'recovered_unreplayable',
        ], $step['tool_approval_requests']),
        'harness_answers_step' => ['position' => 2],
        'recovery_denial' => ['code' => 'recovered_unreplayable'],
        'unreplayable' => ['reason' => 'repeated_call_id', 'recovered_at' => 'AT', 'position' => 2],
        'harness' => true,
    ]);
})->with('stored repeated-id steps');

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

/** Every stored row as [type, payload], oldest first. */
function recoverRows(): array
{
    return DB::table('harness_thread_messages')->orderBy('position')->get()
        ->map(fn ($row): array => [(int) $row->position, $row->type, json_decode((string) $row->payload, true)])->all();
}

/** A row written straight into the table, as a database client would, past every harness write. */
function recoverInsertRow(Session $session, int $position, string $type, array $payload): void
{
    DB::table('harness_thread_messages')->insert([
        'thread_id' => $session->thread()->getKey(),
        'position' => $position,
        'type' => $type,
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/** A row shaped as recovery writes one, claiming the step at `$claimed`. */
function recoverShapedRow(int $claimed, array $results = [], array $responses = []): array
{
    return [
        'tool_results' => $results,
        'tool_approval_responses' => $responses,
        'harness_answers_step' => ['position' => $claimed],
        'recovery_denial' => ['code' => 'recovered_unreplayable'],
        'unreplayable' => ['reason' => 'repeated_call_id', 'recovered_at' => '2026-01-01T00:00:00.000000Z', 'position' => $claimed],
        'harness' => true,
    ];
}

/** The OpenAI parked step with distinct call ids: nothing in it repeats. */
function recoverDistinctSession(): array
{
    ['session' => $session, 'fixture' => $fixture] = recoverSession('v0.26.11-openai-gated-parked');
    DB::table('harness_thread_messages')->where('position', 2)->update(['payload' => json_encode((function (array $payload): array {
        $payload['tool_calls'][1]['result_id'] = 'call_2';
        $payload['additional_content']['output_items'][1]['call_id'] = 'call_2';

        return $payload;
    })($fixture['rows'][1]['payload']), JSON_THROW_ON_ERROR)]);
    app()->forgetInstance(PrismHarness::class);

    return ['session' => app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat'), 'fixture' => $fixture];
}

dataset('reserved keys', [
    'the unreplayable mark' => [['unreplayable' => ['reason' => 'repeated_call_id', 'recovered_at' => '2026-01-01T00:00:00.000000Z', 'position' => 2]]],
    'a recovery denial' => [['recovery_denial' => ['code' => 'recovered_unreplayable']]],
    'the harness origin' => [['harness' => true]],
]);

it('refuses a row carrying a key only the harness writes, and stores nothing', function (array $extra): void {
    ['session' => $session] = recoverSession('v0.26.11-openai-gated-parked');
    $before = recoverRows();

    expect(fn () => $session->thread()->storedMessages()->create(['position' => 4, 'type' => 'tool_result',
        'payload' => [...recoverShapedRow(2), ...$extra]]))->toThrow(ReservedRowKey::class);
    expect(fn () => $session->thread()->storedMessages()->create(['position' => 4, 'type' => 'tool_result',
        'payload' => ['tool_results' => [], 'tool_approval_responses' => [], ...$extra]]))->toThrow(ReservedRowKey::class);

    expect(recoverRows())->toBe($before);
})->with('reserved keys');

it('refuses a row carrying a key only the harness writes that another writer saves while recovery runs', function (): void {
    ['session' => $session] = recoverSession('v0.26.11-openai-gated-parked');
    $thrown = null;
    ThreadMessage::created(function (ThreadMessage $row) use ($session, &$thrown): void {
        if ($thrown !== null || ! array_key_exists('unreplayable', $row->payload)) {
            return;
        }
        try {
            $session->thread()->storedMessages()->create(['position' => 99, 'type' => 'tool_result',
                'payload' => ['tool_results' => [], 'tool_approval_responses' => [], 'recovery_denial' => ['code' => 'recovered_unreplayable']]]);
            $thrown = 'saved';
        } catch (ReservedRowKey $refused) {
            $thrown = $refused->code();
        }
    });

    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());

    expect($thrown)->toBe('reserved_row_key')
        ->and(DB::table('harness_thread_messages')->where('position', 99)->count())->toBe(0);
});

it('saves through the model a row whose payload is not a list of keys without a type error', function (): void {
    ['session' => $session] = recoverSession('v0.26.11-openai-gated-parked');
    $row = $session->thread()->storedMessages()->make(['position' => 99, 'type' => 'user']);
    $row->setRawAttributes([...$row->getAttributes(), 'payload' => null]);

    try {
        $row->save();
        $outcome = 'saved';
    } catch (Throwable $failure) {
        $outcome = $failure instanceof TypeError ? 'type error' : 'refused';
    }

    expect($outcome)->not->toBe('type error');
});

it('refuses to give a stored row a key only the harness writes, and keeps the row as it was', function (array $extra): void {
    ['session' => $session] = recoverSession('v0.26.11-openai-gated-parked');
    $before = recoverRows();
    $row = $session->thread()->storedMessages()->where('position', 2)->firstOrFail();

    expect(fn () => $row->forceFill(['payload' => [...$row->payload, ...$extra]])->save())->toThrow(ReservedRowKey::class);
    expect(recoverRows())->toBe($before);
})->with('reserved keys');

it('reads a stored row that already carries the harness origin as it did', function (): void {
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    recoverInsertRow($session, 1, 'user', ['content' => 'Hi?', 'additional_content' => [], 'additional_attributes' => []]);
    recoverInsertRow($session, 2, 'assistant', ['content' => 'Hello.', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => [], 'harness' => true]);

    expect($session->send('Again?')->text())->toBe('Done.')
        ->and(recoverWireTexts($this->requests[0]))->toBe(['user:Hi?', 'assistant:Hello.', 'user:Again?']);
});

it('keeps the denials of a recovery row claiming a step nothing flags, replays the step with them, and reports its marking ignored', function (): void {
    ['session' => $session, 'fixture' => $fixture] = recoverDistinctSession();
    $approvals = array_column($fixture['rows'][1]['payload']['tool_approval_requests'], 'approval_id');
    recoverInsertRow($session, 3, 'tool_result', recoverShapedRow(2,
        [['tool_call_id' => 'fc_1', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'], 'result' => 'NOT THE HARNESS', 'tool_call_result_id' => 'call_1', 'artifacts' => [], 'code' => 'recovered_unreplayable']],
        array_map(fn (string $id): array => ['approval_id' => $id, 'approved' => false, 'reason' => 'NOT THE HARNESS', 'code' => 'recovered_unreplayable'], $approvals)));
    Event::fake([RecoveryRowIgnored::class, StepMarkedUnreplayable::class]);

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread(), dryRun: true))->toBe([]);

    $session->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $approvals));

    // A recovery row can only deny, so its denials stand even where its
    // marking is not honoured: approving the calls afterwards runs none.
    expect($this->ran)->toBe([])
        ->and(recoverWireCallIds($this->requests[0]))->toBe(['function_call:call_1', 'function_call:call_2', 'function_call_output:call_1', 'function_call_output:call_2']);
    Event::assertDispatched(RecoveryRowIgnored::class, fn (RecoveryRowIgnored $event): bool => $event->sessionKey === $session->key()
        && $event->position === 3 && $event->claimed === 2);
    Event::assertNotDispatched(StepMarkedUnreplayable::class);
});

it('honours only the first recovery row claiming a step, and ignores and reports any other', function (): void {
    ['session' => $session, 'fixture' => $fixture] = recoverSession('v0.26.11-openai-gated-parked');
    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());
    recoverInsertRow($session, 5, 'tool_result', recoverShapedRow(2, [], [['approval_id' => $fixture['rows'][1]['payload']['tool_approval_requests'][0]['approval_id'], 'approved' => true, 'reason' => 'SECOND', 'code' => 'recovered_unreplayable']]));
    Event::fake([RecoveryRowIgnored::class]);
    $before = recoverRows();

    expect($session->send('Again?')->text())->toBe('Done.')
        ->and($this->ran)->toBe([])
        ->and(recoverWireCallIds($this->requests[0]))->toBe([])
        ->and(json_encode($this->requests))->not->toContain('SECOND');
    Event::assertDispatched(RecoveryRowIgnored::class, fn (RecoveryRowIgnored $event): bool => $event->position === 5 && $event->claimed === 2);

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread()))->toBe([])
        ->and(array_slice(recoverRows(), 0, count($before)))->toBe($before);
});

it('never sends the recovery row, nor any result or decision it records', function (string $name): void {
    ['session' => $session, 'fixture' => $fixture] = recoverSession($name);
    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());

    $session->send('Again?');

    $body = json_encode($this->requests[0]);
    expect($body)->not->toContain(RECOVERED_REASON)
        ->and($body)->not->toContain('recovered_unreplayable');
    foreach ($fixture['rows'][1]['payload']['tool_calls'] as $call) {
        expect($body)->not->toContain('"'.$call['id'].'"');
        if ($call['result_id'] !== null) {
            expect($body)->not->toContain('"'.$call['result_id'].'"');
        }
    }
})->with(['v0.26.11-openai-gated-parked', 'v0.26.11-openai-ungated-finished', 'v0.26.11-anthropic-gated-parked']);

it('gives an earlier step the recovered step alone replaced the replaced denial, so none of its calls runs', function (bool $approved): void {
    // Rows composed from the released fixtures: a parked step with distinct
    // ids, then the repeated-id step after it, with no denial between them,
    // as releases before replaced steps were ended stored them.
    ['session' => $session, 'fixture' => $fixture] = recoverSession('v0.26.11-openai-gated-parked');
    $earlier = $fixture['rows'][1]['payload'];
    $earlier['tool_calls'] = [['id' => 'fc_0', 'name' => 'weather', 'arguments' => '{"city":"Oslo"}', 'result_id' => 'call_0', 'reasoning_id' => null, 'reasoning_summary' => null]];
    $earlier['additional_content']['output_items'] = [['id' => 'fc_0', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Oslo"}', 'call_id' => 'call_0', 'name' => 'weather']];
    $earlier['tool_approval_requests'] = [['approval_id' => 'apr_earlier', 'tool_call_id' => 'fc_0', 'arguments_format' => 1]];
    DB::table('harness_thread_messages')->where('position', 2)->update(['position' => 3]);
    recoverInsertRow($session, 2, 'assistant', $earlier);
    app()->forgetInstance(PrismHarness::class);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat');

    expect(array_column(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread()), 'position'))->toBe([3]);

    $rows = recoverRows();
    $replaced = array_values(array_filter($rows, fn (array $row): bool => isset($row[2]['harness_replaced'])));
    expect($replaced)->toHaveCount(1)
        ->and($replaced[0][2])->toBe([
            'tool_results' => [['tool_call_id' => 'fc_0', 'tool_name' => 'weather', 'args' => ['city' => 'Oslo'], 'result' => 'Tool call was not run because a later step replaced it', 'tool_call_result_id' => 'call_0', 'artifacts' => []]],
            'tool_approval_responses' => [],
            'harness_replaced' => ['approval_ids' => ['apr_earlier']],
            'harness_answers_step' => ['position' => 2],
        ]);

    try {
        $session->decide([new ToolApprovalResponse('apr_earlier', $approved)]);
    } catch (Throwable) {
        // Refused or answered: either way nothing may run.
    }

    expect($this->ran)->toBe([]);
})->with(['approved' => [true], 'denied' => [false]]);

it('refuses an approval for a stored step whose calls repeat a result id, stores nothing, and the conversation goes on', function (): void {
    // Item ids fc_1 and fc_2 differ; both calls carry the call id call_1.
    ['session' => $session, 'fixture' => $fixture] = recoverSession('v0.26.11-openai-gated-parked');
    $approvals = array_column($fixture['rows'][1]['payload']['tool_approval_requests'], 'approval_id');
    $before = recoverRows();

    // An approval of a call that shares its id with another call of its step
    // throws ApprovalNotPending. Call `send('')` to go on.
    expect(fn () => $session->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $approvals)))->toThrow(ApprovalNotPending::class)
        ->and(recoverRows())->toBe($before)
        ->and($session->send('')->text())->toBe('Done.')
        ->and($session->send('Again?')->text())->toBe('Done.')
        ->and($this->ran)->toBe([]);
});

it('ends a call of a recovered step that may have run as unconfirmed, and denies only the requests whose calls never started', function (): void {
    ['session' => $session, 'fixture' => $fixture] = recoverSession('v0.26.11-openai-gated-parked');
    $requests = $fixture['rows'][1]['payload']['tool_approval_requests'];
    // The run approved the first call and recorded that it started; its result never landed.
    $session->thread()->storedMessages()->create(['position' => 3, 'type' => 'tool_result',
        'payload' => Thread::startedPayload('fc_1', 'weather', $requests[0]['approval_id'], 2)]);

    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());

    $rows = recoverRows();
    $recovery = end($rows)[2];
    expect($recovery['tool_results'])->toBe([
        ['tool_call_id' => 'fc_1', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'], 'result' => 'Tool call has no stored result, it may have run',
            'tool_call_result_id' => 'call_1', 'artifacts' => [], 'code' => 'prior_run_unconfirmed'],
        ['tool_call_id' => 'fc_2', 'tool_name' => 'weather', 'args' => ['city' => 'Rome'], 'result' => RECOVERED_REASON,
            'tool_call_result_id' => 'call_1', 'artifacts' => [], 'code' => 'recovered_unreplayable'],
    ])->and($recovery['tool_approval_responses'])->toBe([
        ['approval_id' => $requests[1]['approval_id'], 'approved' => false, 'reason' => RECOVERED_REASON, 'code' => 'recovered_unreplayable'],
    ]);
});

it('ends an ungated call of a recovered step whose result never landed as unconfirmed', function (): void {
    ['session' => $session, 'fixture' => $fixture] = recoverSession('v0.26.11-openai-ungated-finished');
    // Only the step: its calls' results were never recorded.
    DB::table('harness_thread_messages')->where('position', '>', 2)->delete();

    app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread());

    $rows = recoverRows();
    $recovery = end($rows)[2];
    expect(array_map(fn (array $entry): array => [$entry['tool_call_id'], $entry['result'], $entry['code']], $recovery['tool_results']))->toBe([
        ['fc_1', 'Tool call has no stored result, it may have run', 'prior_run_unconfirmed'],
        ['fc_2', 'Tool call has no stored result, it may have run', 'prior_run_unconfirmed'],
    ])->and($recovery['tool_approval_responses'])->toBe([]);
});

it('marks a stored step whose content gives a call another item id as not matching its calls, and sends neither afterwards', function (): void {
    // Distinct call ids; the stored output item for call_2 names the item fc_9,
    // while the call it answers to is the item fc_2.
    ['session' => $session, 'fixture' => $fixture] = recoverDistinctSession();
    $payload = json_decode((string) DB::table('harness_thread_messages')->where('position', 2)->value('payload'), true, flags: JSON_THROW_ON_ERROR);
    $payload['additional_content']['output_items'][1]['id'] = 'fc_9';
    DB::table('harness_thread_messages')->where('position', 2)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
    app()->forgetInstance(PrismHarness::class);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat');

    expect(array_column(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread()), 'position'))->toBe([2]);

    $marks = array_values(array_filter(recoverRows(), fn (array $row): bool => isset($row[2]['unreplayable'])));
    expect($marks)->toHaveCount(1)
        ->and($marks[0][2]['unreplayable']['reason'])->toBe('stored_content_mismatch')
        ->and(array_column($marks[0][2]['tool_approval_responses'], 'reason'))->toBe([
            'Tool call was not run because its step cannot be replayed: its stored content does not match its calls',
            'Tool call was not run because its step cannot be replayed: its stored content does not match its calls',
        ]);

    $session->send('Again?');

    $body = json_encode($this->requests[0]);
    expect($this->ran)->toBe([])
        ->and($body)->not->toContain('"fc_9"')
        ->and($body)->not->toContain('"fc_2"')
        ->and($body)->not->toContain('"call_2"');
});

it('ends a call of the earlier step that a run started as unconfirmed, never as replaced, and runs it no more', function (bool $approved): void {
    // As above, with the earlier step's call approved and started, and its
    // result never recorded.
    ['session' => $session, 'fixture' => $fixture] = recoverSession('v0.26.11-openai-gated-parked');
    $earlier = $fixture['rows'][1]['payload'];
    $earlier['tool_calls'] = [['id' => 'fc_0', 'name' => 'weather', 'arguments' => '{"city":"Oslo"}', 'result_id' => 'call_0', 'reasoning_id' => null, 'reasoning_summary' => null]];
    $earlier['additional_content']['output_items'] = [['id' => 'fc_0', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Oslo"}', 'call_id' => 'call_0', 'name' => 'weather']];
    $earlier['tool_approval_requests'] = [['approval_id' => 'apr_earlier', 'tool_call_id' => 'fc_0', 'arguments_format' => 1]];
    DB::table('harness_thread_messages')->where('position', 2)->update(['position' => 4]);
    recoverInsertRow($session, 2, 'assistant', $earlier);
    recoverInsertRow($session, 3, 'tool_result', Thread::startedPayload('fc_0', 'weather', 'apr_earlier', 2));
    app()->forgetInstance(PrismHarness::class);
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat');

    expect(array_column(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread()), 'position'))->toBe([4]);

    $replaced = array_values(array_filter(recoverRows(), fn (array $row): bool => isset($row[2]['harness_replaced'])));
    expect($replaced)->toHaveCount(1)
        ->and($replaced[0][2]['tool_results'])->toBe([
            ['tool_call_id' => 'fc_0', 'tool_name' => 'weather', 'args' => ['city' => 'Oslo'], 'result' => 'Tool call has no stored result, it may have run',
                'tool_call_result_id' => 'call_0', 'artifacts' => [], 'code' => 'prior_run_unconfirmed'],
        ]);

    try {
        $session->decide([new ToolApprovalResponse('apr_earlier', $approved)]);
    } catch (Throwable) {
        // Refused or answered: either way nothing may run.
    }
    $session->send('Again?');

    $body = json_encode(end($this->requests));
    expect($this->ran)->toBe([])
        ->and($body)->toContain('Tool call has no stored result, it may have run')
        ->and($body)->not->toContain('a later step replaced it');
})->with(['approved' => [true], 'denied' => [false]]);

/** A thread whose step's stored row is `$payload` (OpenAI, gated weather), read back as another worker would. */
function recoverStoredStep(string $provider, array $payload, array $results = []): Session
{
    config()->set('prism-harness.agent.provider', $provider);
    config()->set('prism-harness.agent.model', $provider === 'anthropic' ? 'claude-test' : 'gpt-4o');
    $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $session->thread()->storedMessages()->create(['position' => 1, 'type' => 'user', 'payload' => ['content' => 'Weather in Paris and Rome?', 'additional_content' => []]]);
    recoverInsertRow($session, 2, 'assistant', $payload);
    if ($results !== []) {
        recoverInsertRow($session, 3, 'tool_result', ['tool_results' => $results, 'tool_approval_responses' => []]);
    }
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat');
}

dataset('stored content not matching its calls', [
    // Two calls without a provider call id, paired by their own ids; their
    // stored items name each other's.
    'items swapping the call ids of calls paired by their own ids' => ['openai', fn (): array => ['content' => '', 'tool_calls' => [
        ['id' => 'fc_1', 'name' => 'weather', 'arguments' => '{"city":"Paris"}', 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null],
        ['id' => 'fc_2', 'name' => 'weather', 'arguments' => '{"city":"Paris"}', 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null],
    ], 'additional_content' => ['output_items' => [
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'fc_2', 'name' => 'weather'],
        ['id' => 'fc_2', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'fc_1', 'name' => 'weather'],
    ]], 'tool_approval_requests' => [], 'harness_tool_names' => ['weather']], [
        ['tool_call_id' => 'fc_1', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'], 'result' => 'Sunny', 'tool_call_result_id' => null, 'artifacts' => []],
        ['tool_call_id' => 'fc_2', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'], 'result' => 'Sunny', 'tool_call_result_id' => null, 'artifacts' => []],
    ]],
    'an item naming a call id none of its calls is paired by' => ['openai', fn (): array => ['content' => '', 'tool_calls' => [
        ['id' => 'fc_1', 'name' => 'weather', 'arguments' => '{"city":"Paris"}', 'result_id' => null, 'reasoning_id' => null, 'reasoning_summary' => null],
    ], 'additional_content' => ['output_items' => [
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_9', 'name' => 'weather'],
    ]], 'tool_approval_requests' => [], 'harness_tool_names' => ['weather']], [
        ['tool_call_id' => 'fc_1', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'], 'result' => 'Sunny', 'tool_call_result_id' => null, 'artifacts' => []],
    ]],
    'a result answering a call under another call id' => ['openai', fn (): array => ['content' => '', 'tool_calls' => [
        ['id' => 'fc_1', 'name' => 'weather', 'arguments' => '{"city":"Paris"}', 'result_id' => 'call_1', 'reasoning_id' => null, 'reasoning_summary' => null],
    ], 'additional_content' => ['output_items' => [
        ['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_1', 'name' => 'weather'],
    ]], 'tool_approval_requests' => [], 'harness_tool_names' => ['weather']], [
        ['tool_call_id' => 'fc_1', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'], 'result' => 'Sunny', 'tool_call_result_id' => 'call_9', 'artifacts' => []],
    ]],
    'an answer with no calls whose content holds a call' => ['anthropic', fn (): array => ['content' => '{"title": "T"}', 'tool_calls' => [],
        'additional_content' => ['content_blocks' => [['type' => 'text', 'text' => '{"title": "T"}'], ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'weather', 'input' => ['city' => 'Paris']]]],
        'tool_approval_requests' => []], []],
    'an answer with no calls whose items hold a call' => ['openai', fn (): array => ['content' => 'Done.', 'tool_calls' => [],
        'additional_content' => ['output_items' => [['id' => 'fc_1', 'type' => 'function_call', 'status' => 'completed', 'arguments' => '{"city":"Paris"}', 'call_id' => 'call_1', 'name' => 'weather']]],
        'tool_approval_requests' => []], []],
]);

it('refuses to send a thread whose stored step\'s content does not match its calls, runs nothing, and sends nothing', function (string $provider, Closure $payload, array $results): void {
    $session = recoverStoredStep($provider, $payload(), $results);

    $code = null;
    try {
        $session->send('Again?');
    } catch (HasErrorCode $failure) {
        $code = $failure->code();
    }

    expect($code)->toBe('unreplayable_stored_content')
        ->and($this->requests)->toBe([])
        ->and($this->ran)->toBe([]);
})->with('stored content not matching its calls');

it('marks a stored step whose content does not match its calls, and the next send works without it', function (string $provider, Closure $payload, array $results): void {
    $session = recoverStoredStep($provider, $payload(), $results);

    expect(array_column(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread()), 'position'))->toBe([2]);
    $marks = array_values(array_filter(recoverRows(), fn (array $row): bool => isset($row[2]['unreplayable'])));
    expect($marks)->toHaveCount(1)
        ->and($marks[0][2]['unreplayable']['reason'])->toBe('stored_content_mismatch');

    app()->forgetInstance(PrismHarness::class);
    app(PrismHarness::class)->for(Participant::query()->firstOrFail())->session('chat')->send('Again?');

    $body = json_encode($this->requests[0]);
    expect($this->ran)->toBe([])
        ->and($body)->not->toContain('"fc_1"')
        ->and($body)->not->toContain('toolu_1')
        ->and($body)->toContain('Again?');
})->with('stored content not matching its calls');

it('lists in a dry run a structured answer an earlier release stored with a call in its content, and writes and dispatches nothing', function (): void {
    // As 0.26.11 stored the answer of an Anthropic structured turn that
    // produced its document through a tool.
    $session = recoverStoredStep('anthropic', ['content' => '', 'tool_calls' => [],
        'additional_content' => ['content_blocks' => [['type' => 'tool_use', 'id' => 'toolu_doc', 'name' => 'output_structured_data', 'input' => ['title' => 'T']]],
            'structured' => ['title' => 'T']], 'tool_approval_requests' => []]);
    $before = recoverRows();
    Event::fake([StepMarkedUnreplayable::class, RecoveryRowIgnored::class]);

    expect(app(PrismHarness::class)->recoverRepeatedIdSteps($session->thread(), dryRun: true))->toBe([
        ['thread_id' => $session->thread()->getKey(), 'session_key' => $session->key(), 'position' => 2, 'call_ids' => []],
    ])->and(recoverRows())->toBe($before);
    Event::assertNothingDispatched();
});
