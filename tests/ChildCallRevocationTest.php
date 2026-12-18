<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\CallNotAuthorized;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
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
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

/*
|--------------------------------------------------------------------------
| A child whose granted call is revoked FAILS CLOSED
|--------------------------------------------------------------------------
|
| A revocation withdraws authority the parent granted. It is not a per-call
| refusal the child's model can work around: the child run fails at the
| refused call, no tool runs after it, and the child makes no further provider
| request. The TypeScript and Python ports already end the child `failed`
| after one request. (A permitted call ordered BEFORE the refused one in the
| same step still runs, in all three languages.)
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
function revokedCalls(array $names, string $suffix = ''): array
{
    $response = json_decode((string) file_get_contents(__DIR__.'/Fixtures/openai/tool-calls.json'), true, flags: JSON_THROW_ON_ERROR);
    $response['output'] = array_map(fn (string $name): array => [
        'type' => 'function_call', 'id' => 'fc_'.$name.$suffix, 'call_id' => 'call_'.$name.$suffix, 'name' => $name, 'arguments' => '{}', 'status' => 'completed',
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
function revokedSetup(array $firstCalls, array $mode, ?Closure $onFirst = null): void
{
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.authorize_tools', true);
    config()->set('prism-harness.agent.modes.policy_child', ['tools' => ['lookup', 'other'], 'max_steps' => 4, ...$mode]);

    $GLOBALS['revoked'] = ['granted' => true, 'handlers' => ['lookup' => 0, 'other' => 0], 'requests' => 0, 'offer' => [], 'failed' => [], 'finished' => []];
    foreach (['lookup', 'other'] as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('An inert probe.')->using(function () use ($name): string {
            $GLOBALS['revoked']['handlers'][$name]++;

            return 'ran:'.$name;
        }));
    }
    Gate::define(ToolAuthorizer::ABILITY, fn (mixed $user = null): bool => true);
    // Only `lookup` is revoked: `other` stays permitted by the policy, so its
    // not running is the failed child's doing, not the policy's.
    Gate::define(ToolAuthorizer::CALL_ABILITY, function (mixed $user, mixed $session, Tool $tool): bool {
        ($GLOBALS['revoked']['onCall'] ?? null)?->__invoke($session);

        return $tool->name() !== 'lookup' || $GLOBALS['revoked']['granted'];
    });

    Http::fake(function (Request $request) use ($firstCalls, $onFirst) {
        $GLOBALS['revoked']['requests']++;
        if ($GLOBALS['revoked']['requests'] === 1) {
            $GLOBALS['revoked']['offer'] = array_map(fn (array $tool): string => (string) $tool['name'], $request->data()['tools'] ?? []);
            $onFirst?->__invoke();

            return Http::response(revokedCalls($firstCalls));
        }

        return Http::response((string) file_get_contents(__DIR__.'/Fixtures/openai/text-reply.json'));
    });

    Event::listen(RunFailed::class, function (RunFailed $event): void {
        $GLOBALS['revoked']['failed'][] = $event;
    });
    Event::listen(RunFinished::class, function (RunFinished $event): void {
        $GLOBALS['revoked']['finished'][] = $event;
    });
}

function revokedSubagent(): Subagent
{
    return new Subagent('policy_child', 'Policy child', 'policy_child', new RunBudget(4));
}

function revokedParent(): Session
{
    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Ada']))->session('chat');
}

function revokedChild(): Session
{
    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Ada']))->session(revokedSubagent()->scopeUnder('chat'));
}

function revokedDelegate(): SubagentResult
{
    return app(SubagentRunner::class)->run(revokedSubagent(), revokedParent(), RunContext::root('run_parent', new RunBudget(10)), 'run_parent', 'go');
}

/** @return array<string, mixed> */
function revokedJson(SubagentResult $result): array
{
    return json_decode($result->toToolResult(), true, flags: JSON_THROW_ON_ERROR);
}

it('fails a child closed when its granted call is revoked mid-run', function (): void {
    revokedSetup(['lookup', 'other'], [], function (): void {
        $GLOBALS['revoked']['granted'] = false;
    });

    $result = revokedDelegate();
    $run = $GLOBALS['revoked'];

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
        ->and(revokedJson($result))->toMatchArray([
            'outcome' => 'failed',
            'succeeded' => false,
            'reason' => 'The subagent failed with '.CallNotAuthorized::class.'. The details are in the application log.',
        ]);
});

it('tells the parent a policy refusal is not worth retrying', function (): void {
    revokedSetup(['lookup'], [], function (): void {
        $GLOBALS['revoked']['granted'] = false;
    });

    expect(revokedJson(revokedDelegate()))->toMatchArray(['outcome' => 'failed', 'retryable' => false]);
});

it('still reports any other child failure as retryable', function (): void {
    revokedSetup(['lookup'], [], function (): void {
        throw new RuntimeException('provider fell over');
    });

    expect(revokedJson(revokedDelegate()))->toMatchArray(['outcome' => 'failed', 'retryable' => true]);
});

