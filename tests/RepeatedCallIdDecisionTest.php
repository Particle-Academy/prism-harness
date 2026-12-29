<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\UnresolvedToolResult;
use Prism\Harness\Models\Thread;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\InRunRecording;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;
use Tests\Support\ReleasedSteps;

// Each tool call is decided by its own approval. A decision reaches a call
// through the call id its request names, and a provider can give two calls in
// one step the same id. An approval of a call that shares its id with another
// call of its step therefore throws ApprovalNotPending, and no gated call of the
// step runs; `send('')` goes on. A step with distinct ids is decided call by
// call, unchanged.

const SHARED_CALL_ID_REASON = 'Tool call was not run because another call in this step has the same id';

beforeEach(function (): void {
    Http::preventStrayRequests();

    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);

    $this->ran = [];
    $ran = &$this->ran;

    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = $city;

                return "Sunny in {$city}";
            }),
    ]);
});

/**
 * One Responses step with two weather calls, then a text reply for every later
 * request.
 */
function sharedCallIdFake(string $firstId, string $secondId): void
{
    $call = function (string $id, string $city): array {
        $sent = ReleasedSteps::sent($id);

        return ['id' => $sent, 'type' => 'function_call', 'status' => 'completed',
            'arguments' => json_encode(['city' => $city]), 'call_id' => $sent, 'name' => 'weather'];
    };
    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];

    Http::fakeSequence()
        ->push(['id' => 'resp_shared_id', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [$call($firstId, 'Paris'), $call($secondId, 'Rome')], 'usage' => $usage])
        ->whenEmpty(Http::response(['id' => 'resp_shared_id_final', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'msg_shared_id', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]], 'usage' => $usage]));
}

/**
 * The parked step as a release that kept repeated ids stored it.
 *
 * @return list<ToolApprovalRequest>
 */
function repeatedDecisionReleased(): array
{
    sharedCallIdSession()->send('Weather in Paris and Rome?');
    ReleasedSteps::stored();

    return ReleasedSteps::pending(sharedCallIdSession());
}

function sharedCallIdSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/**
 * @param  list<ToolApprovalRequest>  $pending
 * @param  list<bool>  $decisions
 * @return list<ToolApprovalResponse>
 */
function sharedCallIdDecisions(array $pending, array $decisions): array
{
    return array_map(
        fn (ToolApprovalRequest $request, bool $approved): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, $approved),
        $pending,
        $decisions,
    );
}

/** @return array<string, callable(Session, list<ToolApprovalResponse>): mixed> */
function sharedCallIdPaths(): array
{
    return [
        'decide' => fn (Session $session, array $decisions): mixed => ReleasedSteps::turn(fn (): mixed => $session->decide($decisions)),
        'streamDecision' => fn (Session $session, array $decisions): mixed => iterator_to_array($session->streamDecision($decisions), false),
    ];
}

dataset('shared call id decisions', [
    'deny the first, approve the second' => [[false, true]],
    'approve the first, deny the second' => [[true, false]],
    'approve both' => [[true, true]],
]);

it('runs no call of a step whose two calls share one id, refuses an approval of it, and answers the next message', function (string $path, array $decisions): void {
    sharedCallIdFake('weather', 'weather');

    $pending = repeatedDecisionReleased();

    expect($pending)->toHaveCount(2)
        ->and($pending[0]->toolCallId)->toBe($pending[1]->toolCallId);

    expect(fn () => sharedCallIdPaths()[$path](sharedCallIdSession(), sharedCallIdDecisions($pending, $decisions)))->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe([]);

    expect(sharedCallIdSession()->send('Again?')->text())->toBe('Done.')
        ->and($this->ran)->toBe([]);
})->with(['decide', 'streamDecision'])->with('shared call id decisions');

it('runs no call of a repeated-id step when one of its approvals is given alone', function (bool $first): void {
    sharedCallIdFake('weather', 'weather');

    $pending = repeatedDecisionReleased();

    expect(fn () => sharedCallIdSession()->approve($pending[$first ? 0 : 1]))->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe([]);

    expect(sharedCallIdSession()->send('Again?')->text())->toBe('Done.')
        ->and($this->ran)->toBe([]);
})->with(['the first' => [true], 'the second' => [false]]);

