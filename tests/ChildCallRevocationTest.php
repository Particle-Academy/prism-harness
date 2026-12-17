<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\CallNotAuthorized;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\Subagent;
use Prism\Harness\Subagents\SubagentOutcome;
use Prism\Harness\Subagents\SubagentResult;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;

/*
|--------------------------------------------------------------------------
| G-479 — a child whose granted call is revoked FAILS CLOSED
|--------------------------------------------------------------------------
|
| A revocation withdraws authority the parent granted. It is not a per-call
| refusal the child's model can work around: the child run fails at the
| refused call, no tool runs after it, and the child makes no further provider
| request. The TypeScript and Python ports already end the child `failed`
| after one request. (A permitted call ordered BEFORE the refused one in the
| same step still runs, in all three languages: G-485.)
|
| A session is a child by its DURABLE link (Session::isLinkedChild()), never
| by the run slot, so a host resuming a parked child without a RunContext,
| or a run slot lost mid-run, still fails closed.
|
| Entered where a host enters: a parent's delegation, or a host's approve()
| on the child session, over the real OpenAI handler with intercepted HTTP.
| Observed at the provider request and at the tool handlers.
|
*/

/** @param list<string> $names */
function g479Calls(array $names): array
{
    $response = json_decode((string) file_get_contents(__DIR__.'/Fixtures/openai/tool-calls.json'), true, flags: JSON_THROW_ON_ERROR);
    $response['output'] = array_map(fn (string $name): array => [
        'type' => 'function_call', 'id' => 'fc_'.$name, 'call_id' => 'call_'.$name, 'name' => $name, 'arguments' => '{}', 'status' => 'completed',
    ], $names);

    return $response;
}

/**
 * Tools `lookup` and `other`, a call policy that revokes only `lookup` when
 * told to, and a wire whose first response is `$firstCalls`. `$onFirst` runs
 * while the first provider request is in flight.
 *
 * @param  list<string>  $firstCalls
 * @param  array<string, mixed>  $mode
 */
function g479Setup(array $firstCalls, array $mode, ?Closure $onFirst = null): void
{
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.authorize_tools', true);
    config()->set('prism-harness.agent.modes.policy_child', ['tools' => ['lookup', 'other'], 'max_steps' => 4, ...$mode]);

    $GLOBALS['g479'] = ['granted' => true, 'handlers' => ['lookup' => 0, 'other' => 0], 'requests' => 0, 'offer' => [], 'failed' => [], 'finished' => []];
    foreach (['lookup', 'other'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('An inert probe.')->using(function () use ($name): string {
            $GLOBALS['g479']['handlers'][$name]++;

            return 'ran:'.$name;
        }));
    }
    Gate::define(ToolAuthorizer::ABILITY, fn (mixed $user = null): bool => true);
    // Only `lookup` is revoked: `other` stays permitted by the policy, so its
    // not running is the failed child's doing, not the policy's.
    Gate::define(ToolAuthorizer::CALL_ABILITY, function (mixed $user, mixed $session, Tool $tool): bool {
        ($GLOBALS['g479']['onCall'] ?? null)?->__invoke($session);

        return $tool->name() !== 'lookup' || $GLOBALS['g479']['granted'];
    });

    Http::fake(function (Request $request) use ($firstCalls, $onFirst) {
        $GLOBALS['g479']['requests']++;
        if ($GLOBALS['g479']['requests'] === 1) {
            $GLOBALS['g479']['offer'] = array_map(fn (array $tool): string => (string) $tool['name'], $request->data()['tools'] ?? []);
            $onFirst?->__invoke();

            return Http::response(g479Calls($firstCalls));
        }

        return Http::response((string) file_get_contents(__DIR__.'/Fixtures/openai/text-reply.json'));
    });

    Event::listen(RunFailed::class, function (RunFailed $event): void {
        $GLOBALS['g479']['failed'][] = $event;
    });
    Event::listen(RunFinished::class, function (RunFinished $event): void {
        $GLOBALS['g479']['finished'][] = $event;
    });
}

function g479Subagent(): Subagent
{
    return new Subagent('policy_child', 'Policy child', 'policy_child', new RunBudget(4));
}

function g479Parent(): Session
{
    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Ada']))->session('chat');
}

function g479Child(): Session
{
    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Ada']))->session(g479Subagent()->scopeUnder('chat'));
}

function g479Delegate(): SubagentResult
{
    return app(SubagentRunner::class)->run(g479Subagent(), g479Parent(), RunContext::root('run_parent', new RunBudget(10)), 'run_parent', 'go');
}

/** @return array<string, mixed> */
function g479Json(SubagentResult $result): array
{
    return json_decode($result->toToolResult(), true, flags: JSON_THROW_ON_ERROR);
}

