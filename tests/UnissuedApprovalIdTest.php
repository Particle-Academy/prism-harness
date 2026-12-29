<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/FallbackFixtures.php';

// G-354. A decision is an answer to a question the run asked. An approval id
// the run never issued, or one already answered, is not an answer to anything:
// while a call was pending it closed that call as "No approval response
// provided", and while nothing was pending it started a model turn with no new
// user message, in which an ungated tool could run. Every decision path is
// driven here through the public session API, over Prism's real OpenAI handler
// on faked HTTP with stray requests refused.

beforeEach(function (): void {
    Http::preventStrayRequests();

    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather']);

    $this->ran = ['search' => 0, 'weather' => 0];
    $ran = &$this->ran;

    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('search')->for('Search.')->withStringParameter('query', 'Query')
            ->using(function (string $query) use (&$ran): string {
                $ran['search']++;

                return 'The tigers game is today at 3pm in detroit';
            }),
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran['weather']++;

                return 'The weather will be 75 and sunny';
            }),
    ]);

    $fixture = fn (string $name): string => (string) file_get_contents(__DIR__.'/Fixtures/openai/'.$name.'.json');
    // A streamed request gets a streamed reply: read as a stream, the other
    // form holds no text, and an empty reply is asked for once more.
    $reply = fn (Request $request) => ($request->data()['stream'] ?? false) === true
        ? Http::response(openaiStream('gpt-4o', 'Bring a coat.'), 200, ['Content-Type' => 'text/event-stream'])
        : Http::response($fixture('text-reply'));
    Http::fakeSequence()
        ->push($fixture('tool-calls'))
        ->push($fixture('after-tools'))
        ->pushResponse($reply)
        ->pushResponse($reply);
});

function g354Session(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return list<array{type: string, payload: mixed}> */
function g354Rows(): array
{
    $thread = Thread::query()->first();

    return $thread === null ? [] : $thread->storedMessages()->orderBy('position')->get(['type', 'payload'])
        ->map(fn ($row): array => ['type' => $row->type, 'payload' => $row->payload])->all();
}

/** @return array<string, string> */
function g354OutputsSent(int $request): array
{
    return collect(json_decode((string) Http::recorded()[$request][0]->body(), true)['input'])
        ->where('type', 'function_call_output')
        ->pluck('output', 'call_id')
        ->all();
}

/** @return list<callable(Session, string): mixed> */
function g354DecisionPaths(): array
{
    return [
        'approve' => fn (Session $session, string $id): mixed => $session->approve($id),
        'deny' => fn (Session $session, string $id): mixed => $session->deny($id, 'no'),
        'decide' => fn (Session $session, string $id): mixed => $session->decide([new ToolApprovalResponse($id, true)]),
        'streamDecision' => fn (Session $session, string $id): mixed => iterator_to_array($session->streamDecision([new ToolApprovalResponse($id, true)]), false),
    ];
}

it('refuses a made-up id while a call is pending, and the real one still works afterwards', function (string $path): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $pending = g354Session()->send('What time is the game, and do I need a coat?')->pendingApprovals()[0];
    $rows = g354Rows();

    expect(fn () => g354DecisionPaths()[$path](g354Session(), 'approval-never-issued'))
        ->toThrow(ApprovalNotPending::class, 'A decision named an approval no step of this conversation is waiting on, so no decision was recorded.');

    // Nothing sent, nothing written, nothing run.
    expect(Http::recorded())->toHaveCount(1)
        ->and(g354Rows())->toBe($rows)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0]);

    // The person's real decision is still the one that counts.
    $resumed = g354Session()->approve($pending);

    expect($this->ran)->toBe(['search' => 1, 'weather' => 1])
        ->and($resumed->awaitingApproval())->toBeFalse()
        ->and(g354OutputsSent(1)['call_huHZrdh8RFUy8a8Uqbb2qV1x'])->toBe('The weather will be 75 and sunny')
        ->and(array_values(g354OutputsSent(1)))->not->toContain('No approval response provided');
})->with(['approve', 'decide', 'streamDecision']);

it('runs nothing for a denial under a made-up id, and ends the question that was open', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $pending = g354Session()->send('What time is the game, and do I need a coat?')->pendingApprovals()[0];

    g354Session()->deny('approval-never-issued', 'no');

    $outcomes = array_merge(...array_values(array_map(static fn (array $row): array => $row['payload']['tool_results'] ?? [], g354Rows())));
    // The no is kept under the id it was given for.
    expect(substr_count((string) json_encode(g354Rows()), 'approval-never-issued'))->toBe(1)
        ->and(array_values(array_column(array_filter($outcomes, static fn (array $one): bool => $one['tool_name'] === 'weather'), 'result')))->toBe(['Not approved: the stored answer was not a clear yes.'])
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0]);

    // The question is closed: a yes that comes now starts no call. What ran
    // is read first, whatever the yes itself does.
    $try = static function (Closure $act): ?Throwable {
        try {
            $act();
        } catch (Throwable $error) {
            return $error;
        }

        return null;
    };
    $rows = g354Rows();
    $sent = count(Http::recorded());
    $error = $try(static fn (): mixed => g354Session()->approve($pending));

    expect($this->ran)->toBe(['search' => 1, 'weather' => 0]);

    // The yes is taken without effect and without an error: the no stands,
    // the yes is not stored, and no row that was there has changed. The turn
    // goes on with one request, whose reply is the only new row.
    $after = g354Rows();
    expect($error)->toBeNull()
        ->and($sent)->toBe(2)
        ->and(Http::recorded())->toHaveCount(3)
        ->and(array_slice($after, 0, count($rows)))->toBe($rows)
        ->and(array_column(array_slice($after, count($rows)), 'type'))->toBe(['assistant'])
        ->and(array_merge(...array_map(static fn (array $row): array => array_column($row['payload']['tool_approval_responses'] ?? [], 'approved', 'approval_id'), $after)))
        ->toBe(['approval-never-issued' => false]);

    // The model reads each call's stored outcome in it, once.
    $outputs = static fn (int $request): array => collect(json_decode((string) Http::recorded()[$request][0]->body(), true)['input'])
        ->where('type', 'function_call_output')->map(static fn (array $item): array => [$item['call_id'], $item['output']])->values()->all();
    $read = [
        ['call_AZkZynIOpPQwJ4fyZETY4eTP', 'The tigers game is today at 3pm in detroit'],
        ['call_huHZrdh8RFUy8a8Uqbb2qV1x', 'Not approved: the stored answer was not a clear yes.'],
    ];
    expect($outputs(2))->toBe($read);

    // Nor does the message after it start the call.
    $error = $try(static fn (): mixed => g354Session()->send('And tomorrow?'));

    expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and($error)->toBeNull()
        ->and(Http::recorded())->toHaveCount(4)
        ->and($outputs(3))->toBe($read);
});