it('stores no decision for a refused approval of a repeated-id step, and each call\'s result says why it did not run', function (): void {
    sharedCallIdFake('weather', 'weather');

    $pending = repeatedDecisionReleased();

    expect(fn () => sharedCallIdSession()->decide(sharedCallIdDecisions($pending, [true, true])))->toThrow(ApprovalNotPending::class);
    expect(sharedCallIdSession()->send('')->text())->toBe('Done.');

    $decisions = [];
    $results = [];
    foreach (sharedCallIdSession()->thread()->storedMessages()->get() as $stored) {
        foreach ($stored->payload['tool_approval_responses'] ?? [] as $response) {
            $decisions[] = $response;
        }
        foreach ($stored->payload['tool_results'] ?? [] as $result) {
            $results[] = $result['result'] ?? null;
        }
    }

    expect($decisions)->toBe([])
        ->and($results)->toBe([SHARED_CALL_ID_REASON, SHARED_CALL_ID_REASON])
        ->and($this->ran)->toBe([]);
});

it('still decides each call by its own approval when the ids are distinct', function (string $path, array $decisions): void {
    sharedCallIdFake('call_paris', 'call_rome');

    $pending = repeatedDecisionReleased();

    ReleasedSteps::turn(fn (): mixed => sharedCallIdPaths()[$path](sharedCallIdSession(), sharedCallIdDecisions($pending, $decisions)));

    $expected = array_values(array_filter(['Paris', 'Rome'], fn (string $city, int $i): bool => $decisions[$i], ARRAY_FILTER_USE_BOTH));

    expect($this->ran)->toBe($expected);
    foreach ($pending as $i => $request) {
        expect(sharedCallIdSession()->approvalStatus($request->approvalId))->toBe($decisions[$i] ? 'approved' : 'denied');
    }
})->with(['decide', 'streamDecision'])->with('shared call id decisions');

it('refuses such a step when it is received: nothing is stored, no gated call runs, and the next send works', function (): void {
    $code = ReleasedSteps::asGiven(fn (): ?string => ReleasedSteps::failure(function (): void {
        sharedCallIdFake('weather', 'weather');
        sharedCallIdSession()->send('Weather in Paris and Rome?');
    }));

    expect($code)->toBe('duplicate_tool_call_id')
        ->and(sharedCallIdSession()->thread()->storedMessages()->count())->toBe(0)
        ->and($this->ran)->toBe([]);

    expect(sharedCallIdSession()->send('Again?')->text())->toBe('Done.')
        ->and(sharedCallIdSession()->thread()->storedMessages()->pluck('type')->all())->toBe(['user', 'assistant']);
});

// A row the application stores between an approval and its run, or after the
// run, never makes an approved call run again, over any number of resumes on
// any path. A reply or a message of the application ends the calls that have
// not started, and a system row ends nothing. A result that names no call of
// the conversation is refused, and nothing of it is stored.
it('never runs an approved call twice when a row is written between its decision, its run and later resumes', function (string $insert, string $when): void {
    sharedCallIdFake('call_paris', 'call_rome');
    $pending = sharedCallIdSession()->send('Weather in Paris and Rome?')->pendingApprovals();
    expect($pending)->toHaveCount(2);
    $approve = sharedCallIdDecisions($pending, [true, true]);
    if ($when === 'after the run') {
        sharedCallIdSession()->decide($approve);
        expect($this->ran)->toBe(['Paris', 'Rome']);
    } else {
        sharedCallIdSession()->thread()->recordDecisions(new ToolResultMessage([], $approve));
        expect($this->ran)->toBe([]);
    }

    $rows = sharedCallIdSession()->thread()->storedMessages()->count();
    $record = fn () => sharedCallIdSession()->thread()->record([match ($insert) {
        'an assistant row' => new AssistantMessage('An answer written after the park.'),
        'a user row' => new UserMessage('A message written after the park.'),
        'a system row' => new SystemMessage('A system row written after the park.'),
        'a tool row' => new ToolResultMessage([new ToolResult('other', 'weather', ['city' => 'Oslo'], 'Cold')]),
    }]);
    if ($insert === 'a tool row') {
        expect($record)->toThrow(UnresolvedToolResult::class)
            ->and(sharedCallIdSession()->thread()->storedMessages()->count())->toBe($rows);
    } else {
        $record();
    }

    for ($i = 0; $i < 2; $i++) {
        sharedCallIdSession()->send('');
        iterator_to_array(sharedCallIdSession()->streamSteps(''), false);
        try {
            sharedCallIdSession()->decide($approve);
        } catch (ApprovalNotPending) {
            // Nothing waits for it: answered, or the conversation went on.
        }
    }

    $runs = $when === 'after the run' || in_array($insert, ['a system row', 'a tool row'], true);
    expect($this->ran)->toBe($runs ? ['Paris', 'Rome'] : []);
})->with(['an assistant row', 'a user row', 'a system row', 'a tool row'])->with(['between the decision and its resume', 'after the run']);