it('fails a child closed when its granted call is revoked mid-run', function (): void {
    g479Setup(['lookup', 'other'], [], function (): void {
        $GLOBALS['g479']['granted'] = false;
    });

    $result = g479Delegate();
    $run = $GLOBALS['g479'];

    // Both tools were offered: the revocation lands after the offer.
    expect($run['offer'])->toBe(['lookup', 'other'])
        // Exactly one provider request: the child never asks the model again.
        ->and($run['requests'])->toBe(1)
        // No tool runs after the refused call, including one the policy
        // still permits.
        ->and($run['handlers'])->toBe(['lookup' => 0, 'other' => 0])
        ->and($result->outcome)->toBe(SubagentOutcome::Failed)
        // The child run ended failed, naming the refusal; it did not finish.
        ->and($run['finished'])->toBe([])
        ->and($run['failed'])->toHaveCount(1)
        ->and($run['failed'][0]->exception)->toBe(CallNotAuthorized::class)
        ->and($run['failed'][0]->parentRunId)->toBe('run_parent')
        ->and(g479Json($result))->toMatchArray([
            'outcome' => 'failed',
            'succeeded' => false,
            'reason' => 'The subagent failed with '.CallNotAuthorized::class.'. The details are in the application log.',
        ]);
});

it('tells the parent a policy refusal is not worth retrying', function (): void {
    g479Setup(['lookup'], [], function (): void {
        $GLOBALS['g479']['granted'] = false;
    });

    expect(g479Json(g479Delegate()))->toMatchArray(['outcome' => 'failed', 'retryable' => false]);
});

it('still reports any other child failure as retryable', function (): void {
    g479Setup(['lookup'], [], function (): void {
        throw new RuntimeException('provider fell over');
    });

    expect(g479Json(g479Delegate()))->toMatchArray(['outcome' => 'failed', 'retryable' => true]);
});

it('fails the child closed when its run slot is lost mid-run', function (): void {
    // The child's ephemeral state, run slot included, evicted from the store
    // mid-run, and the session reading the store again when its call is
    // checked. The child is still a child.
    g479Setup(['lookup', 'other'], [], function (): void {
        $GLOBALS['g479']['granted'] = false;
        $GLOBALS['g479']['onCall'] = function (Session $session): void {
            DB::table('harness_session_state')->delete();
            $session->forgetCachedState();
        };
    });

    $result = g479Delegate();

    expect($GLOBALS['g479']['requests'])->toBe(1)
        ->and($GLOBALS['g479']['handlers'])->toBe(['lookup' => 0, 'other' => 0])
        ->and($result->outcome)->toBe(SubagentOutcome::Failed);
});

it('fails a parked child closed when a host approves it after the revoke, without a run context', function (): void {
    // The supported resume path (ChildBindingResumeTest): the host answers
    // the child's approval on the child session, with no RunContext.
    g479Setup(['lookup'], ['requires_approval' => ['lookup']]);

    g479Delegate();
    $pending = g479Child()->thread()->pendingApprovalIds();
    expect($pending)->toHaveCount(1)
        ->and($GLOBALS['g479']['requests'])->toBe(1);

    $GLOBALS['g479']['granted'] = false;
    $threw = null;
    try {
        g479Child()->approve($pending[0]);
    } catch (Throwable $e) {
        $threw = $e;
    }

    expect($threw)->toBeInstanceOf(CallNotAuthorized::class)
        // No further provider request, no handler.
        ->and($GLOBALS['g479']['requests'])->toBe(1)
        ->and($GLOBALS['g479']['handlers'])->toBe(['lookup' => 0, 'other' => 0])
        ->and(g479Child()->run()['status'] ?? null)->toBe('failed')
        // Not stuck: the approval is answered, and the child moves on.
        ->and(g479Child()->thread()->pendingApprovalIds())->toBe([]);

    $GLOBALS['g479']['granted'] = true;
    g479Child()->send('again');
    expect($GLOBALS['g479']['requests'])->toBe(2);
});

it('still completes a child whose grant stands (the seam above is live)', function (): void {
    g479Setup(['lookup', 'other'], []);

    $result = g479Delegate();

    expect($GLOBALS['g479']['offer'])->toBe(['lookup', 'other'])
        ->and($GLOBALS['g479']['requests'])->toBe(2)
        ->and($GLOBALS['g479']['handlers'])->toBe(['lookup' => 1, 'other' => 1])
        ->and($result->outcome)->toBe(SubagentOutcome::Completed)
        ->and($GLOBALS['g479']['failed'])->toBe([]);
});

it('leaves a top-level run with a framed refusal: the parent model decides', function (): void {
    // Scope of G-479: only a CHILD's grant is withdrawn. A top-level run's
    // refused call is still a result its model acts on, even on a session
    // whose run slot says it was once started beneath a parent.
    g479Setup(['lookup', 'other'], []);
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup', 'other']);
    $GLOBALS['g479']['granted'] = false;
    g479Parent()->beginRun('run_stale', 'chat', 'openai', 'gpt-4o', 'run_forged_parent', 'run_forged_parent');

    g479Parent()->send('go');

    expect($GLOBALS['g479']['requests'])->toBe(2)
        ->and($GLOBALS['g479']['handlers'])->toBe(['lookup' => 0, 'other' => 1]);
});

