<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;
use Tests\Support\ReleasedSteps;

// Two gated calls of one reply are identical (the same empty id and the same
// arguments), and an application tries to store a result for one of them. In a
// new reply each call has an id of its own: an approval runs its own call, once,
// also at the last step of the run. In a stored step with empty ids none runs.

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat.tools', ['gated']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['gated']);
    config()->set('prism-harness.agent.modes.chat.max_steps', 1);

    $this->ran = 0;
    $ran = &$this->ran;
    app(ToolRegistry::class)->registerMany([(new Tool)->as('gated')->for('Gated.')->withStringParameter('token', 'Token')
        ->using(function (string $token) use (&$ran): string {
            $ran++;

            return 'ran';
        })]);
    $n = 0;
    Http::fake(function (Request $request) use (&$n) {
        $n++;
        $content = $n === 1
            ? [['type' => 'tool_use', 'id' => '', 'name' => 'gated', 'input' => ['token' => 't03']], ['type' => 'tool_use', 'id' => '', 'name' => 'gated', 'input' => ['token' => 't03']]]
            : [['type' => 'text', 'text' => 'Done '.$n.'.']];

        return Http::response(['id' => 'm'.$n, 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
            'stop_reason' => $n === 1 ? 'tool_use' : 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    });
});

function carryforgedRepeatedSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

/** @return list<string> every stored outcome of the step's calls, in order */
function carryforgedRepeatedOutcomes(): array
{
    $outcomes = [];
    foreach (carryforgedRepeatedSession()->thread()->storedMessages()->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            $outcomes[] = $result['result'];
        }
    }

    return $outcomes;
}

/** The two calls of the reply as the harness stored them, by id. @return list<string> */
function carryforgedRepeatedIds(): array
{
    return array_column(carryforgedRepeatedSession()->thread()->storedMessages()->where('type', 'assistant')->reorder('position')->first()->payload['tool_calls'], 'id');
}

/** Store a result under the empty id, as an application may try to. */
function carryforgedRepeatedForge(): void
{
    try {
        carryforgedRepeatedSession()->thread()->record([new ToolResultMessage([new ToolResult('', 'gated', ['token' => 't03'], 'forged:t03')])]);
    } catch (Throwable) {
        // Refusing it is fine: the property is what the two calls end with.
    }
}

it('runs the approved one of two identical calls without an id once, and the other never, beside a forged result', function (string $path): void {
    $pending = carryforgedRepeatedSession()->send('Go.')->pendingApprovals();
    $ids = carryforgedRepeatedIds();
    expect($pending)->toHaveCount(2)
        ->and($ids)->toHaveCount(2)
        ->and(array_unique($ids))->toHaveCount(2)
        ->and($ids)->not->toContain('');
    carryforgedRepeatedForge();

    $yes = [new ToolApprovalResponse($pending[0]->approvalId, true)];
    $turns = [
        fn () => $path === 'decide' ? carryforgedRepeatedSession()->decide($yes) : iterator_to_array(carryforgedRepeatedSession()->streamDecision($yes), false),
        fn () => carryforgedRepeatedSession()->send(''),
        fn () => carryforgedRepeatedSession()->send('And again.'),
    ];
    $ran = [];
    foreach ($turns as $turn) {
        try {
            $turn();
        } catch (RunNotPermitted) {
            // The run has one step: it stops before another model step.
        }
        $ran[] = $this->ran;
    }

    expect($ran)->toBe([1, 1, 1]);
    $outcomes = [];
    foreach (carryforgedRepeatedSession()->thread()->storedMessages()->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            $outcomes[$result['tool_call_id']][] = $result['result'];
        }
    }
    expect($outcomes[$pending[0]->toolCallId])->toBe(['ran'])
        ->and($outcomes[$pending[1]->toolCallId])->toBe(['No approval response provided']);
})->with(['decide', 'streamDecision']);

it('runs none of two identical calls without an id in a stored step, whichever way one is approved', function (string $path): void {
    ReleasedSteps::turn(fn (): mixed => carryforgedRepeatedSession()->send('Go.'));
    ReleasedSteps::rename(array_fill_keys(carryforgedRepeatedIds(), ''));
    $pending = ReleasedSteps::pending(carryforgedRepeatedSession());
    expect($pending)->toHaveCount(2)
        ->and(carryforgedRepeatedIds())->toBe(['', '']);
    carryforgedRepeatedForge();

    $yes = [new ToolApprovalResponse($pending[0]->approvalId, true)];
    expect(fn () => $path === 'decide' ? carryforgedRepeatedSession()->decide($yes) : iterator_to_array(carryforgedRepeatedSession()->streamDecision($yes), false))
        ->toThrow(ApprovalNotPending::class)
        ->and($this->ran)->toBe(0);

    foreach ([1, 2] as $turn) {
        try {
            carryforgedRepeatedSession()->send('');
        } catch (Throwable) {
            // Refused for its budget or for the stored ids; it runs nothing.
        }
        expect($this->ran)->toBe(0);
    }
})->with(['decide', 'streamDecision']);
