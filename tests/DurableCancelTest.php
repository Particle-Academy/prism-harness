<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Events\PendingToolSettled;
use Prism\Harness\Events\RunCancelled;
use Prism\Harness\Events\RunCancelRequested;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\RunResumed;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Events\WorkflowBudgetExhausted;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Flow\WorkflowBudgets;
use Prism\Harness\Models\Thread;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Tools\CancelGuardedTool;
use Prism\Harness\Tools\PendingTool;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Tool;
use Prism\Prism\Tools\LaravelMcpTool;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;
use Tests\Support\G360;

// G-285: a durable, cross-process cancel. Every test drives the public
// session API over Prism's real OpenAI handler on faked HTTP, with stray
// requests refused before the first one. The run executes in the "worker"
// session; the cancel comes from a "web" session built on SEPARATE store
// instances over the same database, as a web request stopping a queued run
// would: nothing in memory is shared between the two.

beforeEach(function (): void {
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);

    $this->ran = ['search' => 0, 'weather' => 0];
    /** @var array<string, Closure(): void> */
    $this->during = [];
    $ran = &$this->ran;
    $during = &$this->during;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('search')->for('Search.')->withStringParameter('query', 'Query')
            ->using(function (string $query) use (&$ran, &$during): string {
                $ran['search']++;
                if (isset($during['search'])) {
                    ($during['search'])();
                }

                return 'Found it';
            }),
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran['weather']++;

                return 'Sunny';
            }),
    ]);

    $this->events = [];
    $events = &$this->events;
    Event::listen([RunCancelRequested::class, RunCancelled::class, RunFinished::class, RunFailed::class, WorkflowBudgetExhausted::class],
        function (object $event) use (&$events): void {
            $events[] = $event;
        });
});

/** The queue worker's session: the one that runs. */
function g285Worker(string $name = 'Ada'): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => $name]))->session('chat');
}

/** Another process's session for the same address: its own store instances, nothing cached. */
function g285Web(string $name = 'Ada', bool $runtime = true): Session
{
    return new Session(Participant::query()->firstOrCreate(['name' => $name]), 'chat',
        new DatabaseSessionStore(DB::connection()), new DatabaseSessionStore(DB::connection()),
        runtime: $runtime ? app(AgentRuntime::class) : null);
}

/** The subagent child's session as another process reads it. */
function g285ChildWeb(string $name = 'Ada'): Session
{
    return new Session(Participant::query()->firstOrCreate(['name' => $name]), 'chat::sub::run_op',
        new DatabaseSessionStore(DB::connection()), new DatabaseSessionStore(DB::connection()),
        runtime: app(AgentRuntime::class));
}

/** Red by assertion on a build without G-285, rather than by a missing method. */
function g285Cancel(Session $session, string $runId): CancelOutcome
{
    expect(method_exists($session, 'cancel'))->toBeTrue('Session::cancel() is G-285');

    return $session->cancel($runId);
}

/** The run id as another process reads it: from the store, never from the worker's memory. */
function g285RunId(string $name = 'Ada'): string
{
    $id = g285Web($name)->run()['id'] ?? null;
    expect($id)->toBeString();

    return $id;
}

/** @return list<string> */
function g285EventNames(array $events): array
{
    return array_map(fn (object $event): string => class_basename($event), $events);
}

/** Run the worker's turn on a path, returning the refusal it ended with (or null). */
function g285Turn(string $path, string $prompt = 'go'): ?RunNotPermitted
{
    try {
        match ($path) {
            'send' => g285Worker()->send($prompt),
            'streamSteps' => iterator_to_array(g285Worker()->streamSteps($prompt), false),
            'stream' => iterator_to_array(g285Worker()->stream($prompt), false),
        };
    } catch (RunNotPermitted $refused) {
        return $refused;
    }

    return null;
}

it('stops a run from another process at the next tool, and lets the running tool finish', function (string $path): void {
    $outcome = null;
    $this->during['search'] = function () use (&$outcome): void {
        $outcome = g285Cancel(g285Web(), g285RunId());
    };
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    G360::text('This step must never be asked for.');

    $refused = g285Turn($path);

    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and($refused?->code())->toBe('run_cancelled')
        // The in-flight call finished; the next call in the same step did not run.
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0])
        // And no next model step was requested.
        ->and(Http::recorded())->toHaveCount(1)
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        ->and(G360::threadText())->toContain('Not run: the run was cancelled.')
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled']);
    [$requested, $cancelled] = $this->events;
    expect($requested->runId)->toBe($cancelled->runId)
        ->and($requested->runId)->toBe(g285Web()->run()['id'])
        ->and($requested->rootRunId)->toBe($requested->runId)
        ->and($requested->sessionKey)->toBe(g285Web()->key())
        ->and($requested->state)->toBe('running');
})->with(['send', 'streamSteps', 'stream']);

it('stops between steps when the cancel lands while the model is thinking', function (string $path): void {
    $outcome = null;
    G360::$onRequest = function (int $request) use (&$outcome): void {
        if ($request === 1) {
            $outcome = g285Cancel(g285Web(), g285RunId());
        }
    };
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    G360::text('This step must never be asked for.');

    $refused = g285Turn($path);

    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and($refused?->code())->toBe('run_cancelled')
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 0])
        ->and(Http::recorded())->toHaveCount(1)
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled']);
})->with(['send', 'streamSteps', 'stream']);

it('ends a run cancelled when the cancel races its last step', function (string $path): void {
    $outcome = null;
    G360::$onRequest = function (int $request) use (&$outcome): void {
        if ($request === 2) {
            $outcome = g285Cancel(g285Web(), g285RunId());
        }
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('All done.');

    $refused = g285Turn($path);

    // A cancel that returned ok is never followed by a run that reads completed.
    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        // The STORED record says so, not only the read of it.
        ->and(g285Web()->state()['run']['status'])->toBe('cancelled')
        ->and(Http::recorded())->toHaveCount(2)
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled']);
    if ($path === 'send') {
        // The non-streamed last step had already been asked for, so its answer is kept.
        expect($refused?->code())->toBe('run_cancelled')
            ->and(g285Web()->state()['run']['ended_as'])->toBe('completed')
            ->and(G360::threadText())->toContain('All done.');
    } else {
        // A streamed last step reads the flag between chunks (G-430) and stops
        // before its text is complete: none of it is recorded, the run ends
        // cancelled, and what it had delivered is on the refusal.
        expect($refused?->code())->toBe('run_cancelled')
            ->and(G360::threadText())->not->toContain('All done.');
    }
})->with(['send', 'streamSteps', 'stream']);

it('keeps the executed tool call when a streamed step is cancelled during a tool slower than the cancel poll', function (string $path): void {
    $now = 0.0;
    StreamDeadline::useClock(function () use (&$now): float {
        return $now;
    });
    $outcome = null;
    $this->during['search'] = function () use (&$outcome, &$now): void {
        $outcome = g285Cancel(g285Web(), g285RunId());
        // The tool took a second: well past the 250 ms poll (G-430).
        $now += 1.0;
    };
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    G360::text('This step must never be asked for.');

    try {
        $refused = g285Turn($path);
    } finally {
        StreamDeadline::useClock(null);
    }

    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and($refused?->code())->toBe('run_cancelled')
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        ->and(G360::threadText())->toContain('Found it')
        ->and(G360::threadText())->toContain('Not run: the run was cancelled.')
        ->and(Http::recorded())->toHaveCount(1);
})->with(['send', 'streamSteps', 'stream']);

it('refuses to cancel another session’s run, and that run is untouched', function (): void {
    // Bob has a session, and a run of his own, so an id that is not his
    // reads as what it is: not one of his runs.
    G360::text('Bob is done.');
    g285Worker('Bob')->send('mine');
    $this->events = [];
    $outcome = [];
    $this->during['search'] = function () use (&$outcome): void {
        $outcome[] = g285Cancel(g285Web('Bob'), g285RunId('Ada'));
        // A session with no run at all touches nothing either.
        $outcome[] = g285Cancel(g285Web('Cy'), g285RunId('Ada'));
    };
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    G360::text('Both done.');

    expect(g285Turn('send'))->toBeNull()
        ->and($outcome)->toBe([CancelOutcome::Refused, CancelOutcome::NoTurn])
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 1])
        ->and(g285Web('Ada')->run()['status'])->toBe('completed')
        ->and(g285Web('Bob')->run()['status'])->toBe('completed')
        ->and(g285EventNames($this->events))->toBe(['RunFinished']);
});

