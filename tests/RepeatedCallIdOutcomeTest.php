<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;
use Tests\Support\ReleasedSteps;

// A step whose call ids repeat runs none of its gated calls, and each
// gated call still ends with exactly ONE outcome: the denial. A result names
// its call only by id, so an ungated call that ran under the same id must not
// make the gated call read as done. Results are matched to calls by position.
// What a decision stream reports is what was recorded.

beforeEach(function (): void {
    Http::preventStrayRequests();

    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'clock']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);

    $this->ran = [];
    $ran = &$this->ran;

    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = $city;

                return "Sunny in {$city}";
            }),
        (new Tool)->as('clock')->for('Clock.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = "clock {$city}";

                return "Noon in {$city}";
            }),
    ]);
});

/**
 * One Responses step, then a text reply for every later request.
 *
 * @param  list<array{0: string, 1: string, 2: string}>  $calls  id, tool, city
 */
function sharedIdOutcomeFake(array $calls): void
{
    $usage = ['input_tokens' => 1, 'input_tokens_details' => ['cached_tokens' => 0], 'output_tokens' => 1, 'output_tokens_details' => ['reasoning_tokens' => 0], 'total_tokens' => 2];

    Http::fakeSequence()
        ->push(['id' => 'resp_shared_id', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => array_map(fn (array $call): array => [
                'id' => $sent = ReleasedSteps::sent($call[0]), 'type' => 'function_call', 'status' => 'completed',
                'arguments' => json_encode(['city' => $call[2]]), 'call_id' => $sent, 'name' => $call[1],
            ], $calls), 'usage' => $usage])
        ->whenEmpty(Http::response(['id' => 'resp_shared_id_final', 'object' => 'response', 'created_at' => 1, 'status' => 'completed', 'model' => 'gpt-4o',
            'output' => [['id' => 'msg_shared_id', 'type' => 'message', 'status' => 'completed', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Done.', 'annotations' => []]]]], 'usage' => $usage]));
}

/**
 * The parked step as a release that kept repeated ids stored it.
 *
 * @return list<ToolApprovalRequest>
 */
function repeatedOutcomeReleased(string $prompt): array
{
    sharedIdOutcomeSession()->send($prompt);
    ReleasedSteps::stored();

    return ReleasedSteps::pending(sharedIdOutcomeSession());
}

function sharedIdOutcomeSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/**
 * Every distinct recorded result, by the tool and city of its call. Core
 * writes a resolved step's earlier results again on the row that resolves
 * it, so a result repeated unchanged is one outcome.
 *
 * @return array<string, list<string>>
 */
function sharedIdOutcomes(): array
{
    $outcomes = [];
    foreach (sharedIdOutcomeSession()->thread()->storedMessages()->reorder('position')->get() as $stored) {
        $message = $stored->toPrismMessage();
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $outcomes[$result->toolName.' '.($result->args['city'] ?? '?')][] = (string) $result->result;
            }
        }
    }

    return array_map(fn (array $results): array => array_values(array_unique($results)), $outcomes);
}

/** @return array<string, Closure(Session, list<ToolApprovalResponse>): mixed> */
function sharedIdOutcomeResumes(): array
{
    return [
        'decide' => fn (Session $session, array $decisions): mixed => ReleasedSteps::turn(fn (): mixed => $session->decide($decisions)),
        'streamDecision' => fn (Session $session, array $decisions): mixed => iterator_to_array($session->streamDecision($decisions), false),
        'approve' => fn (Session $session, array $decisions): mixed => ReleasedSteps::turn(fn (): mixed => $session->approve($decisions[0]->approvalId)),
        'a new message' => fn (Session $session, array $decisions): mixed => ReleasedSteps::turn(fn (): mixed => $session->send('Never mind.')),
        'an empty resume' => fn (Session $session, array $decisions): mixed => ReleasedSteps::turn(fn (): mixed => $session->send('')),
        'a stream resume' => fn (Session $session, array $decisions): mixed => iterator_to_array($session->stream(''), false),
    ];
}

it('gives a gated call that shares its id with an ungated call that ran exactly one outcome, the denial', function (string $resume): void {
    sharedIdOutcomeFake([['w', 'weather', 'Paris'], ['w', 'clock', 'Paris']]);

    $pending = repeatedOutcomeReleased('Weather and time in Paris?');

    expect($pending)->toHaveCount(1)
        ->and($this->ran)->toBe(['clock Paris']);

    $approves = in_array($resume, ['decide', 'streamDecision', 'approve'], true);
    $act = fn (): mixed => ReleasedSteps::turn(fn (): mixed => sharedIdOutcomeResumes()[$resume](sharedIdOutcomeSession(), [new ToolApprovalResponse($pending[0]->approvalId, true)]));
    if ($approves) {
        // An approval of a call that shares its id with another call of its
        // step throws ApprovalNotPending. Call `send('')` to go on.
        expect($act)->toThrow(ApprovalNotPending::class)
            ->and($this->ran)->toBe(['clock Paris']);
    } else {
        $act();
    }
    // Resuming again over the history changes nothing.
    ReleasedSteps::turn(fn (): mixed => sharedIdOutcomeSession()->send(''));
    if ($approves) {
        expect(sharedIdOutcomeSession()->send('Again?')->text())->toBe('Done.');
    }

    expect($this->ran)->toBe(['clock Paris'])
        ->and(sharedIdOutcomes())->toBe([
            'clock Paris' => ['Noon in Paris'],
            'weather Paris' => [Session::REPEATED_CALL_ID_REASON],
        ]);
})->with(array_keys(sharedIdOutcomeResumes()));

it('matches results to calls by position when an ungated call comes first', function (): void {
    sharedIdOutcomeFake([['w', 'clock', 'Rome'], ['w', 'weather', 'Paris'], ['v', 'weather', 'Oslo'], ['v', 'clock', 'Oslo']]);

    $pending = repeatedOutcomeReleased('Go.');

    expect(fn () => sharedIdOutcomeSession()->decide(array_map(fn ($request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $pending)))->toThrow(ApprovalNotPending::class);
    expect(sharedIdOutcomeSession()->send('Again?')->text())->toBe('Done.');

    expect($this->ran)->toBe(['clock Rome', 'clock Oslo'])
        ->and(sharedIdOutcomes())->toBe([
            'clock Rome' => ['Noon in Rome'],
            'clock Oslo' => ['Noon in Oslo'],
            'weather Paris' => [Session::REPEATED_CALL_ID_REASON],
            'weather Oslo' => [Session::REPEATED_CALL_ID_REASON],
        ]);
});

it('reports no decision in a decision stream that refuses the approval', function (): void {
    sharedIdOutcomeFake([['w', 'weather', 'Paris'], ['w', 'clock', 'Paris']]);

    $pending = repeatedOutcomeReleased('Weather and time in Paris?');

    $recorded = [];
    expect(function () use ($pending, &$recorded): void {
        foreach (sharedIdOutcomeSession()->streamDecision([new ToolApprovalResponse($pending[0]->approvalId, true)]) as $step) {
            if ($step->type === RunStep::DECISION_RECORDED) {
                $recorded[] = [$step->data['approvalId'], $step->data['verdict'], $step->data['reason']];
            }
        }
    })->toThrow(ApprovalNotPending::class);
    expect(sharedIdOutcomeSession()->send('Again?')->text())->toBe('Done.');

    expect($recorded)->toBe([])
        ->and($this->ran)->toBe(['clock Paris']);
});

it('leaves a distinct-id step decided call by call', function (): void {
    sharedIdOutcomeFake([['w1', 'weather', 'Paris'], ['c1', 'clock', 'Paris']]);

    $pending = repeatedOutcomeReleased('Weather and time in Paris?');

    ReleasedSteps::turn(fn (): mixed => sharedIdOutcomeSession()->decide([new ToolApprovalResponse($pending[0]->approvalId, true)]));

    expect($this->ran)->toBe(['clock Paris', 'Paris'])
        ->and(sharedIdOutcomes())->toBe([
            'clock Paris' => ['Noon in Paris'],
            'weather Paris' => ['Sunny in Paris'],
        ]);
});

it('refuses such a step when it is received: nothing is stored, no gated call runs, and the next send works', function (): void {
    $code = ReleasedSteps::asGiven(fn (): ?string => ReleasedSteps::failure(function (): void {
        sharedIdOutcomeFake([['w', 'weather', 'Paris'], ['w', 'clock', 'Paris']]);
        sharedIdOutcomeSession()->send('Weather and time in Paris?');
    }));

    expect($code)->toBe('duplicate_tool_call_id')
        ->and(sharedIdOutcomeSession()->thread()->storedMessages()->count())->toBe(0)
        ->and(array_values(array_filter($this->ran, fn (string $run): bool => ! str_starts_with($run, 'clock '))))->toBe([]);

    expect(sharedIdOutcomeSession()->send('Again?')->text())->toBe('Done.')
        ->and(sharedIdOutcomeSession()->thread()->storedMessages()->pluck('type')->all())->toBe(['user', 'assistant']);
});

// The ungated call ran, and its result was lost before it was stored. Two
// open calls share one id then, and one request names it: nothing tells which
// of the two a person was asked about, so neither is said not to have run.
it('says that both calls sharing an id may have run when neither has a result and one was asked about', function (array $calls, string $then): void {
    sharedIdOutcomeFake($calls);
    $pending = repeatedOutcomeReleased('Weather and time in Paris?');
    expect($pending)->toHaveCount(1)->and($this->ran)->toBe(['clock Paris']);
    sharedIdOutcomeSession()->thread()->storedMessages()->where('type', 'tool_result')->delete();

    if ($then === 'a recorded message') {
        sharedIdOutcomeSession()->thread()->record([new UserMessage('Never mind.')]);
    }
    expect(fn () => sharedIdOutcomeSession()->decide([new ToolApprovalResponse($pending[0]->approvalId, true)]))->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe(['clock Paris']);
    expect(sharedIdOutcomeSession()->send('Again?')->text())->toBe('Done.');

    $unknown = ['Tool call has no stored result, it may have run'];
    expect($this->ran)->toBe(['clock Paris'])
        ->and(sharedIdOutcomes())->toEqualCanonicalizing(['clock Paris' => $unknown, 'weather Paris' => $unknown]);
})->with([
    'the ungated call first' => [[['w', 'clock', 'Paris'], ['w', 'weather', 'Paris']]],
    'the gated call first' => [[['w', 'weather', 'Paris'], ['w', 'clock', 'Paris']]],
])->with(['a resume', 'a recorded message']);
