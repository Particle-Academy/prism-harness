<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Exceptions\CallNotAuthorized;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\Subagent;
use Prism\Harness\Subagents\SubagentOutcome;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

/*
|--------------------------------------------------------------------------
| G-479 — a child whose granted call is revoked mid-run FAILS CLOSED
|--------------------------------------------------------------------------
|
| A revocation withdraws authority the parent granted. It is not a per-call
| refusal the child's model can work around: the child run fails, makes no
| further provider request, and none of its other offered tools runs. The
| TypeScript and Python ports already end the child `failed` after one request.
|
| Entered where a host enters: a parent's subagent tool, over the real OpenAI
| handler with intercepted HTTP. Observed at the provider request and at the
| tool handlers, never at a predicate.
|
*/

/** @return array<string, mixed> */
function g479Calls(): array
{
    $response = json_decode((string) file_get_contents(__DIR__.'/Fixtures/openai/tool-calls.json'), true, flags: JSON_THROW_ON_ERROR);
    $response['output'] = [
        ['type' => 'function_call', 'id' => 'fc_lookup', 'call_id' => 'call_lookup', 'name' => 'lookup', 'arguments' => '{}', 'status' => 'completed'],
        ['type' => 'function_call', 'id' => 'fc_other', 'call_id' => 'call_other', 'name' => 'other', 'arguments' => '{}', 'status' => 'completed'],
    ];

    return $response;
}

/**
 * One child delegation. `$revoke` withdraws the grant on `lookup` while the
 * first provider request is in flight, after the tools were offered.
 *
 * @return array{outcome: SubagentOutcome, text: string, requests: int, handlers: array<string, int>, failed: list<RunFailed>, finished: list<RunFinished>, childOffer: list<string>}
 */
function g479Delegate(bool $revoke): array
{
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.authorize_tools', true);
    config()->set('prism-harness.agent.modes.policy_child', ['tools' => ['lookup', 'other'], 'max_steps' => 4]);

    $granted = true;
    $handlers = ['lookup' => 0, 'other' => 0];
    foreach (array_keys($handlers) as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('An inert probe.')->using(function () use (&$handlers, $name): string {
            $handlers[$name]++;

            return 'ran:'.$name;
        }));
    }
    Gate::define(ToolAuthorizer::ABILITY, fn (mixed $user = null): bool => true);
    // Only `lookup` is revoked: `other` stays permitted by the policy, so its
    // not running is the failed child's doing, not the policy's.
    // By reference: the revocation must reach the policy mid-run.
    Gate::define(ToolAuthorizer::CALL_ABILITY, function (mixed $user, mixed $session, Tool $tool) use (&$granted): bool {
        return $tool->name() !== 'lookup' || $granted;
    });

    $requests = 0;
    $childOffer = [];
    Http::fake(function (Request $request) use (&$requests, &$granted, &$childOffer, $revoke) {
        $requests++;
        if ($requests === 1) {
            $childOffer = array_map(fn (array $tool): string => (string) $tool['name'], $request->data()['tools'] ?? []);
            if ($revoke) {
                $granted = false;
            }

            return Http::response(g479Calls());
        }

        return Http::response((string) file_get_contents(__DIR__.'/Fixtures/openai/text-reply.json'));
    });

    $failed = [];
    $finished = [];
    Event::listen(RunFailed::class, function (RunFailed $event) use (&$failed): void {
        $failed[] = $event;
    });
    Event::listen(RunFinished::class, function (RunFinished $event) use (&$finished): void {
        $finished[] = $event;
    });

    $parent = app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat');
    $context = RunContext::root('run_parent', new RunBudget(10));
    $result = app(SubagentRunner::class)->run(
        new Subagent('policy_child', 'Policy child', 'policy_child', new RunBudget(4)),
        $parent, $context, 'run_parent', 'go',
    );

    return [
        'outcome' => $result->outcome,
        'text' => $result->toToolResult(),
        'requests' => $requests,
        'handlers' => $handlers,
        'failed' => $failed,
        'finished' => $finished,
        'childOffer' => $childOffer,
    ];
}

it('fails a child closed when its granted call is revoked mid-run', function (): void {
    $run = g479Delegate(revoke: true);

    // Both tools were offered: the revocation lands after the offer.
    expect($run['childOffer'])->toBe(['lookup', 'other'])
        // Exactly one provider request: the child never asks the model again.
        ->and($run['requests'])->toBe(1)
        // No handler ran, the revoked one or the one the policy still permits.
        ->and($run['handlers'])->toBe(['lookup' => 0, 'other' => 0])
        ->and($run['outcome'])->toBe(SubagentOutcome::Failed)
        // The child run ended failed, naming the refusal; it did not finish.
        ->and($run['finished'])->toBe([])
        ->and($run['failed'])->toHaveCount(1)
        ->and($run['failed'][0]->exception)->toBe(CallNotAuthorized::class)
        ->and($run['failed'][0]->parentRunId)->toBe('run_parent')
        ->and(json_decode($run['text'], true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'outcome' => 'failed',
            'succeeded' => false,
            'reason' => 'The subagent failed with '.CallNotAuthorized::class.'. The details are in the application log.',
        ]);
});

it('still completes a child whose grant stands (the seam above is live)', function (): void {
    $run = g479Delegate(revoke: false);

    expect($run['childOffer'])->toBe(['lookup', 'other'])
        ->and($run['requests'])->toBe(2)
        ->and($run['handlers'])->toBe(['lookup' => 1, 'other' => 1])
        ->and($run['outcome'])->toBe(SubagentOutcome::Completed)
        ->and($run['failed'])->toBe([]);
});

it('leaves a top-level run with a framed refusal: the parent model decides', function (): void {
    // Scope of G-479: only a CHILD's grant is withdrawn. A top-level run's
    // refused call is still a result its model acts on.
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.authorize_tools', true);
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup', 'other']);
    $handlers = ['lookup' => 0, 'other' => 0];
    foreach (array_keys($handlers) as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('An inert probe.')->using(function () use (&$handlers, $name): string {
            $handlers[$name]++;

            return 'ran:'.$name;
        }));
    }
    Gate::define(ToolAuthorizer::ABILITY, fn (mixed $user = null): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (mixed $user, mixed $session, Tool $tool): bool => $tool->name() !== 'lookup');
    $requests = 0;
    Http::fake(function () use (&$requests) {
        $requests++;

        return $requests === 1 ? Http::response(g479Calls()) : Http::response((string) file_get_contents(__DIR__.'/Fixtures/openai/text-reply.json'));
    });

    app(PrismHarness::class)->for(Participant::create(['name' => 'Ada']))->session('chat')->send('go');

    expect($requests)->toBe(2)->and($handlers)->toBe(['lookup' => 0, 'other' => 1]);
});