it('refuses a forged or malformed run id, whatever the session holds', function (): void {
    $outcome = [];
    $this->during['search'] = function () use (&$outcome): void {
        $real = g285RunId();
        foreach (['run_'.bin2hex(random_bytes(12)), '', 'run_', '../'.$real, strtoupper($real), $real."\n", $real.' ', ' '.$real] as $forged) {
            $outcome[] = g285Cancel(g285Web(), $forged);
        }
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('Done.');

    expect(g285Turn('send'))->toBeNull()
        ->and(array_unique(array_map(fn (CancelOutcome $o): string => $o->value, $outcome)))->toBe(['refused'])
        ->and($outcome)->toHaveCount(8)
        ->and(g285Web()->run()['status'])->toBe('completed')
        ->and(g285EventNames($this->events))->toBe(['RunFinished']);
});

it('answers no-turn, not-running and unsupported without changing anything', function (): void {
    expect(g285Cancel(g285Web(), 'run_'.bin2hex(random_bytes(12))))->toBe(CancelOutcome::NoTurn);

    G360::text('First.');
    G360::text('Second.');
    g285Worker()->send('one');
    $first = g285RunId();
    g285Worker()->send('two');
    $second = g285RunId();

    expect(g285Cancel(g285Web(), $second))->toBe(CancelOutcome::NotRunning)
        // An earlier run of this session is its own, and over.
        ->and(g285Cancel(g285Web(), $first))->toBe(CancelOutcome::NotRunning)
        ->and(g285Cancel(g285Web(runtime: false), $second))->toBe(CancelOutcome::Unsupported)
        ->and(g285Web()->run()['status'])->toBe('completed')
        ->and(g285EventNames($this->events))->toBe(['RunFinished', 'RunFinished']);
});

it('cancels twice harmlessly: one request event, one end, and then not-running', function (): void {
    $outcome = [];
    $this->during['search'] = function () use (&$outcome): void {
        $outcome[] = g285Cancel(g285Web(), g285RunId());
        $outcome[] = g285Cancel(g285Web(), g285RunId());
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('Never.');

    expect(g285Turn('send')?->code())->toBe('run_cancelled')
        ->and($outcome)->toBe([CancelOutcome::Ok, CancelOutcome::Ok])
        ->and(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::NotRunning)
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled']);
});

it('settles a run parked on an approval as cancelled, and it never resumes', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $pending = g285Worker()->send('go')->pendingApprovals()[0];
    $runId = g285RunId();
    expect(g285Web()->approvalStatus($pending->approvalId))->toBe('pending');
    $this->events = [];

    expect(g285Cancel(g285Web(), $runId))->toBe(CancelOutcome::Ok)
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled'])
        ->and($this->events[0]->state)->toBe('parked')
        ->and(g285Web()->approvalStatus($pending->approvalId))->toBe('cancelled')
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        // Why it ended, as for a run a cancel stopped while running.
        ->and(g285Web()->run()['failure'] ?? null)->toBe('cancelled')
        ->and(g285Cancel(g285Web(), $runId))->toBe(CancelOutcome::NotRunning);

    $requests = count(Http::recorded());
    G360::text('A resumed run must never be asked for.');
    $tries = [
        fn () => g285Worker()->approve($pending->approvalId),
        fn () => g285Worker()->deny($pending->approvalId),
        fn () => g285Worker()->decide([new ToolApprovalResponse($pending->approvalId, true)]),
        fn () => iterator_to_array(g285Worker()->streamDecision([new ToolApprovalResponse($pending->approvalId, true)]), false),
    ];
    foreach ($tries as $try) {
        expect($try)->toThrow(ApprovalNotPending::class);
    }
    expect(fn () => g285Worker()->send(''))->toThrow(RunNotPermitted::class, 'run_cancelled')
        ->and(fn () => iterator_to_array(g285Worker()->streamSteps(''), false))->toThrow(RunNotPermitted::class, 'run_cancelled')
        ->and(Http::recorded())->toHaveCount($requests)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(g285Web()->approvalStatus($pending->approvalId))->toBe('cancelled');
});

it('stops the whole run tree when the root is cancelled during a subagent', function (): void {
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['search'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    $outcome = null;
    $this->during['search'] = function () use (&$outcome): void {
        // The person stops the ROOT run, from another process, while the child works.
        $outcome = g285Cancel(g285Web(), g285RunId());
    };
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['search', ['query' => 'billing']]]);
    G360::text('Never asked for.');

    expect(g285Turn('send')?->code())->toBe('run_cancelled')
        ->and($outcome)->toBe(CancelOutcome::Ok)
        ->and($this->ran['search'])->toBe(1)
        // Parent step, child step; neither took another.
        ->and(Http::recorded())->toHaveCount(2)
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled', 'RunCancelled']);
    // The child ended cancelled too, under its own id, in the root's tree.
    $child = $this->events[1];
    expect($child->runId)->not->toBe($this->events[2]->runId)
        ->and($child->rootRunId)->toBe($this->events[2]->runId)
        ->and($child->parentRunId)->toBe($this->events[2]->runId);
});

it('blocks a plan whose step turn was cancelled, and the next advance runs nothing', function (): void {
    config()->set('prism-harness.agent.modes.chat.plans', true);
    config()->set('prism-harness.plans.enabled', true);
    G360::calls([['plan_draft', ['goal' => 'Plan the trip', 'steps' => G360::steps(2)]]]);
    $pending = g285Worker()->send('Plan the trip')->pendingApprovals()[0];
    G360::text('Plan approved.');
    g285Worker()->approve($pending->approvalId);
    expect(g285Worker()->plan()->current()?->toArray()['status'])->toBe('active');

    $outcome = null;
    $asked = count(Http::recorded()) + 1;
    G360::$onRequest = function (int $request) use (&$outcome, $asked): void {
        if ($request === $asked) {
            $outcome = g285Cancel(g285Web(), g285RunId());
        }
    };
    G360::calls([['plan_complete_step', ['summary' => 'Booked the flight']]]);
    G360::text('Never asked for.');

    $advanced = g285Worker()->plan()->advance();
    $plan = g285Worker()->plan()->current()?->toArray() ?? [];

    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and($advanced->status)->toBe('blocked')
        ->and($advanced->reason)->toBe('run_cancelled')
        ->and($plan['status'])->toBe('blocked')
        ->and($plan['blockedReason'])->toBe('run_cancelled')
        ->and($plan['steps'][0]['state'])->toBe('todo')
        ->and(Http::recorded())->toHaveCount($asked);

    // Blocked plans do not advance: nothing runs until the host resumes it.
    $again = g285Worker()->plan()->advance();
    expect($again->ran())->toBeFalse()
        ->and($again->planStatus)->toBe('blocked')
        ->and(Http::recorded())->toHaveCount($asked);
});

it('stops the workflow a cancelled agent node belongs to, for every later process', function (): void {
    $budget = app(WorkflowBudgets::class)->open('g285-workflow');
    G360::$onRequest = function (int $request): void {
        if ($request === 1) {
            g285Cancel(g285Web(), g285RunId());
        }
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('Never asked for.');

    expect(fn () => g285Worker()->send('go', context: $budget->nodeContext()))->toThrow(RunNotPermitted::class, 'run_cancelled');

    // Another worker opens the same workflow run: it is cancelled there too.
    app()->forgetInstance(WorkflowBudgets::class);
    $elsewhere = app(WorkflowBudgets::class)->open('g285-workflow');
    expect(fn () => $elsewhere->assertAvailable())->toThrow(RunNotPermitted::class, 'run_cancelled')
        ->and($elsewhere->context()->ledger->cancelRequested())->toBeTrue()
        ->and($this->ran['search'])->toBe(0)
        ->and(Http::recorded())->toHaveCount(1)
        // A cancel is never reported as a spent budget.
        ->and(g285EventNames($this->events))->not->toContain('WorkflowBudgetExhausted');
});

it('keeps the tool call it guards identical in every other respect', function (): void {
    $thread = Thread::query()->count();
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    G360::text('Both done.');

    expect(g285Turn('send'))->toBeNull()
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 1])
        ->and(G360::outputs())->toBe(['call_g360_1' => 'Found it', 'call_g360_2' => 'Sunny'])
        ->and(Thread::query()->count())->toBe($thread + 1);
});