it('refuses a made-up id alongside the real one, and records neither', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $pending = g354Session()->send('What time is the game, and do I need a coat?')->pendingApprovals()[0];
    $rows = g354Rows();

    expect(fn () => g354Session()->decide([
        new ToolApprovalResponse($pending->approvalId, true),
        new ToolApprovalResponse('approval-never-issued', true),
    ]))->toThrow(ApprovalNotPending::class);

    expect(Http::recorded())->toHaveCount(1)
        ->and(g354Rows())->toBe($rows)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0]);
});

it('refuses a made-up id while nothing is pending: no request, nothing written', function (string $path): void {
    // A finished turn with no gate: the model called both tools and replied.
    g354Session()->send('What time is the game, and do I need a coat?');
    $rows = g354Rows();
    $sent = count(Http::recorded());

    expect($sent)->toBe(2)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 1]);

    expect(fn () => g354DecisionPaths()[$path](g354Session(), 'approval-never-issued'))
        ->toThrow(ApprovalNotPending::class);

    expect(Http::recorded())->toHaveCount($sent)
        ->and(g354Rows())->toBe($rows)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 1]);
})->with(['approve', 'deny', 'decide', 'streamDecision']);

it('refuses a decision on a session that has never had a turn', function (string $path): void {
    expect(fn () => g354DecisionPaths()[$path](g354Session(), 'approval-never-issued'))
        ->toThrow(ApprovalNotPending::class);

    expect(Http::recorded())->toHaveCount(0)
        ->and(g354Rows())->toBe([])
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 0]);
})->with(['approve', 'deny', 'decide', 'streamDecision']);

it('keeps the real id working exactly as before', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $pending = g354Session()->send('What time is the game, and do I need a coat?')->pendingApprovals()[0];

    $resumed = g354Session()->approve($pending);

    expect($this->ran)->toBe(['search' => 1, 'weather' => 1])
        ->and($resumed->awaitingApproval())->toBeFalse()
        ->and(Http::recorded())->toHaveCount(2)
        // Round 15: plus the approved call's write-ahead started row.
        ->and(array_column(g354Rows(), 'type'))->toBe(['user', 'assistant', 'tool_result', 'tool_result', 'tool_result', 'tool_result', 'assistant']);
});

it('runs nothing for a repeat of an id that was already answered', function (string $path): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $pending = g354Session()->send('What time is the game, and do I need a coat?')->pendingApprovals()[0];
    g354Session()->approve($pending);
    $rows = g354Rows();
    // Every result and every answer stored, in order.
    $stored = static fn (): array => array_merge(...array_values(array_map(static fn (array $row): array => [
        ...$row['payload']['tool_results'] ?? [], ...$row['payload']['tool_approval_responses'] ?? [],
    ], g354Rows())));
    $before = $stored();

    expect(Http::recorded())->toHaveCount(2);

    if ($path === 'deny') {
        // The call ran, so a no comes too late for it.
        expect(fn () => g354DecisionPaths()[$path](g354Session(), $pending->approvalId))
            ->toThrow(ApprovalNotPending::class);
        expect(Http::recorded())->toHaveCount(2)
            ->and(g354Rows())->toBe($rows);
    } else {
        // The same yes again is taken as a resume.
        g354DecisionPaths()[$path](g354Session(), $pending->approvalId);
        expect(Http::recorded())->toHaveCount(3)
            ->and($stored())->toBe($before);
    }
    expect($this->ran)->toBe(['search' => 1, 'weather' => 1]);
})->with(['approve', 'deny', 'decide', 'streamDecision']);

it('lets the no stand when one batch has a no and a yes for one id', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $pending = g354Session()->send('What time is the game, and do I need a coat?')->pendingApprovals()[0];
    $answers = static fn (): array => array_column(array_merge(...array_values(array_map(static fn (array $row): array => $row['payload']['tool_approval_responses'] ?? [], g354Rows()))), 'approved');

    g354Session()->decide([
        new ToolApprovalResponse($pending->approvalId, false, 'no'),
        new ToolApprovalResponse($pending->approvalId, true),
    ]);

    expect($answers())->toBe([false])
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0]);

    // Nothing that follows runs the call.
    g354Session()->send('');
    try {
        g354Session()->approve($pending->approvalId);
    } catch (ApprovalNotPending) {
        // Refused aloud, or taken without effect: the no stands.
    }

    expect($this->ran)->toBe(['search' => 1, 'weather' => 0]);
});