it('fails the child closed when its run slot is lost mid-run', function (): void {
    // The child's ephemeral state, run slot included, evicted from the store
    // mid-run, and the session reading the store again when its call is
    // checked. The child is still a child.
    revokedSetup(['lookup', 'other'], [], function (): void {
        $GLOBALS['revoked']['granted'] = false;
        $GLOBALS['revoked']['onCall'] = function (Session $session): void {
            DB::table('harness_session_state')->delete();
            $session->forgetCachedState();
        };
    });

    $result = revokedDelegate();

    expect($GLOBALS['revoked']['requests'])->toBe(1)
        ->and($GLOBALS['revoked']['handlers'])->toBe(['lookup' => 0, 'other' => 0])
        ->and($result->outcome)->toBe(SubagentOutcome::Failed);
});

it('fails a parked child closed when a host approves it after the revoke, without a run context', function (): void {
    // The supported resume path (ChildBindingResumeTest): the host answers
    // the child's approval on the child session, with no RunContext.
    revokedSetup(['lookup'], ['requires_approval' => ['lookup']]);

    revokedDelegate();
    $pending = revokedChild()->thread()->pendingApprovalIds();
    expect($pending)->toHaveCount(1)
        ->and($GLOBALS['revoked']['requests'])->toBe(1);

    $GLOBALS['revoked']['granted'] = false;
    $threw = null;
    try {
        revokedChild()->approve($pending[0]);
    } catch (Throwable $e) {
        $threw = $e;
    }

    expect($threw)->toBeInstanceOf(CallNotAuthorized::class)
        // No further provider request, no handler.
        ->and($GLOBALS['revoked']['requests'])->toBe(1)
        ->and($GLOBALS['revoked']['handlers'])->toBe(['lookup' => 0, 'other' => 0])
        ->and(revokedChild()->run()['status'] ?? null)->toBe('failed')
        // Not stuck: the approval is answered, and the child moves on.
        ->and(revokedChild()->thread()->pendingApprovalIds())->toBe([]);

    $GLOBALS['revoked']['granted'] = true;
    revokedChild()->send('again');
    expect($GLOBALS['revoked']['requests'])->toBe(2);
});

it('still completes a child whose grant stands (the seam above is live)', function (): void {
    revokedSetup(['lookup', 'other'], []);

    $result = revokedDelegate();

    expect($GLOBALS['revoked']['offer'])->toBe(['lookup', 'other'])
        ->and($GLOBALS['revoked']['requests'])->toBe(2)
        ->and($GLOBALS['revoked']['handlers'])->toBe(['lookup' => 1, 'other' => 1])
        ->and($result->outcome)->toBe(SubagentOutcome::Completed)
        ->and($GLOBALS['revoked']['failed'])->toBe([]);
});

it('leaves a top-level run with a framed refusal: the parent model decides', function (): void {
    // Scope: only a CHILD's grant is withdrawn. A top-level run's
    // refused call is still a result its model acts on, even on a session
    // whose run slot says it was once started beneath a parent.
    revokedSetup(['lookup', 'other'], []);
    config()->set('prism-harness.agent.modes.chat.tools', ['lookup', 'other']);
    $GLOBALS['revoked']['granted'] = false;
    revokedParent()->beginRun('run_stale', 'chat', 'openai', 'gpt-4o', 'run_forged_parent', 'run_forged_parent');

    revokedParent()->send('go');

    expect($GLOBALS['revoked']['requests'])->toBe(2)
        ->and($GLOBALS['revoked']['handlers'])->toBe(['lookup' => 0, 'other' => 1]);
});

/**
 * A linked child parked on one step of four approved calls [alpha,
 * bravo, charlie, delta]; bravo's grant revoked while parked; the host
 * approves all four (resume 1). `$later` scripts the requests after it.
 *
 * @param  list<list<string>|null>  $later
 * @param  list<string>  $hostDenies  calls the host denies rather than approves
 * @return array{threw: ?Throwable, events: list<object>, failedRunId: ?string}
 */