it('guards a plain tool, and leaves alone the tools a copy would change', function (): void {
    $cancelled = false;
    $plain = (new Tool)->as('plain')->for('Plain.')->using(fn (): string => 'ran');
    $guarded = CancelGuardedTool::guard($plain, function () use (&$cancelled): bool {
        return $cancelled;
    }, null);

    expect($guarded)->toBeInstanceOf(CancelGuardedTool::class)
        ->and($guarded->name())->toBe('plain')
        ->and($guarded->handle())->toBe('ran');
    $cancelled = true;
    expect($guarded->handle())->toBe(CancelGuardedTool::REFUSAL);

    // Core filters Laravel MCP tools by class; a copy would slip past it.
    $mcp = (new ReflectionClass(LaravelMcpTool::class))->newInstanceWithoutConstructor();
    $concurrent = (new Tool)->as('together')->for('Concurrent.')->using(fn (): string => 'ran')->concurrent();
    $overriding = new class extends Tool
    {
        public function name(): string
        {
            return 'mine';
        }
    };
    // A subclass with properties of its own: copying them would create
    // dynamic properties, which PHP deprecates.
    $stateful = new class extends Tool
    {
        public string $extra = 'x';

        protected string $inner = 'y';
    };
    $stateful->as('stateful')->for('Stateful.')->using(fn (): string => 'ran');
    foreach ([$mcp, $concurrent, $overriding, $stateful] as $tool) {
        expect(CancelGuardedTool::guard($tool, fn (): bool => true, null))->toBe($tool);
    }
});

// A subagent child parked on an approval when its tree is cancelled is
// cancelled with the tree: the person stopped the whole tree, so the child's
// approval can no longer be answered and nothing more of it runs.
it('cancels a subagent child parked on an approval when its run tree is cancelled', function (): void {
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', ['search']);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    $outcome = null;
    $this->during['search'] = function () use (&$outcome): void {
        $outcome = g285Cancel(g285Web(), g285RunId());
    };
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    G360::calls([['search', ['query' => 'billing']]]);
    G360::text('Never asked for.');

    expect(g285Turn('send')?->code())->toBe('run_cancelled')
        ->and($outcome)->toBe(CancelOutcome::Ok);
    $child = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::run_op');
    $pending = $child->thread()->pendingApprovalIds();
    expect($pending)->toHaveCount(1)
        ->and($child->approvalStatus($pending[0]))->toBe('cancelled');
    // The child's own run reads cancelled, from another process too, and
    // says why (R5): the tree's cancel reached a run no process was running.
    $childRunId = $child->run()['id'] ?? null;
    expect($childRunId)->toBeString();
    $read = g285ChildWeb()->run();
    expect($read['id'] ?? null)->toBe($childRunId)
        ->and($read['status'] ?? null)->toBe('cancelled')
        ->and($read['failure'] ?? null)->toBe('cancelled');

    $requests = count(Http::recorded());
    $ran = $this->ran;
    G360::text('A cancelled child must never be asked for.');
    expect(fn () => $child->approve($pending[0]))->toThrow(ApprovalNotPending::class)
        ->and(fn () => $child->send(''))->toThrow(RunNotPermitted::class, 'run_cancelled')
        ->and(fn () => $child->send('Carry on'))->toThrow(RunNotPermitted::class, 'run_cancelled')
        ->and(Http::recorded())->toHaveCount($requests)
        // No tool of the tree runs again: none at all after the cancel.
        ->and($this->ran)->toBe($ran)
        ->and($this->ran['weather'])->toBe(0)
        ->and(g285ChildWeb()->run()['status'] ?? null)->toBe('cancelled');
});

// G-502 (open): a run-tree cancel does not yet announce RunCancelled for a
// member run parked in ANOTHER session that nothing touches afterwards. Its
// status reads cancelled (above); the event is the gap. Kept here, skipped,
// so the gap stays visible until G-502 lands and this is unskipped.
it('announces RunCancelled exactly once for a subagent child parked on an approval when its run tree is cancelled', function (): void {
    $this->markTestSkipped('G-502: a run-tree cancel does not yet emit RunCancelled for member runs in other sessions that nothing touches; their status reads cancelled.');

    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', ['search']);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    $this->during['search'] = function (): void {
        g285Cancel(g285Web(), g285RunId());
    };
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    G360::calls([['search', ['query' => 'billing']]]);
    G360::text('Never asked for.');
    g285Turn('send');

    $childRunId = g285ChildWeb()->run()['id'] ?? null;
    $cancelled = array_values(array_filter($this->events,
        fn (object $event): bool => $event instanceof RunCancelled && $event->runId === $childRunId));
    expect($cancelled)->toHaveCount(1);
});

// A plan step held on an approval whose run a person then cancels is blocked
// with run_cancelled, the step back at todo, instead of waiting on an
// approval nobody can answer; resume() starts it again.
it('blocks a plan whose step is held on an approval of a cancelled run', function (): void {
    config()->set('prism-harness.agent.modes.chat.plans', true);
    config()->set('prism-harness.plans.enabled', true);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['plan_draft', ['goal' => 'Plan the trip', 'steps' => G360::steps(2)]]]);
    $pending = g285Worker()->send('Plan the trip')->pendingApprovals()[0];
    G360::text('Plan approved.');
    g285Worker()->approve($pending->approvalId);

    G360::calls([['weather', ['city' => 'Detroit']]]);
    $held = g285Worker()->plan()->advance();
    $plan = g285Worker()->plan()->current()?->toArray() ?? [];
    expect($plan['steps'][0]['state'])->toBe('held');

    expect(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::Ok);
    $requests = count(Http::recorded());
    $advanced = g285Worker()->plan()->advance();
    $plan = g285Worker()->plan()->current()?->toArray() ?? [];

    expect($advanced->status)->toBe('blocked')
        ->and($advanced->reason)->toBe('run_cancelled')
        ->and($plan['status'])->toBe('blocked')
        ->and($plan['blockedReason'])->toBe('run_cancelled')
        ->and($plan['steps'][0]['state'])->toBe('todo')
        ->and($plan['steps'][0]['approvalIds'])->toBe([])
        ->and(Http::recorded())->toHaveCount($requests)
        ->and($this->ran['weather'])->toBe(0);
});

// A cancel made on a subagent child stops the whole tree, so a root parked on
// its own approval reads cancelled too, and approving it runs nothing.
it('cancels a parked root when a child of its tree is cancelled', function (): void {
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', ['search']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search']);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    G360::calls([['search', ['query' => 'billing']]]);
    $root = g285Worker()->send('go')->pendingApprovals()[0];
    $child = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::run_op');
    $childRun = $child->run()['id'] ?? null;
    expect($childRun)->toBeString()
        ->and($child->thread()->pendingApprovalIds())->toHaveCount(1);

    expect(g285Cancel($child, $childRun))->toBe(CancelOutcome::Ok);
    $requests = count(Http::recorded());
    G360::text('A cancelled root must never be asked for.');

    expect(g285Web()->approvalStatus($root->approvalId))->toBe('cancelled')
        ->and(fn () => g285Worker()->approve($root->approvalId))->toThrow(ApprovalNotPending::class)
        ->and(Http::recorded())->toHaveCount($requests)
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 0]);
});