/*
| G-492: a step of four approved calls [alpha, bravo, charlie, delta], bravo's
| grant revoked while the child is parked. The host resumes it, then resumes
| it again. Only alpha (ordered before the refusal) ever runs; charlie and
| delta are answered, never left open for a later resume to run.
*/
it('answers every later approved call of the step when one is refused, so no later resume runs them', function (): void {
    $names = ['alpha', 'bravo', 'charlie', 'delta'];
    // The ports' text, exactly (TS #122, Py #111).
    $later = 'Not run: an earlier call in this step was refused by the tool authorization policy, and the subagent run ended.';
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.authorize_tools', true);
    config()->set('prism-harness.agent.modes.policy_child', ['tools' => $names, 'requires_approval' => $names, 'max_steps' => 6]);
    $GLOBALS['g492'] = ['granted' => true, 'handlers' => array_fill_keys($names, 0), 'requests' => 0, 'events' => []];
    foreach ($names as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('An inert probe.')->using(function () use ($name): string {
            $GLOBALS['g492']['handlers'][$name]++;

            return 'ran:'.$name;
        }));
    }
    Gate::define(ToolAuthorizer::ABILITY, fn (mixed $user = null): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (mixed $user, mixed $session, Tool $tool): bool => $tool->name() !== 'bravo' || $GLOBALS['g492']['granted']);
    Http::fake(function () use ($names) {
        $GLOBALS['g492']['requests']++;

        return $GLOBALS['g492']['requests'] === 1
            ? Http::response(g479Calls($names))
            : Http::response((string) file_get_contents(__DIR__.'/Fixtures/openai/text-reply.json'));
    });
    foreach ([RunFailed::class, RunFinished::class, ToolDenied::class] as $class) {
        Event::listen($class, function (object $event): void {
            $GLOBALS['g492']['events'][] = $event;
        });
    }

    g479Delegate();
    $pending = g479Child()->thread()->pendingApprovalIds();
    expect($pending)->toHaveCount(4)->and($GLOBALS['g492']['requests'])->toBe(1);

    // Revoked while parked; then the host approves all four and resumes.
    $GLOBALS['g492']['granted'] = false;
    $GLOBALS['g492']['events'] = [];
    $threw = null;
    try {
        g479Child()->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $pending));
    } catch (Throwable $e) {
        $threw = $e;
    }
    $events = $GLOBALS['g492']['events'];
    $requestsAfterFirst = $GLOBALS['g492']['requests'];

    // A host resuming AGAIN finds nothing approved left to run.
    try {
        g479Child()->send('');
    } catch (Throwable) {
        // Whatever it says, no handler may run.
    }

    $results = [];
    foreach (g479Child()->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $results[$result->toolName][] = $result->result;
            }
        }
    }
    $denied = array_values(array_filter($events, fn (object $e): bool => $e instanceof ToolDenied && $e->decidedBy === 'policy'));

    expect($threw)->toBeInstanceOf(CallNotAuthorized::class)
        ->and($threw?->code())->toBe('call_not_authorized')
        // Ordered before the refusal, alpha ran exactly once (G-485); nothing
        // after it ever runs, across both resumes.
        ->and($GLOBALS['g492']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        // No provider request after the refusal.
        ->and($requestsAfterFirst)->toBe(1)
        ->and($results['alpha'] ?? null)->toBe(['ran:alpha'])
        ->and($results['bravo'] ?? null)->toBe(['Not run: this call to bravo is not authorized.'])
        ->and($results['charlie'] ?? null)->toBe([$later])
        ->and($results['delta'] ?? null)->toBe([$later])
        // One tool_denied (policy) for each later call, then one run.failed.
        ->and(array_map(fn (ToolDenied $e): array => [$e->tool, $e->type(), $e->decidedBy], $denied))->toBe([
            ['charlie', 'tool_denied', 'policy'],
            ['delta', 'tool_denied', 'policy'],
        ])
        ->and(array_values(array_filter($events, fn (object $e): bool => $e instanceof RunFailed)))->toHaveCount(1)
        ->and(array_values(array_filter($events, fn (object $e): bool => $e instanceof RunFinished)))->toBe([])
        ->and(g479Child()->thread()->pendingApprovalIds())->toBe([]);

    // The shared payload, as the ports emit it: the failed run's id, the
    // child's session, decided by policy.
    $failed = array_values(array_filter($events, fn (object $e): bool => $e instanceof RunFailed))[0];
    expect(array_keys($denied[0]->toArray()))->toBe(['type', 'run_id', 'session_key', 'policy_revision', 'server', 'tool', 'args_digest', 'decided_by', 'harness_agent'])
        ->and($denied[0]->toArray())->toMatchArray([
            'type' => 'tool_denied', 'run_id' => $failed->runId, 'session_key' => g479Child()->key(),
            'server' => null, 'tool' => 'charlie', 'decided_by' => 'policy', 'harness_agent' => null,
        ])
        ->and($denied[0]->reason)->toBeNull();
});