function refusedStepResume(array $later = [], array $hostDenies = [], bool $revoke = true, ?Closure $beforeDecide = null): array
{
    $names = ['alpha', 'bravo', 'charlie', 'delta'];
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.authorize_tools', true);
    config()->set('prism-harness.agent.modes.policy_child', ['tools' => $names, 'requires_approval' => $names, 'max_steps' => 6]);
    $GLOBALS['refusedStep'] = ['granted' => true, 'handlers' => array_fill_keys($names, 0), 'requests' => 0, 'events' => []];
    foreach ($names as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('An inert probe.')->using(function () use ($name): string {
            $GLOBALS['refusedStep']['handlers'][$name]++;

            return 'ran:'.$name;
        }));
    }
    Gate::define(ToolAuthorizer::ABILITY, fn (mixed $user = null): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, fn (mixed $user, mixed $session, Tool $tool): bool => $tool->name() !== 'bravo' || $GLOBALS['refusedStep']['granted']);
    // Request 1 is the four-call step; each later request takes the next
    // scripted answer (tool names, or null for a plain text answer).
    Http::fake(function () use ($names, &$later) {
        $n = ++$GLOBALS['refusedStep']['requests'];
        if ($n === 1) {
            return Http::response(revokedCalls($names));
        }
        $next = array_shift($later);

        return $next === null
            ? Http::response((string) file_get_contents(__DIR__.'/Fixtures/openai/text-reply.json'))
            : Http::response(revokedCalls($next, '_'.$n));
    });
    foreach ([RunFailed::class, RunFinished::class, ToolDenied::class] as $class) {
        Event::listen($class, function (object $event): void {
            $GLOBALS['refusedStep']['events'][] = $event;
        });
    }

    revokedDelegate();
    $pending = revokedChild()->thread()->pendingApprovalIds();
    expect($pending)->toHaveCount(4)->and($GLOBALS['refusedStep']['requests'])->toBe(1);

    // Revoked while parked; then the host approves all four and resumes.
    $GLOBALS['refusedStep']['granted'] = ! $revoke;
    $GLOBALS['refusedStep']['events'] = [];
    if ($beforeDecide !== null) {
        $beforeDecide();
    }
    $threw = null;
    try {
        // Approval ids follow the step's call order: alpha, bravo, charlie, delta.
        revokedChild()->decide(array_map(fn (string $id, string $name): ToolApprovalResponse => new ToolApprovalResponse($id, ! in_array($name, $hostDenies, true)),
            $pending, array_slice($names, 0, count($pending))));
    } catch (Throwable $e) {
        $threw = $e;
    }
    $events = $GLOBALS['refusedStep']['events'];
    $failed = array_values(array_filter($events, fn (object $e): bool => $e instanceof RunFailed));

    return ['threw' => $threw, 'events' => $events, 'failedRunId' => $failed[0]->runId ?? null];
}

/*
| A step of four approved calls [alpha, bravo, charlie, delta], bravo's
| grant revoked while the child is parked. The host resumes it, then resumes
| it again. Only alpha (ordered before the refusal) ever runs; charlie and
| delta are answered, never left open for a later resume to run.
*/
it('answers every later approved call of the step when one is refused, so no later resume runs them', function (): void {
    // The ports' text, exactly (TS #122, Py #111).
    $later = 'Not run: an earlier call in this step was refused by the tool authorization policy, and the subagent run ended.';
    ['threw' => $threw, 'events' => $events] = refusedStepResume();
    $requestsAfterFirst = $GLOBALS['refusedStep']['requests'];

    // A host resuming AGAIN finds nothing approved left to run.
    try {
        revokedChild()->send('');
    } catch (Throwable) {
        // Whatever it says, no handler may run.
    }

    $results = [];
    foreach (revokedChild()->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $results[$result->toolName][] = $result->result;
            }
        }
    }
    $denied = array_values(array_filter($events, fn (object $e): bool => $e instanceof ToolDenied && $e->decidedBy === 'policy'));

    expect($threw)->toBeInstanceOf(CallNotAuthorized::class)
        ->and($threw?->code())->toBe('call_not_authorized')
        // Ordered before the refusal, alpha ran exactly once; nothing
        // after it ever runs, across both resumes.
        ->and($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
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
        ->and(revokedChild()->thread()->pendingApprovalIds())->toBe([]);

    // The shared payload, as the ports emit it: the failed run's id, the
    // child's session, decided by policy.
    $failed = array_values(array_filter($events, fn (object $e): bool => $e instanceof RunFailed))[0];
    expect(array_keys($denied[0]->toArray()))->toBe(['type', 'run_id', 'session_key', 'policy_revision', 'server', 'tool', 'args_digest', 'decided_by', 'harness_agent'])
        ->and($denied[0]->toArray())->toMatchArray([
            'type' => 'tool_denied', 'run_id' => $failed->runId, 'session_key' => revokedChild()->key(),
            'server' => null, 'tool' => 'charlie', 'decided_by' => 'policy', 'harness_agent' => null,
        ])
        ->and($denied[0]->reason)->toBeNull();
});

/*
| A later host send after the refused step (the coordinator's ruling):
| the failed run stays failed, and the send is a NEW run with its own id. No
| call runs on an approval the failed run consumed.
*/

/** @return list<object> events naming `$runId` */
function refusedStepEventsOf(string $runId): array
{
    return array_values(array_filter($GLOBALS['refusedStep']['events'], fn (object $e): bool => ($e->runId ?? null) === $runId));
}