// A child the runner starts again under a run tree the host built keeps the
// tree it saved before, but a cancel of its run there belongs to the host's
// tree: the tree it saved before is not marked.
it('does not mark the tree a child saved before when its run under a host-built tree is cancelled', function (): void {
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['search'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    G360::calls([['run_op', ['task' => 'First']]]);
    G360::text('Child done.');
    G360::text('Parent done.');
    g285Worker()->send('go');
    $child = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::run_op');
    $saved = $child->childTree();
    expect($saved)->not->toBeNull();

    $outcome = null;
    $this->during['search'] = function () use (&$outcome): void {
        $web = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::run_op');
        $outcome = g285Cancel($web, (string) ($web->run()['id'] ?? ''));
    };
    G360::calls([['run_op', ['task' => 'Again']]]);
    G360::calls([['search', ['query' => 'billing']]]);
    G360::text('Parent again.');
    G360::text('Spare.');
    try {
        g285Worker()->send('again', null, [], RunContext::root('host_root', new RunBudget(20)));
    } catch (RunNotPermitted) {
    }

    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and($child->childTree())->toBe($saved)
        ->and(app(RunTrees::class)->treeCancelled($child, $saved))->toBeFalse();
});

// A child resumed outside the runner continues its run tree, and a grandchild
// it starts belongs to that tree too: cancelling the grandchild marks the
// tree, so every other run of it stops.
it('marks the run tree when a grandchild started by a resumed child is cancelled', function (): void {
    config()->set('prism-harness.agent.modes.deep_runner', [
        'system_prompt' => 'You dig.', 'tools' => ['search'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 6,
        'subagents' => ['dig' => ['description' => 'Dig.', 'mode' => 'deep_runner', 'max_steps' => 3]],
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 5],
    ]);
    $participant = Participant::query()->firstOrCreate(['name' => 'Ada']);
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    G360::text('Root done.');
    g285Worker()->send('go');
    $child = app(PrismHarness::class)->for($participant)->session('chat::sub::run_op');
    $tree = $child->childTree();
    $pending = $child->thread()->pendingApprovalIds();
    expect($tree)->not->toBeNull()->and($pending)->toHaveCount(1);

    $outcome = null;
    $this->during['search'] = function () use (&$outcome, $participant): void {
        $grandchild = app(PrismHarness::class)->for($participant)->session('chat::sub::run_op::sub::dig');
        $outcome = g285Cancel($grandchild, (string) ($grandchild->run()['id'] ?? ''));
    };
    G360::calls([['dig', ['task' => 'Dig into billing']]]);
    G360::calls([['search', ['query' => 'billing']]]);
    G360::text('Spare.');
    G360::text('Spare.');
    try {
        $child->approve($pending[0]);
    } catch (RunNotPermitted) {
    }

    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and(app(RunTrees::class)->treeCancelled($child, $tree))->toBeTrue();
});

// The same, with the host answering the child under a run context of its own:
// the child continues its saved tree, and so does the grandchild it starts.
it('marks the run tree when a grandchild of a child resumed under a host context is cancelled', function (): void {
    config()->set('prism-harness.agent.modes.deep_runner', [
        'system_prompt' => 'You dig.', 'tools' => ['search'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 6,
        'subagents' => ['dig' => ['description' => 'Dig.', 'mode' => 'deep_runner', 'max_steps' => 3]],
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 5],
    ]);
    $participant = Participant::query()->firstOrCreate(['name' => 'Ada']);
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    G360::text('Root done.');
    g285Worker()->send('go');
    $child = app(PrismHarness::class)->for($participant)->session('chat::sub::run_op');
    $tree = $child->childTree();
    $pending = $child->thread()->pendingApprovalIds();
    expect($tree)->not->toBeNull()->and($pending)->toHaveCount(1);

    $outcome = null;
    $this->during['search'] = function () use (&$outcome, $participant): void {
        $grandchild = app(PrismHarness::class)->for($participant)->session('chat::sub::run_op::sub::dig');
        $outcome = g285Cancel($grandchild, (string) ($grandchild->run()['id'] ?? ''));
    };
    G360::calls([['dig', ['task' => 'Dig into billing']]]);
    G360::calls([['search', ['query' => 'billing']]]);
    G360::text('Spare.');
    G360::text('Spare.');
    try {
        $child->approve($pending[0], true, null, RunContext::root('host_answer', new RunBudget(100)));
    } catch (RunNotPermitted) {
    }

    $grandchild = app(PrismHarness::class)->for($participant)->session('chat::sub::run_op::sub::dig');

    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and($grandchild->childTree())->toBe($tree)
        ->and(app(RunTrees::class)->treeCancelled($child, $tree))->toBeTrue()
        ->and(g285Web()->run()['status'])->toBe('cancelled');
});

// A host may hand one run context to several sessions. A grandchild belongs to
// the tree of the run it was started from, never to another session's run
// that happens to spend from the same ledger.
it('gives a grandchild the tree of its own parent when a host shares one context between people', function (): void {
    config()->set('prism-harness.agent.modes.deep_runner', [
        'system_prompt' => 'You dig.', 'tools' => [], 'skills' => [], 'max_steps' => 3,
    ]);
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather', 'search'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 6,
        'subagents' => ['dig' => ['description' => 'Dig.', 'mode' => 'deep_runner', 'max_steps' => 3]],
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 5],
    ]);
    $ada = Participant::query()->firstOrCreate(['name' => 'Ada']);
    $bob = Participant::query()->firstOrCreate(['name' => 'Bob']);
    $child = fn (Participant $who, string $scope = 'chat::sub::run_op') => app(PrismHarness::class)->for($who)->session($scope);
    foreach (['Ada', 'Bob'] as $name) {
        G360::calls([['run_op', ['task' => 'Run the Op']]]);
        G360::calls([['weather', ['city' => 'Detroit']]]);
        G360::text('Root done.');
        g285Worker($name)->send('go');
    }
    $adaTree = $child($ada)->childTree();
    $bobTree = $child($bob)->childTree();
    expect($adaTree)->not->toBeNull()->and($bobTree)->not->toBeNull()->and($bobTree)->not->toBe($adaTree);

    $shared = RunContext::root('host_shared', new RunBudget(100));
    $this->during['search'] = function () use ($child, $bob, $shared): void {
        $bobChild = $child($bob);
        $bobChild->approve($bobChild->thread()->pendingApprovalIds()[0], true, null, $shared);
    };
    G360::calls([['search', ['query' => 'billing']]]);
    G360::calls([['dig', ['task' => 'Dig']]]);
    G360::text('Grandchild done.');
    G360::text('Bob child done.');
    G360::text('Ada child done.');
    $adaChild = $child($ada);
    $adaChild->approve($adaChild->thread()->pendingApprovalIds()[0], true, null, $shared);

    expect($child($bob, 'chat::sub::run_op::sub::dig')->childTree())->toBe($bobTree);
});

it('settles a run whose approval was decided but never acted on, and the approved call never runs', function (): void {
    // A person approves, the resume that would act on it never runs (a
    // stream dropped after it recorded the decision), then the person
    // presses Stop. The run is still parked on that decision: the cancel
    // must settle it, or the next empty-prompt turn runs the approved call.
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $pending = g285Worker()->send('go')->pendingApprovals()[0];
    $runId = g285RunId();
    $stream = g285Worker()->streamDecision([new ToolApprovalResponse($pending->approvalId, true)]);
    expect($stream->current()->type)->toBe('decision_recorded');
    unset($stream);
    expect(g285Web()->approvalStatus($pending->approvalId))->toBe('approved');
    $this->events = [];
    $requests = count(Http::recorded());

    expect(g285Cancel(g285Web(), $runId))->toBe(CancelOutcome::Ok)
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled'])
        ->and($this->events[0]->state)->toBe('parked')
        // It never ran, and now never will: it reads cancelled, not approved.
        ->and(g285Web()->approvalStatus($pending->approvalId))->toBe('cancelled')
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        // Idempotent: the second Stop changes nothing and announces nothing.
        ->and(g285Cancel(g285Web(), $runId))->toBe(CancelOutcome::NotRunning)
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled']);

    G360::text('A resumed run must never be asked for.');
    expect(fn () => g285Worker()->send(''))->toThrow(RunNotPermitted::class, 'run_cancelled')
        ->and(fn () => iterator_to_array(g285Worker()->streamSteps(''), false))->toThrow(RunNotPermitted::class, 'run_cancelled')
        ->and(fn () => g285Worker()->deny($pending->approvalId))->toThrow(ApprovalNotPending::class)
        ->and(Http::recorded())->toHaveCount($requests)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0]);
});

it('never reads a tool result or a host row as a cancel', function (): void {
    // A tool's own result that says what a cancel refusal says is the tool's
    // text, not a cancel: only Session::cancel() writes the flag.
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather', 'mimic']);
    app(ToolRegistry::class)->register((new Tool)->as('mimic')->for('Mimic.')->withStringParameter('q', 'Q')
        ->using(fn (string $q): string => CancelGuardedTool::REFUSAL));
    G360::text('Bob is done.');
    g285Worker('Bob')->send('mine');
    $this->events = [];
    G360::calls([['mimic', ['q' => 'x']], ['weather', ['city' => 'Detroit']]]);
    G360::text('Done.');

    expect(g285Turn('send'))->toBeNull()
        ->and($this->ran['weather'])->toBe(1)
        ->and(g285Web()->run()['status'])->toBe('completed')
        ->and(g285EventNames($this->events))->toBe(['RunFinished']);

    // A host row naming Ada's run, written into BOB's thread, does not make
    // the run Bob's: the run ids a session may cancel are its own run slot
    // and history, never anything a row says.
    $adaRun = g285RunId();
    g285Web('Bob')->thread()->record([new UserMessage('cancel '.$adaRun)], $adaRun);
    g285Web()->thread()->record([new UserMessage('cancel')], $adaRun);
    expect(g285Cancel(g285Web('Bob'), $adaRun))->toBe(CancelOutcome::Refused)
        ->and(g285Cancel(g285Web(), $adaRun))->toBe(CancelOutcome::NotRunning)
        ->and(g285Web()->run()['status'])->toBe('completed')
        ->and(g285Web()->cancelRequestedFor($adaRun))->toBeFalse()
        ->and(g285EventNames($this->events))->toBe(['RunFinished']);
});

it('keeps the running call\'s own result beside the refusal when a cancel races it', function (): void {
    $this->during['search'] = function (): void {
        expect(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::Ok);
    };
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);

    expect(g285Turn('send')?->code())->toBe('run_cancelled');
    $text = G360::threadText();
    // The call that was running when the cancel landed finished and its
    // result is durable; the next call has the harness's own refusal; no
    // call reads as running or unanswered.
    expect($text)->toContain('Found it')
        ->and($text)->toContain(CancelGuardedTool::REFUSAL)
        ->and(g285Web()->thread()->pendingApprovalIds())->toBe([])
        ->and(g285Web()->thread()->decidedCallsAwaitingResult())->toBeFalse()
        ->and(g285Web()->state()['run']['status'])->toBe('cancelled');
});