const SHARED_CALL_ID_REPLACED = 'Tool call was not run because a later step replaced it';

/** Store a row past every check. */
function sharedCallIdRow(string $type, array $payload, bool $byHarness = false): void
{
    $thread = sharedCallIdSession()->thread();
    $row = $thread->storedMessages()->make(['position' => (int) $thread->storedMessages()->max('position') + 1, 'type' => $type, 'run_id' => null, 'payload' => $payload]);
    $row->forceFill(['harness_written' => $byHarness])->save();
}

/** @return array{tool_call_id: string, tool_name: string, args: array{city: string}, result: string, tool_call_result_id: string, artifacts: array{}} */
function sharedCallIdEntry(string $id, string $city, string $result): array
{
    return ['tool_call_id' => $id, 'tool_name' => 'weather', 'args' => ['city' => $city], 'result' => $result, 'tool_call_result_id' => $id, 'artifacts' => []];
}

/** @return list<array{0: string, 1: string}> every stored result, oldest first: the city of its arguments, and its text */
function sharedCallIdResults(): array
{
    $results = [];
    foreach (sharedCallIdSession()->thread()->storedMessages()->where('type', 'tool_result')->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $entry) {
            $results[] = [$entry['args']['city'] ?? '', $entry['result']];
        }
    }

    return $results;
}

// The person approved the first call, and then the step was replaced. The
// outcome of both calls is stored, without a mark or with one. Each call
// keeps that one outcome.
it('starts no approved call of a step stored as replaced', function (string $behind, bool $marked): void {
    sharedCallIdFake('call_paris', 'call_rome');
    $ids = array_map(fn (ToolApprovalRequest $request): string => $request->approvalId, repeatedDecisionReleased());
    $session = sharedCallIdSession();
    (fn () => $this->recordDecisions([new ToolApprovalResponse($ids[0], true)]))->call($session);
    sharedCallIdRow('tool_result', [
        'tool_results' => [sharedCallIdEntry('call_paris', 'Paris', SHARED_CALL_ID_REPLACED), sharedCallIdEntry('call_rome', 'Rome', SHARED_CALL_ID_REPLACED)],
        'tool_approval_responses' => [],
        ...($marked ? ['harness_replaced' => ['approval_ids' => $ids]] : []),
    ], $marked);
    $behind === 'a user message'
        ? sharedCallIdRow('user', ['content' => 'Something else.', 'additional_content' => [], 'additional_attributes' => []])
        : sharedCallIdRow('assistant', ['content' => '', 'tool_calls' => [['id' => 'later', 'name' => 'weather', 'arguments' => ['city' => 'Oslo'], 'result_id' => 'later', 'reasoning_id' => null, 'reasoning_summary' => null]],
            'additional_content' => [], 'tool_approval_requests' => []]);

    expect(fn () => sharedCallIdSession()->decide([new ToolApprovalResponse($ids[1], true)]))->toThrow(ApprovalNotPending::class);
    sharedCallIdSession()->send('');
    iterator_to_array(sharedCallIdSession()->streamSteps(''), false);
    sharedCallIdSession()->send('And now?');

    expect($this->ran)->toBe([])
        ->and(array_values(array_filter(sharedCallIdResults(), fn (array $result): bool => $result[0] !== 'Oslo')))
        ->toBe([['Paris', SHARED_CALL_ID_REPLACED], ['Rome', SHARED_CALL_ID_REPLACED]])
        ->and(sharedCallIdSession()->approvalStatus($ids[0]))->toBe('superseded')
        ->and(sharedCallIdSession()->approvalStatus($ids[1]))->toBe('superseded');
})->with([
    'a later step behind it, no mark' => ['a later step', false],
    'a later step behind it, marked' => ['a later step', true],
    'a user message behind it, marked' => ['a user message', true],
]);