it('keeps the failed run failed, and a new turn answering "done" completes as its own run', function (string $prompt): void {
    ['failedRunId' => $failedRunId] = refusedStepResume([null]);
    expect($failedRunId)->toBeString();

    // A host continuing ('') or sending a new message.
    $response = revokedChild()->send($prompt);

    expect($response->runId)->not->toBe($failedRunId)
        ->and($GLOBALS['refusedStep']['requests'])->toBe(2)
        ->and($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        ->and(revokedChild()->run()['id'] ?? null)->toBe($response->runId)
        ->and(revokedChild()->run()['status'] ?? null)->toBe('completed')
        // The failed run's one terminal event, never reopened or finished.
        ->and(array_map(fn (object $e): string => $e::class, refusedStepEventsOf($failedRunId)))->toBe([
            ToolDenied::class, ToolDenied::class, RunFailed::class,
        ])
        ->and(array_map(fn (object $e): string => $e::class, refusedStepEventsOf($response->runId)))->toBe([RunFinished::class]);
})->with(['continue' => '', 'new message' => 'next']);

it('parks re-called calls of a new turn for fresh approval, and refuses the revoked one when approved', function (string $prompt): void {
    ['failedRunId' => $failedRunId] = refusedStepResume([['bravo', 'charlie', 'delta']]);

    // Resume 2: a new turn whose model calls bravo, charlie and delta again.
    $second = revokedChild()->send($prompt);
    $fresh = revokedChild()->thread()->pendingApprovalIds();

    expect($second->runId)->not->toBe($failedRunId)
        ->and($GLOBALS['refusedStep']['requests'])->toBe(2)
        // None runs on an approval the failed run consumed: each parks.
        ->and($fresh)->toHaveCount(3)
        ->and($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0]);

    // Resume 3: the host approves all three; bravo's grant is still gone.
    $threw = null;
    try {
        revokedChild()->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $fresh));
    } catch (Throwable $e) {
        $threw = $e;
    }

    expect($threw)->toBeInstanceOf(CallNotAuthorized::class)
        ->and($GLOBALS['refusedStep']['requests'])->toBe(2)
        ->and($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        ->and(revokedChild()->run()['status'] ?? null)->toBe('failed')
        ->and(revokedChild()->thread()->pendingApprovalIds())->toBe([])
        // The first failed run is still failed, with its one terminal event.
        ->and(array_values(array_filter(refusedStepEventsOf($failedRunId), fn (object $e): bool => $e instanceof RunFailed || $e instanceof RunFinished)))->toHaveCount(1);
})->with(['continue' => '', 'new message' => 'next']);

/*
| The durable write of the refusal's answers FAILS. The calls stay open
| in the thread, but each was approved into a run that has since ended
| failed, so a later resume must still refuse to run them.
*/
it('never runs an approval decided into a run that ended failed, even when its answers were not recorded', function (string $prompt): void {
    $GLOBALS['fail_answer_write'] = true;
    ThreadMessage::saving(function (ThreadMessage $row): void {
        if (($GLOBALS['fail_answer_write'] ?? false) && str_contains((string) json_encode($row->payload), 'is not authorized')) {
            throw new RuntimeException('simulated store failure');
        }
    });

    ['threw' => $threw, 'failedRunId' => $failedRunId] = refusedStepResume([null, null]);
    $GLOBALS['fail_answer_write'] = false;
    expect($threw)->toBeInstanceOf(CallNotAuthorized::class)->and($failedRunId)->toBeString();

    // The grant stays revoked; the host continues, or sends a new message.
    try {
        revokedChild()->send($prompt);
    } catch (Throwable) {
        // Whatever it says, nothing approved into the failed run may run.
    }

    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0]);
})->with(['continue' => '', 'new message' => 'next']);

/*
| The failed mark must not age out of the durable run record.
| More than the record's 20 runs pass between the failure and the resume, each
| a resume whose own answers also fail to record, so the calls stay open; the
| run that ended failed must still be remembered, and charlie and delta never
| run.
*/
it('never runs an approval decided into a failed run, after more runs than the run record keeps', function (): void {
    $GLOBALS['fail_answer_write'] = true;
    ThreadMessage::saving(function (ThreadMessage $row): void {
        if (($GLOBALS['fail_answer_write'] ?? false) && str_contains((string) json_encode($row->payload), 'Not run:')) {
            throw new RuntimeException('simulated store failure');
        }
    });

    ['threw' => $threw, 'failedRunId' => $failedRunId] = refusedStepResume(array_fill(0, 30, null));
    expect($threw)->toBeInstanceOf(CallNotAuthorized::class)->and($failedRunId)->toBeString();

    // Twenty-one more runs, none of which manages to record an answer.
    for ($i = 0; $i < 21; $i++) {
        try {
            revokedChild()->send('');
        } catch (Throwable) {
            // Expected: each one's answers fail to record.
        }
    }
    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        ->and(revokedChild()->thread()->pausedApprovalIds())->not->toBe([]);

    // The store recovers; the host continues once more.
    $GLOBALS['fail_answer_write'] = false;
    try {
        revokedChild()->send('');
    } catch (Throwable) {
        // Whatever it says, nothing approved into the failed run may run.
    }

    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0]);
});