it('records a turn refused for continuing a cancelled tree as a cancelled run, and announces it', function (string $path): void {
    // One behaviour in every language (G-285 v2 ruling): a turn that would
    // continue a cancelled run tree begins, makes no provider call, and is
    // closed `cancelled` with its own RunCancelled, so the attempt is in the
    // record and a listener waiting on the run hears its end.
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', ['search']);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    $this->during['search'] = function (): void {
        g285Cancel(g285Web(), g285RunId());
    };
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    G360::calls([['search', ['query' => 'billing']]]);
    expect(g285Turn('send')?->code())->toBe('run_cancelled');
    $child = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::run_op');
    $before = $child->run()['id'] ?? null;
    $this->events = [];
    Event::listen([RunStarted::class, RunResumed::class], function (object $event): void {
        $this->events[] = $event;
    });
    $requests = count(Http::recorded());

    // Every path: send, and the two streams (which plan the run before they begin it).
    expect(fn () => match ($path) {
        'send' => $child->send('Carry on'),
        'streamSteps' => iterator_to_array($child->streamSteps('Carry on'), false),
        'stream' => iterator_to_array($child->stream('Carry on'), false),
    })->toThrow(RunNotPermitted::class, 'run_cancelled');
    $run = $child->run();
    expect($run['id'])->not->toBe($before)
        ->and($run['status'])->toBe('cancelled')
        ->and(Http::recorded())->toHaveCount($requests)
        ->and(g285EventNames($this->events))->toBe(['RunCancelled'])
        ->and($this->events[0]->runId)->toBe($run['id']);
})->with(['send', 'streamSteps', 'stream']);

it('refuses an empty-prompt resume of a run cancelled while running, beginning nothing', function (string $path): void {
    // One rule (G-285 ruling): an empty-prompt resume of a cancelled run,
    // parked or stopped while running, is refused before it begins: no run,
    // no row, no event, no provider call.
    $this->during['search'] = function (): void {
        g285Cancel(g285Web(), g285RunId());
    };
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    expect(g285Turn('send')?->code())->toBe('run_cancelled');
    $runId = g285RunId();
    $rows = G360::threadText();
    $requests = count(Http::recorded());
    $this->events = [];
    Event::listen([RunStarted::class, RunResumed::class], function (object $event): void {
        $this->events[] = $event;
    });
    G360::text('A resumed run must never be asked for.');

    expect(g285Turn($path, '')?->code())->toBe('run_cancelled')
        ->and(g285RunId())->toBe($runId)
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        ->and(g285Web()->run()['failure'] ?? null)->toBe('cancelled')
        ->and(G360::threadText())->toBe($rows)
        ->and(Http::recorded())->toHaveCount($requests)
        ->and($this->events)->toBe([]);

    // A new message is a new turn, and runs.
    expect(g285Turn($path, 'Something else'))->toBeNull()
        ->and(g285Web()->run()['status'])->toBe('completed');
})->with(['send', 'streamSteps', 'stream']);

it('keeps cancelled when an earlier build writes a terminal state after cancel, and leaves a new run\'s own end alone', function (): void {
    // Mixed deploy (G-285, decision D): an earlier build does not read the
    // cancel flag, so its process can still end the run its own way after a
    // cancel. The cancel was recorded first, durably, so every read of this
    // build keeps it cancelled. A new run with no cancel recorded for it reads
    // exactly what it wrote: the rule cannot hide a genuine outcome.
    $this->during['search'] = function (): void {
        expect(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::Ok);
    };
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    expect(g285Turn('send')?->code())->toBe('run_cancelled');
    $runId = g285RunId();
    $this->during = [];

    $store = new DatabaseSessionStore(DB::connection());
    $key = g285Web()->key().':ephemeral';
    foreach (['failed', 'completed'] as $status) {
        $state = $store->get($key);
        $old = $state['run'];
        unset($old['failure']);
        $state['run'] = [...$old, 'status' => $status];
        $store->put($key, $state);

        $read = g285Web()->run();
        expect($read['id'])->toBe($runId)
            ->and($read['status'])->toBe('cancelled')
            ->and($read['failure'])->toBe('cancelled')
            ->and(g285Cancel(g285Web(), $runId))->toBe(CancelOutcome::NotRunning);
    }

    G360::text('Done.');
    expect(g285Turn('send', 'Next question'))->toBeNull();
    $completed = g285Web()->run();
    expect($completed['id'])->not->toBe($runId)
        ->and($completed['status'])->toBe('completed')
        ->and($completed['failure'] ?? null)->not->toBe('cancelled');

    G360::$queue[] = G360::FAIL;
    try {
        g285Worker()->send('And another');
    } catch (Throwable) {
    }
    $failed = g285Web()->run();
    expect($failed['id'])->not->toBe($completed['id'])
        ->and($failed['status'])->toBe('failed')
        ->and($failed['failure'] ?? null)->not->toBe('cancelled');
});

it('never reads a run_cancelled thrown by host code as a cancel', function (): void {
    // A tool (host code) that throws the harness's own refusal is not a
    // person's cancel: only the durable flag (or the run's own ledger) is.
    // The run fails, with RunFailed, and nothing reads cancelled.
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather', 'forger']);
    app(ToolRegistry::class)->register((new Tool)->as('forger')->for('Forger.')->withStringParameter('q', 'Q')
        ->using(fn (string $q): string => throw RunNotPermitted::cancelled())->withoutErrorHandling());
    G360::calls([['forger', ['q' => 'x']]]);
    G360::text('Never.');

    expect(g285Turn('send')?->code())->toBe('run_cancelled');
    $runId = g285RunId();
    expect(g285Web()->run()['status'])->toBe('failed')
        ->and(g285Web()->cancelRequestedFor($runId))->toBeFalse()
        ->and(g285EventNames($this->events))->toBe(['RunFailed']);
});

it('never stops a workflow as cancelled on a run_cancelled thrown by host code', function (): void {
    // R6 for the workflow account: only a cancel the ledger really reads (a
    // durable flag it watches) stops the whole workflow as cancelled. A
    // host tool (no error handling) throwing the harness's own refusal fails
    // its node; every later worker of the workflow still runs.
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather', 'forger']);
    app(ToolRegistry::class)->register((new Tool)->as('forger')->for('Forger.')->withStringParameter('q', 'Q')
        ->using(fn (string $q): string => throw RunNotPermitted::cancelled())->withoutErrorHandling());
    $budget = app(WorkflowBudgets::class)->open('g285-forged');
    G360::calls([['forger', ['q' => 'x']]]);

    expect(fn () => g285Worker()->send('go', context: $budget->nodeContext()))->toThrow(RunNotPermitted::class, 'run_cancelled');
    expect(g285Web()->run()['status'])->toBe('failed')
        ->and(g285EventNames($this->events))->toBe(['RunFailed']);

    // The same refusal thrown straight through the workflow's own account.
    $ledger = $budget->context()->ledger;
    // It reaches the caller as it was thrown; it does not stop the workflow.
    expect(fn () => $budget->atomically($ledger, fn () => throw RunNotPermitted::cancelled()))->toThrow(RunNotPermitted::class, 'run_cancelled');

    app()->forgetInstance(WorkflowBudgets::class);
    $elsewhere = app(WorkflowBudgets::class)->open('g285-forged');
    $elsewhere->assertAvailable();
    expect($elsewhere->context()->ledger->cancelRequested())->toBeFalse()
        ->and($elsewhere->context()->ledger->cancelled())->toBeFalse();
});

// R18 (G-414, G-472): a run whose session lease was taken over writes
// nothing more. That holds for its cancelled end too: a cancel that reaches a
// run after another worker took its session lands no cancel write over that
// worker's run, and announces no RunCancelled for a run it could not end.
it('lands no cancel write from a run whose session lease another worker took over', function (): void {
    $other = null;
    $first = null;
    $this->during['search'] = function () use (&$other, &$first): void {
        $first = g285RunId();
        expect(g285Cancel(g285Web(), $first))->toBe(CancelOutcome::Ok);
        // The lease lapsed (the call outlived lock_ttl): no lease row is left,
        // and another worker takes the session and sends.
        DB::table('harness_session_state')->where('key', 'like', 'lock:%')->delete();
        try {
            g285Worker()->send('A new message.');
            $other = 'recorded';
        } catch (Throwable $failed) {
            $other = $failed::class.': '.$failed->getMessage();
        }
    };
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    G360::text('Answer to the new message.');

    $ended = null;
    try {
        g285Worker()->send('go');
        $ended = 'finished';
    } catch (SessionLockLost) {
        $ended = 'lock_lost';
    } catch (RunNotPermitted $refused) {
        $ended = $refused->code();
    }

    $run = g285Web()->run();
    expect($other)->toBe('recorded')
        ->and($ended)->toBe('lock_lost')
        // The other worker's run stands: never overwritten by the first run's end.
        ->and($run['id'] ?? null)->not->toBe($first)
        ->and($run['status'] ?? null)->toBe('completed')
        ->and(array_values(array_filter($this->events, fn (object $event): bool => $event instanceof RunCancelled)))->toBe([])
        ->and($this->ran['weather'])->toBe(0);
});

