<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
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