/*
| A later call the HOST denied keeps its person denial: it is not relabelled
| a policy denial, and gets no second tool_denied.
*/
it('keeps a host denial of a later call, with no policy event for it', function (): void {
    $later = 'Not run: an earlier call in this step was refused by the tool authorization policy, and the subagent run ended.';
    ['threw' => $threw, 'events' => $events] = refusedStepResume([], ['charlie']);

    $results = [];
    foreach (revokedChild()->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $results[$result->toolName][] = $result->result;
            }
        }
    }

    expect($threw)->toBeInstanceOf(CallNotAuthorized::class)
        ->and($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        ->and($results['charlie'] ?? null)->toBe(['User denied tool execution'])
        ->and($results['delta'] ?? null)->toBe([$later])
        // From the host's decide() on: charlie denied by the person (at the
        // decision), delta ended by policy, then the run's one failure.
        ->and(array_map(fn (object $e): array => $e instanceof ToolDenied ? ['tool_denied', $e->tool, $e->decidedBy] : [$e::class],
            $events))->toBe([
                ['tool_denied', 'charlie', 'person'],
                ['tool_denied', 'delta', 'policy'],
                [RunFailed::class],
            ]);
});

/*
| The backstop. The run record can be lost, trimmed or edited, or a run id
| begun again. An approval whose run cannot be accounted for never runs,
| unless the run doing the resume provably continues the run that asked it.
*/

/** The child's durable run record, edited in place when `$edit` is given. */
function failedRunRecord(?Closure $edit = null): array
{
    $key = revokedChild()->key().':run-trees';
    $row = DB::table('harness_session_state')->where('key', $key)->first();
    $stored = $row === null ? [] : (array) json_decode((string) $row->payload, true);
    if ($edit !== null) {
        $stored = $edit($stored);
        if ($stored === null) {
            DB::table('harness_session_state')->where('key', $key)->delete();
        } else {
            DB::table('harness_session_state')->where('key', $key)->update(['payload' => json_encode($stored)]);
        }
    }

    return is_array($stored['runs'] ?? null) ? $stored['runs'] : [];
}

/** Fail the child's refusal with its answers unrecorded; then `$resumes` more failing resumes. */
function failedRunState(int $resumes = 0, ?Closure $beforeDecide = null): array
{
    $GLOBALS['fail_answer_write'] = true;
    ThreadMessage::saving(function (ThreadMessage $row): void {
        if (($GLOBALS['fail_answer_write'] ?? false) && str_contains((string) json_encode($row->payload), 'Not run:')) {
            throw new RuntimeException('simulated store failure');
        }
    });
    $asked = null;
    ['threw' => $threw, 'failedRunId' => $failed] = refusedStepResume(array_fill(0, 40, null), [], true, function () use (&$asked, $beforeDecide): void {
        $asked = revokedChild()->run()['id'] ?? null;
        if ($beforeDecide !== null) {
            $beforeDecide($asked);
        }
    });
    expect($threw)->toBeInstanceOf(CallNotAuthorized::class)->and($failed)->toBeString()->and($asked)->toBeString();
    for ($i = 0; $i < $resumes; $i++) {
        try {
            revokedChild()->send('');
        } catch (Throwable) {
            // Each one's answers fail to record.
        }
    }
    $GLOBALS['fail_answer_write'] = false;

    return ['asked' => $asked, 'failed' => $failed];
}

/** The last result each tool's call reads in a session's thread. */
function failedRunLastResults(?Session $session = null): array
{
    $results = [];
    foreach (($session ?? revokedChild())->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $results[$result->toolName] = $result->result;
            }
        }
    }

    return $results;
}

/** Continue the child once, collecting the tool_denied events of that turn. */
function failedRunContinue(): array
{
    $GLOBALS['refusedStep']['events'] = [];
    try {
        revokedChild()->send('');
    } catch (Throwable) {
        // Whatever it says, nothing approved into the failed run may run.
    }

    return array_values(array_filter($GLOBALS['refusedStep']['events'], fn (object $e): bool => $e instanceof ToolDenied));
}

it('never runs an approval whose run record was lost, trimmed or edited', function (Closure $edit): void {
    ['asked' => $asked, 'failed' => $failed] = failedRunState();
    failedRunRecord(fn (array $stored): ?array => $edit($stored, $asked, $failed));

    failedRunContinue();

    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        ->and(failedRunLastResults()['charlie'] ?? null)->toBeIn([AgentRuntime::FAILED_RUN_APPROVAL, AgentRuntime::UNACCOUNTED_APPROVAL]);
})->with([
    // Q2
    'lost record' => [fn (array $s, string $asked, string $failed): ?array => null],
    'trimmed: the asking and the failed run gone' => [function (array $s, string $asked, string $failed): array {
        unset($s['runs'][$asked], $s['runs'][$failed]);

        return $s;
    }],
    'trimmed: the failed run gone' => [function (array $s, string $asked, string $failed): array {
        unset($s['runs'][$failed]);

        return $s;
    }],
    'removed failed mark' => [function (array $s, string $asked, string $failed): array {
        unset($s['runs'][$failed]['ended']);

        return $s;
    }],
    // Q1
    'pre-upgrade rows: no ended or resolves anywhere' => [function (array $s, string $asked, string $failed): array {
        foreach ($s['runs'] as $id => $entry) {
            unset($s['runs'][$id]['ended'], $s['runs'][$id]['resolves']);
        }

        return $s;
    }],
]);