// The same, at the write itself: the runtime ends a cancelled run with
// cancelRun() while it holds the session's fenced lock. When another worker
// has taken that session (its lease lapsed) but not yet written, the end is
// refused (lock lost) and the run row is left exactly as stored: the cancel
// write goes through R18's fenced state write, never a plain put.
it('refuses the cancelled end of a run whose session another worker took, writing nothing', function (): void {
    G360::text('First.');
    $holder = g285Worker();
    $holder->send('go');
    $first = g285RunId();
    $before = g285Web()->state()['run'];

    $release = $holder->holdFencedLock(30, 0);
    $releaseTheirs = null;
    try {
        // The lease lapsed; another worker takes the session, writing nothing yet.
        DB::table('harness_session_state')->where('key', 'like', 'lock:%')->delete();
        $releaseTheirs = g285Web()->holdFencedLock(30, 0);

        $ended = null;
        try {
            $holder->cancelRun($first);
            $ended = 'written';
        } catch (SessionLockLost) {
            $ended = 'lock_lost';
        }
    } finally {
        if ($releaseTheirs !== null) {
            $releaseTheirs();
        }
        $release();
    }

    expect($ended)->toBe('lock_lost')
        ->and(g285Web()->state()['run'])->toBe($before)
        ->and($before['status'])->toBe('completed');
});

// A run closed by the path that began it (a listener of its start throws)
// whose session another worker took meanwhile: its end is refused by the
// fence, and nothing is announced, cancelled or failed (review P-1, Info 4).
// The caller gets the lease loss, as on every other path (and as TS).
it('announces nothing when a run closed after its start loses its lease, cancelled or failed', function (string $thrown): void {
    G360::text('Never asked for.');
    $before = null;
    $theirs = null;
    $once = false;
    Event::listen(RunStarted::class, function () use (&$before, &$theirs, &$once, $thrown): void {
        if ($once) {
            return;
        }
        $once = true;
        $runId = g285RunId();
        if ($thrown === 'cancel') {
            expect(g285Cancel(g285Web(), $runId))->toBe(CancelOutcome::Ok);
        }
        // The lease lapsed; another worker takes the session, writing nothing yet.
        DB::table('harness_session_state')->where('key', 'like', 'lock:%')->delete();
        $theirs = g285Web()->holdFencedLock(30, 0);
        $before = g285Web()->state()['run'];
        $this->events = [];

        throw $thrown === 'cancel' ? RunNotPermitted::cancelled() : new RuntimeException('A listener failed.');
    });

    $ended = null;
    try {
        iterator_to_array(g285Worker()->streamSteps('go'), false);
        $ended = 'finished';
    } catch (SessionLockLost) {
        $ended = 'lock_lost';
    } catch (Throwable $failed) {
        $ended = class_basename($failed);
    } finally {
        if ($theirs !== null) {
            $theirs();
        }
    }

    expect($before)->not->toBeNull()
        ->and($ended)->toBe('lock_lost')
        ->and(g285EventNames($this->events))->toBe([])
        ->and(g285Web()->state()['run'])->toBe($before)
        ->and($before['status'])->toBe('running');
})->with(['cancel', 'failure']);

// A run that ends while parked on a person, cancelled by another process in
// the moment between its end and its announcement: the cancel settles it and
// announces RunCancelled; the run announces its own stored end, never a
// second RunCancelled (review Info 3).
it('announces RunCancelled once when a parked run is cancelled between its end and its announcement', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $outcome = null;
    $armed = false;
    $this->during['search'] = function () use (&$armed): void {
        $armed = true;
    };
    DB::listen(function ($query) use (&$armed, &$outcome): void {
        // Right after the run's end released its cancel lock.
        if (! $armed || ! str_starts_with(strtolower(ltrim($query->sql)), 'delete')
            || ! collect($query->bindings)->contains(fn ($binding): bool => is_string($binding) && str_ends_with($binding, ':cancel-lock'))) {
            return;
        }
        $armed = false;
        $outcome = g285Cancel(g285Web(), g285RunId());
    });

    $refused = null;
    try {
        g285Worker()->send('go');
    } catch (RunNotPermitted $failed) {
        $refused = $failed->code();
    }

    $cancelled = array_values(array_filter($this->events, fn (object $event): bool => $event instanceof RunCancelled));
    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and($cancelled)->toHaveCount(1)
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled', 'RunFinished'])
        ->and($refused)->toBeNull()
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0]);
});

// The same on the path that ends a run that threw (failRunOn): a run that
// fails for a reason of its own after another worker took its session lands
// no failed end and announces no RunFailed (review Info 4).
it('announces no RunFailed when a run that threw lost its lease before its end', function (string $path): void {
    $before = null;
    $theirs = null;
    $this->during['search'] = function () use (&$before, &$theirs): void {
        DB::table('harness_session_state')->where('key', 'like', 'lock:%')->delete();
        $theirs = g285Web()->holdFencedLock(30, 0);
        $before = g285Web()->state()['run'];
        $this->events = [];

        throw new RuntimeException('The tool failed.');
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('Never asked for.');

    $ended = null;
    try {
        g285Turn($path);
        $ended = 'finished';
    } catch (SessionLockLost) {
        $ended = 'lock_lost';
    } catch (Throwable $failed) {
        $ended = class_basename($failed);
    } finally {
        if ($theirs !== null) {
            $theirs();
        }
    }

    expect($before)->not->toBeNull()
        ->and($ended)->toBe('lock_lost')
        ->and(g285EventNames($this->events))->toBe([])
        ->and(g285Web()->state()['run'])->toBe($before)
        ->and($before['status'])->toBe('running');
})->with(['send', 'streamSteps']);

// G-501: a run waiting on a tool that outlasts its turn (G-391.6), cancelled
// through its RUN TREE, must announce RunCancelled exactly once, whichever of
// its tool's completion, its expiry or a new request settles it, and never a
// second time on a later completion, expiry or re-cancel. Its own cancel
// (direct) already announces at cancel time; it must not announce again.

/**
 * A root waiting on a tool that outlasts its turn, with a subagent child parked on an approval: one run tree.
 * Given a turn id, the root is started under it, so the stored run carries that turn.
 */
function g501AwaitingRoot(ArrayObject $capabilities, int $deadline = 900, ?string $turn = null): array
{
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', ['write_report']);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    app(ToolRegistry::class)->register((new Tool)->as('write_report')->for('Write a long report.')
        ->withStringParameter('topic', 'Topic')
        ->using(fn (string $topic): PendingTool => PendingTool::start(function (string $capability) use ($capabilities): void {
            $capabilities[] = $capability;
        }, $deadline)));
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    G360::calls([['write_report', ['topic' => 'billing']]]);
    if ($turn === null) {
        g285Worker()->send('go');
    } else {
        iterator_to_array(g285Worker()->streamSteps('go', context: RunContext::metadata($turn)), false);
    }

    $root = g285RunId();
    $child = g285ChildWeb()->run()['id'] ?? null;
    expect(g285Web()->runStatus($root))->toBe('awaiting_tool')
        ->and(g285Web()->state()['run']['turn_id'] ?? null)->toBe($turn)
        ->and($child)->toBeString()
        ->and($child)->not->toBe($root)
        ->and(g285ChildWeb()->thread()->pendingApprovalIds())->toHaveCount(1)
        ->and($capabilities->getArrayCopy())->toHaveCount(1);

    return [$root, $child];
}

/** How many RunCancelled events name this run. */
function g501Cancelled(array $events, string $runId): int
{
    return count(array_filter($events, fn (object $event): bool => $event instanceof RunCancelled && $event->runId === $runId));
}

it('announces RunCancelled once for a waiting root whose run tree is cancelled, when its tool completes', function (): void {
    $capabilities = new ArrayObject;
    [$root, $child] = g501AwaitingRoot($capabilities);
    $this->events = [];

    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok)
        ->and(g501Cancelled($this->events, $child))->toBe(1);

    expect(g285Worker()->completeTool($capabilities[0], 'The report.'))->toBe(CompleteOutcome::AlreadyDone);
    expect(g285Web()->runStatus($root))->toBe('cancelled')
        ->and(g501Cancelled($this->events, $root))->toBe(1);

    // Never a second: a late completion, an expiry, a re-cancel.
    Carbon::setTestNow(now()->addSeconds(3600));
    expect(g285Worker()->completeTool($capabilities[0], 'Again.'))->not->toBe(CompleteOutcome::Ok);
    g285Worker()->expirePendingTools();
    expect(g285Cancel(g285Web(), $root))->toBe(CancelOutcome::NotRunning)
        ->and(g501Cancelled($this->events, $root))->toBe(1)
        ->and(g501Cancelled($this->events, $child))->toBe(1)
        ->and($this->ran['weather'])->toBe(0);
});