// The harness stored the result of a call that ran. Its row is then changed as
// no supported way can: it carries the arguments of an earlier call with the
// same id. The call that ran still counts as answered.
it('does not start an approved call again whose own result carries the arguments of an earlier call', function (): void {
    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];
    Http::fakeSequence()
        ->push(['id' => 'resp_1', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => $usage,
            'output' => [['id' => 'call_x', 'type' => 'function_call', 'status' => 'completed', 'arguments' => json_encode(['city' => 'Paris']), 'call_id' => 'call_x', 'name' => 'weather']]])
        // The request after the call ran fails, so its result stays the last row.
        ->pushStatus(500)
        ->whenEmpty(Http::response(['id' => 'resp_2', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o', 'usage' => $usage,
            'output' => [['id' => 'msg_2', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]]]));
    $earlier = sharedCallIdSession()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    sharedCallIdSession()->thread()->record([new AssistantMessage('', [new ToolCall('call_y', 'weather', ['city' => 'Rome'], 'call_y')], [],
        [new ToolApprovalRequest('apr_newest', 'call_y', ToolApprovalRequest::ARGUMENTS_AS_SENT)])]);
    $again = static function (): void {
        try {
            sharedCallIdSession()->decide([new ToolApprovalResponse('apr_newest', true)]);
        } catch (Throwable) {
            // The request fails, or the approval is answered already.
        }
    };
    $again();
    expect($this->ran)->toBe(['Rome']);

    ReleasedSteps::rename(['call_y' => 'call_x']);
    foreach (sharedCallIdSession()->thread()->storedMessages()->where('type', 'tool_result')->get() as $row) {
        $payload = $row->payload;
        foreach ($payload['tool_results'] ?? [] as $i => $entry) {
            if ($entry['result'] === 'Sunny in Rome') {
                $payload['tool_results'][$i]['args'] = ['city' => 'Paris'];
                $row->forceFill(['payload' => $payload])->save();
            }
        }
    }
    expect(sharedCallIdResults())->toContain(['Paris', 'Sunny in Rome']);

    for ($i = 0; $i < 3; $i++) {
        ReleasedSteps::failure(fn () => sharedCallIdSession()->send(''));
        $again();
    }

    expect($this->ran)->toBe(['Rome'])
        ->and(sharedCallIdResults())->toBe([['Paris', SHARED_CALL_ID_REPLACED], ['Paris', 'Sunny in Rome']])
        ->and(sharedCallIdSession()->approvalStatus($earlier))->toBe('superseded');
});

it('keeps each result stored under the one id of two calls, and starts neither call', function (string $path): void {
    sharedCallIdFake('call_dup', 'call_dup');
    $pending = repeatedDecisionReleased();
    foreach (['Rome', 'Oslo'] as $city) {
        sharedCallIdRow('tool_result', ['tool_results' => [sharedCallIdEntry('call_dup', $city, 'forged '.$city)], 'tool_approval_responses' => []]);
    }

    expect(fn () => sharedCallIdPaths()[$path](sharedCallIdSession(), sharedCallIdDecisions($pending, [true, true])))->toThrow(ApprovalNotPending::class);
    ReleasedSteps::turn(fn (): mixed => sharedCallIdSession()->send(''));

    // Rome has its own result. That of Oslo, the arguments of neither call,
    // stands for the other one: no call gets a second outcome.
    expect($this->ran)->toBe([])
        ->and(sharedCallIdResults())->toBe([['Rome', 'forged Rome'], ['Oslo', 'forged Oslo']]);
})->with(['decide', 'streamDecision']);

/** Record as the runtime records the rows of a run. It is the only one that can, so a test reaches it by binding into the class. */
function sharedCallIdInRun(string $runId, Closure $record): void
{
    Closure::bind(static fn (): mixed => AgentRuntime::recordInRun(sharedCallIdSession(), $runId, $record), null, AgentRuntime::class)();
}