it('never runs an approval once the failed run id is begun again (Q3)', function (): void {
    ['failed' => $failed] = failedRunState();
    // A stored step names the failed run: its id is never begun again, so
    // its record keeps its marks.
    expect(fn () => revokedChild()->beginRun($failed, 'policy_child', 'openai', 'gpt-4o'))
        ->toThrow(RunNotPermitted::class, 'run_id_taken')
        ->and(failedRunRecord()[$failed] ?? [])->toMatchArray(['ended' => 'failed']);

    failedRunContinue();

    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0]);
});

it('still resumes a legacy parked run that never had a run record', function (bool $dropAll): void {
    ['threw' => $threw] = refusedStepResume([null], [], false, function () use ($dropAll): void {
        $asked = revokedChild()->run()['id'] ?? null;
        expect($asked)->toBeString();
        // Written before the run record and the park mark existed.
        parkedStepPayload(fn (array $payload): array => array_diff_key($payload, [Thread::PARK_MARK => true, Thread::UNSUPPLIED_AT_PARK => true]));
        failedRunRecord(function (array $s) use ($asked, $dropAll): ?array {
            if ($dropAll) {
                return null;
            }
            unset($s['runs'][$asked]);

            return $s;
        });
    });

    expect($threw)->toBeNull()
        ->and($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 1, 'charlie' => 1, 'delta' => 1]);
})->with(['its own entry missing' => false, 'no record at all' => true]);

it('refuses a parked run that never had a run record once the run resuming it does not continue it', function (): void {
    ['asked' => $asked, 'failed' => $failed] = failedRunState(0, function (string $asked): void {
        // A legacy step: written before the park mark existed.
        parkedStepPayload(fn (array $payload): array => array_diff_key($payload, [Thread::PARK_MARK => true, Thread::UNSUPPLIED_AT_PARK => true]));
        failedRunRecord(function (array $s) use ($asked): array {
            unset($s['runs'][$asked]);

            return $s;
        });
    });
    failedRunRecord(function (array $s) use ($asked, $failed): array {
        unset($s['runs'][$asked], $s['runs'][$failed]);

        return $s;
    });

    failedRunContinue();

    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        ->and(failedRunLastResults()['charlie'] ?? null)->toBe(AgentRuntime::UNACCOUNTED_APPROVAL);
});

it('emits no tool_denied for a call it ends as approved into a failed run', function (): void {
    failedRunState();

    $denied = failedRunContinue();

    // Pinned for the ports: the call reads FAILED_RUN_APPROVAL, and no
    // tool_denied is emitted for it.
    expect(failedRunLastResults()['charlie'] ?? null)->toBe(AgentRuntime::FAILED_RUN_APPROVAL)
        ->and(failedRunLastResults()['delta'] ?? null)->toBe(AgentRuntime::FAILED_RUN_APPROVAL)
        ->and($denied)->toBe([]);
});

it('keeps the pinned runs bounded however many failed resumes follow', function (): void {
    ['asked' => $asked, 'failed' => $failed] = failedRunState(25);
    $runs = failedRunRecord();
    $resolvers = array_keys(array_filter($runs, fn (mixed $e): bool => is_array($e) && isset($e['resolves'])));

    // Refused resumes never become resolvers: the asking run and the one run
    // that took its approvals up are all that outlive the newest twenty.
    expect($resolvers)->toBe([$failed])
        ->and(count($runs))->toBeLessThanOrEqual(22)
        ->and($runs)->toHaveKey($asked);
});

it('keeps ONE pinned failed resolver per parked run under a forged flood (Q5)', function (): void {
    ['asked' => $asked] = failedRunState();
    for ($i = 0; $i < 100; $i++) {
        revokedChild()->beginRun('forge_'.$i, 'policy_child', 'openai', 'gpt-4o');
        revokedChild()->failRun('forge_'.$i, 'x');
        revokedChild()->rememberResolving('forge_'.$i, $asked);
    }
    revokedChild()->beginRun('run_after_forge', 'policy_child', 'openai', 'gpt-4o');
    $runs = failedRunRecord();
    $failedResolvers = array_filter($runs, fn (mixed $e): bool => is_array($e) && ($e['ended'] ?? null) === 'failed' && isset($e['resolves']));
    $old = array_filter($runs, fn (mixed $e, string $id): bool => ! str_starts_with($id, 'forge_') && $id !== 'run_after_forge', ARRAY_FILTER_USE_BOTH);

    // The newest twenty, the parked asking run, and one pinned resolver.
    expect(count($runs))->toBeLessThanOrEqual(22)
        ->and($runs)->toHaveKey($asked)
        ->and(count($failedResolvers))->toBeLessThanOrEqual(21)
        ->and(array_keys($old))->toBe([$asked]);
});