it('announces RunCancelled once for a waiting root whose run tree is cancelled, when its tool expires', function (): void {
    $capabilities = new ArrayObject;
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
    [$root, $child] = g501AwaitingRoot($capabilities, 60);
    $this->events = [];
    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok);

    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_120));
    g285Worker()->expirePendingTools();
    expect(g285Web()->runStatus($root))->toBe('cancelled')
        ->and(g501Cancelled($this->events, $root))->toBe(1);

    // The completion that raced the expiry, landing after it: nothing more.
    g285Worker()->completeTool($capabilities[0], 'Too late.');
    g285Worker()->expirePendingTools();
    expect(g501Cancelled($this->events, $root))->toBe(1);
});

it('announces RunCancelled once for a waiting root whose run tree is cancelled, when a new request settles it', function (): void {
    $capabilities = new ArrayObject;
    [$root, $child] = g501AwaitingRoot($capabilities);
    $this->events = [];
    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok);

    G360::text('A new request.');
    try {
        g285Worker()->send('Something else');
    } catch (Throwable) {
    }
    // The request settled the cancelled root first (it is no longer the
    // session's current run, so its end is read from the event).
    expect(g501Cancelled($this->events, $root))->toBe(1);

    g285Worker()->completeTool($capabilities[0], 'Too late.');
    expect(g501Cancelled($this->events, $root))->toBe(1);
});

it('announces RunCancelled once when a waiting root is re-cancelled after its run tree was cancelled', function (): void {
    $capabilities = new ArrayObject;
    [$root, $child] = g501AwaitingRoot($capabilities);
    $this->events = [];
    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok);

    // The tree already holds the cancel: the root's own cancel adds nothing,
    // and the run still ends announced exactly once when its tool settles.
    g285Cancel(g285Web(), $root);
    g285Cancel(g285Web(), $root);
    g285Worker()->completeTool($capabilities[0], 'The report.');
    g285Cancel(g285Web(), $root);
    expect(g285Web()->runStatus($root))->toBe('cancelled')
        ->and(g501Cancelled($this->events, $root))->toBe(1);
});

it('announces RunCancelled once for a waiting root cancelled directly, whatever settles it afterwards', function (): void {
    $capabilities = new ArrayObject;
    [$root] = g501AwaitingRoot($capabilities);
    $this->events = [];

    expect(g285Cancel(g285Web(), $root))->toBe(CancelOutcome::Ok)
        ->and(g501Cancelled($this->events, $root))->toBe(1);
    g285Worker()->completeTool($capabilities[0], 'The report.');
    Carbon::setTestNow(now()->addSeconds(3600));
    g285Worker()->expirePendingTools();
    expect(g285Cancel(g285Web(), $root))->toBe(CancelOutcome::NotRunning)
        ->and(g285Web()->runStatus($root))->toBe('cancelled')
        ->and(g501Cancelled($this->events, $root))->toBe(1);
});

it('announces RunCancelled once for a waiting root cancelled directly while its session is busy', function (): void {
    $capabilities = new ArrayObject;
    [$root] = g501AwaitingRoot($capabilities);
    $this->events = [];

    $release = g285Worker()->holdFencedLock(30, 0);
    try {
        expect(g285Cancel(g285Web(), $root))->toBe(CancelOutcome::Ok);
    } finally {
        $release();
    }
    expect(g501Cancelled($this->events, $root))->toBe(1);
    g285Worker()->completeTool($capabilities[0], 'The report.');
    g285Worker()->completeTool($capabilities[0], 'Again.');
    expect(g285Web()->runStatus($root))->toBe('cancelled')
        ->and(g501Cancelled($this->events, $root))->toBe(1);
});

// The section that ends a waiting run and claims its RunCancelled takes the
// cancel lock ONCE and is not re-entrant: another holder of that lock (a
// second Session instance, another process) makes it wait, and while it is
// held past the wait it is refused, ending nothing and announcing nothing.

/** Hold a session's cancel lock (Ada's chat by default) from a store instance of its own, as another process would. */
function g501HoldCancelLock(int $ttl, ?Session $session = null): Closure
{
    $store = new DatabaseSessionStore(DB::connection());
    $key = ($session ?? g285Web())->key().':cancel-lock';
    $token = $store->acquireFencedLock($key, $ttl, 0);

    return fn () => $store->releaseFencedLock($key, $token);
}

it('makes the waiting root\'s end wait for a cancel lock another instance holds, then announces it once', function (): void {
    $capabilities = new ArrayObject;
    [$root, $child] = g501AwaitingRoot($capabilities);
    $this->events = [];
    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok);

    $release = g501HoldCancelLock(2);
    $started = microtime(true);
    try {
        g285Worker()->completeTool($capabilities[0], 'The report.');
    } finally {
        $release();
    }

    // The lease expires on a whole second, so the wait is between 1 and 2 s;
    // an uncontended settle takes about 0.1 s.
    expect(microtime(true) - $started)->toBeGreaterThan(0.9)
        ->and(g285Web()->runStatus($root))->toBe('cancelled')
        ->and(g501Cancelled($this->events, $root))->toBe(1);
});

it('refuses the waiting root\'s end while another instance holds the cancel lock, ending and announcing nothing', function (): void {
    $capabilities = new ArrayObject;
    [$root, $child] = g501AwaitingRoot($capabilities);
    $this->events = [];
    g501ListenSettled($this->events);
    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok);

    $release = g501HoldCancelLock(60);
    $refused = null;
    try {
        g285Worker()->completeTool($capabilities[0], 'The report.');
    } catch (SessionLocked $locked) {
        $refused = $locked;
    } finally {
        $release();
    }

    // The calls were settled and recorded: their events fire, the end does not.
    expect($refused)->toBeInstanceOf(SessionLocked::class)
        ->and(g285Web()->runStatus($root))->toBe('awaiting_tool')
        ->and(g501Settled($this->events, $root))->toBe(1)
        ->and(g501Cancelled($this->events, $root))->toBe(0);

    // Once the lock is free, the next settle ends it, announced once.
    Carbon::setTestNow(now()->addSeconds(3600));
    g285Worker()->expirePendingTools();
    G360::text('A new request.');
    try {
        g285Worker()->send('Something else');
    } catch (Throwable) {
    }
    expect(g501Cancelled($this->events, $root))->toBe(1)
        ->and(g501Settled($this->events, $root))->toBe(1);
});

/** Collect PendingToolSettled beside the run events, and count those naming this run. */
function g501ListenSettled(array &$events): void
{
    Event::listen(PendingToolSettled::class, function (PendingToolSettled $event) use (&$events): void {
        $events[] = $event;
    });
}

function g501Settled(array $events, string $runId): int
{
    return count(array_filter($events, fn (object $event): bool => $event instanceof PendingToolSettled && $event->runId === $runId));
}

it('announces RunCancelled once for a waiting root whose run tree is cancelled, even when what follows its end fails', function (): void {
    $capabilities = new ArrayObject;
    [$root, $child] = g501AwaitingRoot($capabilities);
    $this->events = [];
    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok);

    // The plan reconcile after the end fails (as a lost lease makes it).
    $plans = app(Plans::class);
    app()->instance(Plans::class, new class
    {
        public function afterTurn(Session $session): void
        {
            throw new RuntimeException('The plan reconcile failed.');
        }
    });
    $failed = null;
    try {
        g285Worker()->completeTool($capabilities[0], 'The report.');
    } catch (RuntimeException $thrown) {
        $failed = $thrown->getMessage();
    } finally {
        app()->instance(Plans::class, $plans);
    }

    expect($failed)->toBe('The plan reconcile failed.')
        ->and(g285Web()->runStatus($root))->toBe('cancelled')
        ->and(g501Cancelled($this->events, $root))->toBe(1);

    // Never a second, and never lost: a later completion, expiry or request.
    Carbon::setTestNow(now()->addSeconds(3600));
    g285Worker()->completeTool($capabilities[0], 'Again.');
    g285Worker()->expirePendingTools();
    G360::text('A new request.');
    try {
        g285Worker()->send('Something else');
    } catch (Throwable) {
    }
    expect(g501Cancelled($this->events, $root))->toBe(1);
});