it('does not replace a step with a row its own run writes', function (string $row): void {
    sharedCallIdFake('call_paris', 'call_rome');
    $owner = sharedCallIdSession()->send('Weather in Paris and Rome?')->runId;
    ReleasedSteps::stored();
    $message = $row === 'a reply' ? new AssistantMessage('The run\'s own answer.') : new UserMessage('The run\'s own row.');

    sharedCallIdInRun($owner, fn () => sharedCallIdSession()->thread()->record([$message], $owner));

    expect(sharedCallIdResults())->toBe([])
        ->and(sharedCallIdSession()->thread()->pendingApprovalIds())->toHaveCount(2)
        ->and($this->ran)->toBe([]);
})->with(['a reply', 'a user message']);

it('replaces a step with a later step that has calls, also inside its own run', function (): void {
    sharedCallIdFake('call_paris', 'call_rome');
    $owner = sharedCallIdSession()->send('Weather in Paris and Rome?')->runId;
    ReleasedSteps::stored();

    sharedCallIdInRun($owner, fn () => sharedCallIdSession()->thread()->record(
        [new AssistantMessage('', [new ToolCall('later', 'weather', ['city' => 'Oslo'], 'later')])], $owner));

    expect(sharedCallIdResults())->toBe([['Paris', SHARED_CALL_ID_REPLACED], ['Rome', SHARED_CALL_ID_REPLACED]])
        ->and($this->ran)->toBe([]);
});

// Whichever run the runtime writes the reply for, it is a row of the harness
// and replaces nothing. The conversation went on, so a yes is refused.
it('refuses a yes behind a reply a run wrote after a result of the step was stored', function (string $writer): void {
    sharedCallIdFake('call_paris', 'call_rome');
    sharedCallIdSession()->send('Weather in Paris and Rome?');
    ReleasedSteps::stored();
    $rome = ReleasedSteps::pending(sharedCallIdSession())[1]->approvalId;
    $first = 'run_'.str_repeat('b', 24);
    sharedCallIdInRun($first, fn () => sharedCallIdSession()->thread()->record(
        [new ToolResultMessage([new ToolResult('call_paris', 'weather', ['city' => 'Paris'], 'Sunny in Paris', 'call_paris')])], $first));
    $run = $writer === 'the run that stored the result' ? $first : 'run_'.str_repeat('c', 24);
    sharedCallIdInRun($run, fn () => sharedCallIdSession()->thread()->record([new AssistantMessage('An answer.')], $run));

    expect(sharedCallIdResults())->toBe([['Paris', 'Sunny in Paris']])
        ->and(fn () => sharedCallIdSession()->decide([new ToolApprovalResponse($rome, true)]))->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe([]);

    // The question does not stay open: the next message ends it, once.
    foreach (['And now?', 'Once more?'] as $message) {
        sharedCallIdSession()->send($message);

        expect(sharedCallIdResults())->toBe([['Paris', 'Sunny in Paris'], ['Rome', 'No approval response provided']])
            ->and(sharedCallIdSession()->thread()->pendingApprovalIds())->toBe([])
            ->and($this->ran)->toBe([]);
    }
})->with(['the run that stored the result', 'another run']);

it('lets nobody but the runtime write a row as the run that owns the step', function (string $way): void {
    sharedCallIdFake('call_paris', 'call_rome');
    $owner = sharedCallIdSession()->send('Weather in Paris and Rome?')->runId;
    ReleasedSteps::stored();
    $names = fn (string $class): array => array_map(fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC));
    expect($names(Thread::class))->not->toContain('recordingInRun')
        ->and((new ReflectionMethod(AgentRuntime::class, 'recordInRun'))->isPublic())->toBeFalse()
        ->and($names(InRunRecording::class))->toBe(['claim', 'take']);

    $row = [new UserMessage('A row of the application under the id of the run.')];
    $way === 'record' ? sharedCallIdSession()->thread()->record($row, $owner) : sharedCallIdSession()->thread()->recordForRun($row, $owner);

    expect(sharedCallIdResults())->toBe([['Paris', SHARED_CALL_ID_REPLACED], ['Rome', SHARED_CALL_ID_REPLACED]])
        ->and($this->ran)->toBe([]);
})->with(['record', 'recordForRun']);
