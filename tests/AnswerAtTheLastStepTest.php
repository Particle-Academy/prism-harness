<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;
use Tests\Support\G360;

// A person's yes at the last step of a run. The call runs, its result is
// stored, and the run stops without a further model step. Neither a retry nor
// the next message runs the call again, in a session of its own and in a
// subagent. "pay" asks for approval and counts its runs by receiver.

beforeEach(function (): void {
    Http::preventStrayRequests();
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['pay']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['pay']);
    config()->set('prism-harness.agent.modes.chat.max_steps', 8);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'helper' => ['description' => 'Helps.', 'mode' => 'paying', 'max_steps' => 1],
    ]);
    config()->set('prism-harness.agent.modes.paying', [
        'system_prompt' => 'You are the helper.', 'tools' => ['pay'], 'skills' => [], 'max_steps' => 1, 'requires_approval' => ['pay'],
    ]);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class, SubagentRunner::class, RunTrees::class, Plans::class] as $class) {
        app()->forgetInstance($class);
    }
    $this->paid = [];
    $paid = &$this->paid;
    app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')
        ->using(function (string $to) use (&$paid): string {
            $paid[] = $to;

            return 'PAID '.$to;
        }));
});

/** A session of its own for every use, as another request would have. */
function lastStepSession(string $scope): Session
{
    app()->forgetInstance(PrismHarness::class);

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session($scope);
}

/** @return list<string> every stored result of a call of `pay` in the session, in order */
function lastStepResults(string $scope): array
{
    $results = [];
    foreach (lastStepSession($scope)->thread()->storedMessages()->where('type', 'tool_result')->reorder('position')->get() as $row) {
        foreach ($row->payload['tool_results'] ?? [] as $result) {
            if ($result['tool_name'] === 'pay') {
                $results[] = $result['result'];
            }
        }
    }

    return $results;
}

/** The code and the text a turn was refused with, or null. @return array{0: string, 1: string}|null */
function lastStepRefusal(Closure $turn): ?array
{
    try {
        $turn();
    } catch (RunNotPermitted $refused) {
        return [$refused->code(), $refused->getMessage()];
    }

    return null;
}

/** The session stops for a person in its only step. Returns the approval's id. */
function lastStepWaiting(string $scope): string
{
    if ($scope === 'solo') {
        lastStepSession('solo')->usingMode('paying');
        G360::calls([['pay', ['to' => 'ALICE'], 'call_pay']]);
        lastStepSession('solo')->send('Pay Alice.');
    } else {
        G360::calls([['helper', ['task' => 'Pay Alice.'], 'call_helper']]);
        G360::calls([['pay', ['to' => 'ALICE'], 'call_pay']]);
        G360::text('Asked.');
        lastStepSession('chat')->send('Have Alice paid.');
    }
    G360::$queue = [];
    $pending = lastStepSession($scope)->thread()->pendingApprovalIds();
    expect($pending)->toHaveCount(1);

    return $pending[0];
}

it('stores the result of a call approved at the last step, and runs it once over a retry and the next message', function (string $scope, string $path): void {
    $approval = lastStepWaiting($scope);
    $requests = count(Http::recorded());
    $yes = [new ToolApprovalResponse($approval, true)];

    $answer = fn () => $path === 'decide' ? lastStepSession($scope)->decide($yes)
        : iterator_to_array(lastStepSession($scope)->streamDecision($yes), false);
    $stopped = lastStepRefusal($answer);

    // Carried out, stored, and stopped before a further model step.
    expect($stopped[0] ?? null)->toBe('run_not_permitted')
        ->and($stopped[1] ?? '')->toContain('step budget exhausted')
        ->and($this->paid)->toBe(['ALICE'])
        ->and(lastStepResults($scope))->toBe(['PAID ALICE'])
        ->and(count(Http::recorded()))->toBe($requests);

    // The same answer sent again runs nothing, stores nothing and sends nothing.
    $rows = lastStepSession($scope)->thread()->storedMessages()->count();
    lastStepRefusal($answer);
    expect($this->paid)->toBe(['ALICE'])
        ->and(lastStepSession($scope)->thread()->storedMessages()->count())->toBe($rows)
        ->and(count(Http::recorded()))->toBe($requests);

    // Nor does an empty turn or the next message run the call again.
    foreach (['', 'And now?'] as $prompt) {
        G360::text('Noted.');
        G360::text('Noted.');
        lastStepRefusal(fn () => lastStepSession($scope)->send($prompt));
        expect($this->paid)->toBe(['ALICE'])
            ->and(lastStepResults($scope))->toBe(['PAID ALICE']);
    }
})->with(['a session' => 'solo', 'a subagent' => 'chat::sub::helper'])->with(['decide', 'streamDecision']);

it('does not run the call again when the subagent is started again after its last step', function (): void {
    $approval = lastStepWaiting('chat::sub::helper');
    lastStepRefusal(fn () => lastStepSession('chat::sub::helper')->decide([new ToolApprovalResponse($approval, true)]));
    expect($this->paid)->toBe(['ALICE']);

    G360::calls([['helper', ['task' => 'What next?'], 'call_helper_2']]);
    G360::text('Nothing.');
    G360::text('Handled.');
    lastStepSession('chat')->send('Ask the helper again.');

    expect($this->paid)->toBe(['ALICE'])
        ->and(lastStepResults('chat::sub::helper'))->toBe(['PAID ALICE']);
});

it('stores a no given at the last step, and runs nothing', function (string $scope): void {
    $approval = lastStepWaiting($scope);
    $requests = count(Http::recorded());

    lastStepRefusal(fn () => lastStepSession($scope)->decide([new ToolApprovalResponse($approval, false)]));

    expect($this->paid)->toBe([])
        ->and(lastStepResults($scope))->toBe(['User denied tool execution'])
        ->and(count(Http::recorded()))->toBe($requests);

    G360::text('Noted.');
    lastStepRefusal(fn () => lastStepSession($scope)->send('And now?'));
    expect($this->paid)->toBe([])
        ->and(lastStepResults($scope))->toBe(['User denied tool execution']);
})->with(['a session' => 'solo', 'a subagent' => 'chat::sub::helper']);