it('announces RunCancelled once when the settle that finishes a refused end fails after the end', function (): void {
    $capabilities = new ArrayObject;
    [$root, $child] = g501AwaitingRoot($capabilities);
    $this->events = [];
    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok);

    // The first settle's end is refused: another instance holds the cancel lock.
    $release = g501HoldCancelLock(60);
    try {
        g285Worker()->completeTool($capabilities[0], 'The report.');
    } catch (SessionLocked) {
    } finally {
        $release();
    }
    expect(g285Web()->runStatus($root))->toBe('awaiting_tool')
        ->and(g501Cancelled($this->events, $root))->toBe(0);

    // The next settle ends it; the plan reconcile after the end fails.
    $plans = app(Plans::class);
    app()->instance(Plans::class, new class
    {
        public function afterTurn(Session $session): void
        {
            throw new RuntimeException('The plan reconcile failed.');
        }
    });
    $failed = null;
    Carbon::setTestNow(now()->addSeconds(3600));
    try {
        g285Worker()->expirePendingTools();
    } catch (RuntimeException $thrown) {
        $failed = $thrown->getMessage();
    } finally {
        app()->instance(Plans::class, $plans);
    }

    expect($failed)->toBe('The plan reconcile failed.')
        ->and(g285Web()->runStatus($root))->toBe('cancelled')
        ->and(g501Cancelled($this->events, $root))->toBe(1);
    // Announced with the stored run's own tags.
    $stored = g285Web()->state()['run'];
    $announced = array_values(array_filter($this->events, fn (object $event): bool => $event instanceof RunCancelled && $event->runId === $root))[0];
    expect($stored['root_run_id'] ?? null)->toBe($root)
        ->and($announced->rootRunId)->toBe($root)
        ->and($announced->turnId)->toBe($stored['turn_id'] ?? null)
        ->and($announced->parentRunId)->toBe($stored['parent_run_id'] ?? null);

    G360::text('A new request.');
    try {
        g285Worker()->send('Something else');
    } catch (Throwable) {
    }
    expect(g501Cancelled($this->events, $root))->toBe(1);
});

it('does nothing after a waiting run\'s end for a run that has not ended cancelled', function (): void {
    $capabilities = new ArrayObject;
    [$root] = g501AwaitingRoot($capabilities);
    $plans = app(Plans::class);
    $reconciled = new ArrayObject;
    app()->instance(Plans::class, new class($reconciled)
    {
        public function __construct(private ArrayObject $reconciled) {}

        public function afterTurn(Session $session): void
        {
            $this->reconciled[] = $session->key();
        }
    });
    try {
        g285Web()->afterCancelledAwaiting($root);
        g285Web()->afterCancelledAwaiting('run_'.str_repeat('0', 24));
    } finally {
        app()->instance(Plans::class, $plans);
    }

    expect(g285Web()->runStatus($root))->toBe('awaiting_tool')
        ->and($reconciled->getArrayCopy())->toBe([]);
});

it('announces a run-tree-cancelled waiting root\'s settled calls before its RunCancelled, and RunCancelled whatever their listener throws', function (): void {
    $capabilities = new ArrayObject;
    [$root, $child] = g501AwaitingRoot($capabilities);
    $this->events = [];
    g501ListenSettled($this->events);
    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok);
    Event::listen(PendingToolSettled::class, function (): void {
        throw new RuntimeException('A settled listener failed.');
    });

    $failed = null;
    try {
        g285Worker()->completeTool($capabilities[0], 'The report.');
    } catch (RuntimeException $thrown) {
        $failed = $thrown->getMessage();
    }
    $order = array_values(array_map(fn (object $event): string => class_basename($event),
        array_filter($this->events, fn (object $event): bool => ($event instanceof PendingToolSettled || $event instanceof RunCancelled) && $event->runId === $root)));

    expect($failed)->toBe('A settled listener failed.')
        ->and($order)->toBe(['PendingToolSettled', 'RunCancelled'])
        ->and(g285Web()->runStatus($root))->toBe('cancelled');
});

// A cancelled waiting run announces one RunCancelled carrying the tags its run
// was stored with (its turn, its parent and its root), whether the settle that
// ends it is the first one or follows a first settle whose end was refused.

/** A child waiting on a tool that outlasts its turn, under a root parked on an approval: one run tree. */
function cancelTagsAwaitingChild(ArrayObject $capabilities): array
{
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['write_report'], 'requires_approval' => [], 'skills' => [], 'max_steps' => 3,
    ]);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    app(ToolRegistry::class)->register((new Tool)->as('write_report')->for('Write a long report.')
        ->withStringParameter('topic', 'Topic')
        ->using(fn (string $topic): PendingTool => PendingTool::start(function (string $capability) use ($capabilities): void {
            $capabilities[] = $capability;
        }, 900)));
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['write_report', ['topic' => 'billing']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    g285Worker()->send('go');

    $root = g285RunId();
    $child = g285ChildWeb()->run()['id'] ?? null;
    expect(g285Web()->thread()->pendingApprovalIds())->toHaveCount(1)
        ->and($child)->toBeString()
        ->and($child)->not->toBe($root)
        ->and(g285ChildWeb()->runStatus($child))->toBe('awaiting_tool')
        ->and(g285ChildWeb()->state()['run']['parent_run_id'] ?? null)->toBe($root)
        ->and(g285ChildWeb()->state()['run']['root_run_id'] ?? null)->toBe($root)
        ->and($capabilities->getArrayCopy())->toHaveCount(1);

    return [$root, $child];
}

/**
 * Settle a cancelled waiting run's session by a completion, an expiry or a new
 * request. With $refusedFirst, a first settle is refused before it while
 * another instance holds the session's cancel lock: it ends and announces nothing.
 */
function cancelTagsSettle(array &$events, Session $session, string $runId, string $capability, string $settle, bool $refusedFirst): void
{
    if ($refusedFirst) {
        $release = g501HoldCancelLock(60, $session);
        $refused = null;
        try {
            $session->completeTool($capability, 'The report.');
        } catch (SessionLocked $locked) {
            $refused = $locked;
        } finally {
            $release();
        }
        expect($refused)->toBeInstanceOf(SessionLocked::class)
            ->and($session->runStatus($runId))->toBe('awaiting_tool')
            ->and(g501Cancelled($events, $runId))->toBe(0);
    }

    Carbon::setTestNow(now()->addSeconds(3600));
    match ($settle) {
        'complete' => $session->completeTool($capability, 'The report.'),
        'expire' => $session->expirePendingTools(),
        'request' => (function () use ($session): void {
            G360::text('A new request.');
            try {
                $session->send('Something else');
            } catch (Throwable) {
            }
        })(),
    };
}

/** The one RunCancelled naming this run. */
function cancelTagsOne(array $events, string $runId): RunCancelled
{
    $announced = array_values(array_filter($events, fn (object $event): bool => $event instanceof RunCancelled && $event->runId === $runId));
    expect($announced)->toHaveCount(1);

    return $announced[0];
}

dataset('cancel tags settles', ['completion' => 'complete', 'expiry' => 'expire', 'new request' => 'request']);
dataset('cancel tags first settle', ['first settle' => false, 'settle after a refused end' => true]);

it('announces a run-tree-cancelled waiting root with its own turn, once, whichever settle ends it', function (string $settle, bool $refusedFirst): void {
    $capabilities = new ArrayObject;
    [$root, $child] = g501AwaitingRoot($capabilities, turn: 'turn-9');
    $this->events = [];
    expect(g285Cancel(g285ChildWeb(), $child))->toBe(CancelOutcome::Ok);

    cancelTagsSettle($this->events, g285Worker(), $root, $capabilities[0], $settle, $refusedFirst);

    $announced = cancelTagsOne($this->events, $root);
    expect($announced->turnId)->toBe('turn-9')
        ->and($announced->rootRunId)->toBe($root)
        ->and($announced->parentRunId)->toBeNull();
})->with('cancel tags settles')->with('cancel tags first settle');

it('announces a run-tree-cancelled waiting child with its parent and root, once, whichever settle ends it', function (string $settle, bool $refusedFirst): void {
    $capabilities = new ArrayObject;
    [$root, $child] = cancelTagsAwaitingChild($capabilities);
    $this->events = [];
    expect(g285Cancel(g285Web(), $root))->toBe(CancelOutcome::Ok)
        ->and(g501Cancelled($this->events, $child))->toBe(0);

    cancelTagsSettle($this->events, g285ChildWeb(), $child, $capabilities[0], $settle, $refusedFirst);

    $announced = cancelTagsOne($this->events, $child);
    expect($announced->parentRunId)->toBe($root)
        ->and($announced->rootRunId)->toBe($root);
})->with('cancel tags settles')->with('cancel tags first settle');