it('ends a top-level approval with a run that failed resolving it (Q7)', function (): void {
    $names = ['alpha', 'bravo', 'charlie', 'delta'];
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.top', ['tools' => $names, 'requires_approval' => $names, 'max_steps' => 30]);
    $GLOBALS['throwingRun'] = ['handlers' => array_fill_keys($names, 0), 'requests' => 0, 'boom' => true];
    foreach ($names as $name) {
        $tool = (new Tool)->as($name)->for('An inert probe.')->using(function () use ($name): string {
            $GLOBALS['throwingRun']['handlers'][$name]++;
            if ($name === 'bravo' && $GLOBALS['throwingRun']['boom']) {
                throw new RuntimeException('bravo exploded');
            }

            return 'ran:'.$name;
        });
        if ($name === 'bravo') {
            $tool->withoutErrorHandling();
        }
        app(ToolRegistry::class)->register($tool);
    }
    Http::fake(function () use ($names) {
        return ++$GLOBALS['throwingRun']['requests'] === 1 ? Http::response(revokedCalls($names))
            : Http::response((string) file_get_contents(__DIR__.'/Fixtures/openai/text-reply.json'));
    });
    $session = app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Ada']))->session('top')->usingMode('top');
    $session->send('go');
    try {
        $session->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $session->thread()->pendingApprovalIds()));
    } catch (Throwable) {
        // bravo throws: the resuming run ends failed.
    }
    $GLOBALS['throwingRun']['boom'] = false;
    try {
        $session->send('');
    } catch (Throwable) {
        // Whatever it says, nothing approved into the failed run may run.
    }

    // A behaviour change: before approvals into a failed run were refused, the
    // continue ran charlie and delta.
    expect($GLOBALS['throwingRun']['handlers'])->toBe(['alpha' => 1, 'bravo' => 1, 'charlie' => 0, 'delta' => 0])
        ->and(failedRunLastResults($session)['charlie'] ?? null)->toBe(AgentRuntime::FAILED_RUN_APPROVAL)
        ->and(failedRunLastResults($session)['delta'] ?? null)->toBe(AgentRuntime::FAILED_RUN_APPROVAL);
});

/*
| The park mark. The run's own park carries a fresh mark in its step row and
| in the parking run's durable record. A step this build parked resumes only
| when the asking run's record carries the same mark.
*/

/** Edit the payload of the child's paused step row in place. */
function parkedStepPayload(Closure $edit, ?Session $session = null): void
{
    $thread = ($session ?? revokedChild())->thread();
    foreach ($thread->storedMessages()->get()->sortByDesc('position') as $row) {
        if (is_array($row->payload) && array_key_exists('tool_approval_requests', $row->payload) && $row->payload['tool_approval_requests'] !== []) {
            DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($edit($row->payload))]);

            return;
        }
    }
    throw new LogicException('No parked step row.');
}

/** The paused step's stored payload and harness flag. */
function parkedStepRow(Session $session): array
{
    foreach ($session->thread()->storedMessages()->get()->sortByDesc('position') as $row) {
        if (is_array($row->payload) && ($row->payload['tool_approval_requests'] ?? []) !== []) {
            return ['payload' => $row->payload, 'run_id' => $row->run_id, 'harness' => (bool) $row->harness_written];
        }
    }

    return [];
}

/** That a session's paused step carries a mark, and its parking run's record the same one. */
function parkedStepAssertMarked(Session $session): void
{
    $step = parkedStepRow($session);
    $mark = $step['payload'][Thread::PARK_MARK] ?? null;
    $row = DB::table('harness_session_state')->where('key', $session->key().':run-trees')->first();
    $runs = $row === null ? [] : (json_decode((string) $row->payload, true)['runs'] ?? []);

    expect($step['harness'] ?? null)->toBeTrue()
        ->and($mark)->toBeString()->and(strlen((string) $mark))->toBe(32)
        ->and($runs[$step['run_id']]['park_mark'] ?? null)->toBe($mark);
}

it('R5b: never runs a consumed approval after the record is lost and the asking run id is begun again', function (): void {
    ['asked' => $asked] = failedRunState();
    failedRunRecord(fn (array $s): ?array => null);

    // (b) A run id a stored step names is never begun again.
    expect(fn () => revokedChild()->beginRun($asked, 'policy_child', 'openai', 'gpt-4o'))
        ->toThrow(RunNotPermitted::class, 'run_id_taken');

    failedRunContinue();

    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0]);
});

it('R5b: never runs a consumed approval from an asking-run record recreated without its park mark', function (Closure $recreate): void {
    ['asked' => $asked] = failedRunState();
    // The store loses the record, and something writes the asking run's
    // entry back without the step's mark.
    failedRunRecord(fn (array $s): array => ['seq' => 1, 'runs' => [$asked => $recreate()]]);

    failedRunContinue();

    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        ->and(failedRunLastResults()['charlie'] ?? null)->toBe(AgentRuntime::UNACCOUNTED_APPROVAL);
})->with([
    'bare entry' => [fn (): array => ['tree' => 'none', 'depth' => 0, 'seq' => 1]],
    'another mark' => [fn (): array => ['tree' => 'none', 'depth' => 0, 'seq' => 1, 'park_mark' => str_repeat('0', 32)]],
]);

it('R5b: never recreates a lost asking-run record from the step mark', function (): void {
    ['asked' => $asked] = failedRunState();
    $mark = parkedStepRow(revokedChild())['payload'][Thread::PARK_MARK] ?? null;
    expect($mark)->toBeString();
    failedRunRecord(fn (array $s): ?array => null);

    revokedChild()->rememberParkMark($asked, (string) $mark, str_repeat('0', 64));
    expect(failedRunRecord())->not->toHaveKey($asked);

    failedRunContinue();

    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 1, 'bravo' => 0, 'charlie' => 0, 'delta' => 0]);
});

it('refuses a step this build parked whose mark was removed, even with its record intact', function (): void {
    ['threw' => $threw] = refusedStepResume([null], [], false, function (): void {
        parkedStepPayload(function (array $payload): array {
            unset($payload[Thread::PARK_MARK]);

            return $payload;
        });
    });

    // Stamped by this build but unmarked: never read as legacy.
    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        ->and(failedRunLastResults()['alpha'] ?? null)->toBe(AgentRuntime::UNACCOUNTED_APPROVAL);
});

it('refuses a step this build parked once the asking run lost its record, even when the resume continues it', function (): void {
    refusedStepResume([null], [], false, function (): void {
        $asked = revokedChild()->run()['id'] ?? null;
        failedRunRecord(function (array $s) use ($asked): array {
            unset($s['runs'][$asked]);

            return $s;
        });
    });

    expect($GLOBALS['refusedStep']['handlers'])->toBe(['alpha' => 0, 'bravo' => 0, 'charlie' => 0, 'delta' => 0])
        ->and(failedRunLastResults()['alpha'] ?? null)->toBe(AgentRuntime::UNACCOUNTED_APPROVAL);
});

/*
| Invariant: EVERY park the runtime writes carries the mark, in the step row
| and in the parking run's record. If one path did not, "no mark" would become
| normal.
*/
it('writes the park mark on every park path', function (string $path): void {
    if ($path === 'subagent child') {
        // The child parks; its resume's own model step parks again.
        refusedStepResume([['bravo']], [], false, fn () => parkedStepAssertMarked(revokedChild()));
        expect(revokedChild()->thread()->pendingApprovalIds())->toHaveCount(1);
        parkedStepAssertMarked(revokedChild());

        return;
    }
    $names = ['alpha', 'bravo'];
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.top', ['tools' => $names, 'requires_approval' => $names, 'max_steps' => 30]);
    foreach ($names as $name) {
        app(ToolRegistry::class)->register((new Tool)->as($name)->for('An inert probe.')->using(fn (): string => 'ran:'.$name));
    }
    $GLOBALS['parkCount'] = 0;
    // Request 1 asks alpha and bravo; a resume's next request asks again.
    Http::fake(function () use ($names, $path) {
        $n = ++$GLOBALS['parkCount'];

        // A host step's continuation is offered only its approved tool (R17).
        return Http::response(match (true) {
            $path === 'host-step park' => revokedCalls(['alpha'], '_'.$n),
            $n === 1 => revokedCalls($names),
            default => revokedCalls(['bravo'], '_'.$n),
        });
    });
    $session = app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Ada']))->session('top')->usingMode('top');

    if ($path === 'host-step park') {
        // A host step with a pending approval: the runtime's resume parks again.
        $session->thread()->record([
            new UserMessage('hi'),
            new AssistantMessage('', [new ToolCall('call_h', 'alpha', [])], [], [new ToolApprovalRequest('apr_h', 'call_h')]),
        ], null, $names);
        $session->decide([new ToolApprovalResponse('apr_h', true)]);
        expect($session->thread()->pendingApprovalIds())->toHaveCount(1);
        parkedStepAssertMarked($session);

        return;
    }

    $session->send('go');
    parkedStepAssertMarked($session);
    if ($path === 're-park after partial decisions') {
        $first = $session->thread()->pendingApprovalIds()[0];
        // One of the two decided: the resume answers the other, and its own
        // model step parks again, under the resuming run.
        $session->decide([new ToolApprovalResponse($first, true)]);
        expect($session->thread()->pendingApprovalIds())->toHaveCount(1);
        parkedStepAssertMarked($session);
    }
})->with(['runtime park', 'host-step park', 'subagent child', 're-park after partial decisions']);

it('a host-written step carries no park mark, and a host cannot give it one', function (): void {
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    $session = app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Ada']))->session('top');
    $session->thread()->record([
        new UserMessage('hi'),
        new AssistantMessage('', [new ToolCall('call_h', 'alpha', [])],
            [Thread::PARK_MARK => str_repeat('f', 32)], [new ToolApprovalRequest('apr_h', 'call_h')]),
    ], 'run_'.str_repeat('1', 24));

    $step = parkedStepRow($session);
    expect($step['harness'])->toBeFalse()
        ->and($session->thread()->stepParkMark((int) $session->thread()->storedMessages()->max('position')))->toBeNull();
});
