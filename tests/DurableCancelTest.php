<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\ReadsCurrentState;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Enums\CompleteOutcome;
use Prism\Harness\Events\HeldToolsCancelled;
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
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Harness\Flow\WorkflowBudgets;
use Prism\Harness\Models\Thread;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunLedger;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Tools\CancelGuardedTool;
use Prism\Harness\Tools\PendingTool;
use Prism\Harness\Tools\PendingTools;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\Tool;
use Prism\Prism\Tools\LaravelMcpTool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;
use Tests\Fixtures\SwitchingStore;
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
        ->and(G360::threadText())->toContain('Not run: this run was stopped before this call was started.')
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
        ->and(G360::threadText())->toContain('Not run: this run was stopped before this call was started.')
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

/**
 * A step with one or more gated calls, asked of a person and answered, and
 * nothing acts on the answers: the stream that carries the decision is
 * dropped once the decision is stored. Returns the ids asked under.
 *
 * @param  list<array{0: string, 1: array<string, mixed>}>  $calls
 * @param  list<bool>  $answers  one for each question, in order
 * @return list<string>
 */
function answeredAndNotActedOn(array $calls, array $answers = [true]): array
{
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls($calls);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    expect($asked)->toHaveCount(count($answers));
    dropAfterTheAnswer(g285Worker(), $asked, $answers);

    return $asked;
}

/**
 * @param  list<string>  $asked
 * @param  list<bool>  $answers
 */
function dropAfterTheAnswer(Session $session, array $asked, array $answers, ?RunContext $context = null): void
{
    $stream = $session->streamDecision(array_map(fn (string $id, bool $yes): ToolApprovalResponse => new ToolApprovalResponse($id, $yes), $asked, $answers), $context);
    expect($stream->current()->type)->toBe('decision_recorded');
    unset($stream);
}

/** One turn with a message, whichever way it is sent. */
function sayThrough(string $path, string $prompt): ?RunNotPermitted
{
    if ($path !== 'sendStructured') {
        return g285Turn($path, $prompt);
    }
    try {
        g285Worker()->sendStructured($prompt, new ObjectSchema('doc', 'Doc', [new StringSchema('title', 'Title')], ['title']));
    } catch (RunNotPermitted $refused) {
        return $refused;
    }

    return null;
}

dataset('turns with a message', ['send', 'stream', 'streamSteps', 'sendStructured']);

const RUN_WAS_CANCELLED = 'Not run: the run was cancelled.';

it('never starts an approved call of a cancelled run in a later turn', function (string $path): void {
    [$asked] = answeredAndNotActedOn([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    expect(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::Ok);
    $this->events = [];

    G360::text('{"title":"Fine"}');
    $refused = sayThrough($path, 'Something else');

    expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and($refused)->toBeNull()
        ->and(G360::outputs())->toBe(['call_g360_1' => 'Found it', 'call_g360_2' => RUN_WAS_CANCELLED])
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled')
        ->and(g285EventNames($this->events))->toBe(['RunFinished']);

    // One outcome, stored once, and the same in every later turn.
    G360::text('{"title":"Fine"}');
    sayThrough($path, 'And more');
    expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(G360::outputs())->toBe(['call_g360_1' => 'Found it', 'call_g360_2' => RUN_WAS_CANCELLED])
        ->and(substr_count(G360::threadText(), RUN_WAS_CANCELLED))->toBe(1)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
})->with('turns with a message');

it('takes no answer for a call of a cancelled run, before a later turn and after it', function (): void {
    [$asked] = answeredAndNotActedOn([['weather', ['city' => 'Detroit']]]);
    g285Cancel(g285Web(), g285RunId());
    $answers = [
        fn () => g285Worker()->approve($asked),
        fn () => g285Worker()->decide([new ToolApprovalResponse($asked, true)]),
        fn () => iterator_to_array(g285Worker()->streamDecision([new ToolApprovalResponse($asked, true)]), false),
    ];
    foreach ($answers as $answer) {
        expect($answer)->toThrow(ApprovalNotPending::class);
    }
    G360::text('Fine.');
    g285Turn('send', 'Something else');
    foreach ($answers as $answer) {
        expect($answer)->toThrow(ApprovalNotPending::class);
    }

    expect($this->ran['weather'])->toBe(0)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
});

// Two questions of one step, and one of them was answered before the Stop.
it('takes no answer to the other question of a cancelled step, and starts neither call', function (string $way): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']], ['weather', ['city' => 'Rome']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    expect($asked)->toHaveCount(2);
    dropAfterTheAnswer(g285Worker(), [$asked[0]], [true]);
    expect(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::Ok);

    expect(fn () => match ($way) {
        'approve' => g285Worker()->approve($asked[1]),
        'deny' => g285Worker()->deny($asked[1]),
        'decide' => g285Worker()->decide([new ToolApprovalResponse($asked[1], true)]),
        'streamDecision' => iterator_to_array(g285Worker()->streamDecision([new ToolApprovalResponse($asked[1], true)]), false),
    })->toThrow(ApprovalNotPending::class)
        ->and(fn () => g285Worker()->send(''))->toThrow(RunNotPermitted::class, 'run_cancelled');

    foreach (['Something else', 'And more'] as $prompt) {
        G360::text('Fine.');
        g285Turn('send', $prompt);
        expect($this->ran['weather'])->toBe(0)
            ->and(G360::outputs())->toBe(['call_g360_1' => RUN_WAS_CANCELLED, 'call_g360_2' => RUN_WAS_CANCELLED])
            ->and(g285Web()->approvalStatus($asked[0]))->toBe('cancelled')
            ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled');
    }
})->with(['approve', 'deny', 'decide', 'streamDecision']);

it('starts both calls of a step once when the other question is answered and nobody stopped it', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']], ['weather', ['city' => 'Rome']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    dropAfterTheAnswer(g285Worker(), [$asked[0]], [true]);

    G360::text('Fine.');
    g285Worker()->approve($asked[1]);
    expect($this->ran['weather'])->toBe(2);
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(2);
});

it('ends a question nobody answered with its cancelled run, and says so to the model', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $asked = g285Worker()->send('go')->pendingApprovals()[0]->approvalId;
    g285Cancel(g285Web(), g285RunId());

    G360::text('Fine.');
    g285Turn('send', 'Something else');

    expect($this->ran['weather'])->toBe(0)
        ->and(G360::outputs())->toBe(['call_g360_1' => RUN_WAS_CANCELLED])
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
});

// The run that carries the answers out has an id of its own. Stopped during
// its first call, it does not start the second, and neither does a later turn.
it('ends the approved calls a cancelled run had not started yet for good', function (string $path): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    $asking = g285RunId();
    $outcome = null;
    $this->during['search'] = function () use (&$outcome, $asking): void {
        $resuming = g285RunId();
        expect($resuming)->not->toBe($asking);
        $outcome = g285Cancel(g285Web(), $resuming);
    };

    expect(fn () => g285Worker()->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $asked)))
        ->toThrow(RunNotPermitted::class, 'run_cancelled');
    expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and($outcome)->toBe(CancelOutcome::Ok)
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled')
        ->and(fn () => g285Worker()->send(''))->toThrow(RunNotPermitted::class, 'run_cancelled');

    foreach (['Something else', 'And more'] as $prompt) {
        G360::text('{"title":"Fine"}');
        sayThrough($path, $prompt);
        expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
            ->and(G360::outputs()['call_g360_2'])->toBe(RUN_WAS_CANCELLED)
            ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled');
    }
})->with('turns with a message');

// A cancel of the run tree, or one an earlier version recorded, flags no
// approval. The start of the first call names the run that was cancelled.
it('ends the second approved call by the run that started the first, where no approval is flagged', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    $this->during['search'] = function (): void {
        g285Cancel(g285Web(), g285RunId());
    };
    expect(fn () => g285Worker()->decide(array_map(fn (string $id): ToolApprovalResponse => new ToolApprovalResponse($id, true), $asked)))
        ->toThrow(RunNotPermitted::class, 'run_cancelled');
    $store = new DatabaseSessionStore(DB::connection());
    $key = g285Web()->key().':cancel';
    $record = $store->get($key);
    expect($record['approvals'])->toHaveKey($asked[1]);
    unset($record['approvals']);
    $store->put($key, $record);

    expect(g285Web()->approvalStatus($asked[1]))->toBe('cancelled');
    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled');

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
});

// The application stored this step, so its questions name no run that asked.
it('ends the second call of an application\'s own step when the run that carries it out is cancelled', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'weather']);
    g285Worker()->thread()->record([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('own_1', 'search', ['query' => 'tigers'], 'own_1'), new ToolCall('own_2', 'weather', ['city' => 'Detroit'], 'own_2')],
            toolApprovalRequests: [new ToolApprovalRequest('own_apr_1', 'own_1'), new ToolApprovalRequest('own_apr_2', 'own_2')]),
    ]);
    $this->during['search'] = function (): void {
        expect(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::Ok);
    };
    expect(fn () => g285Worker()->decide([new ToolApprovalResponse('own_apr_1', true), new ToolApprovalResponse('own_apr_2', true)]))
        ->toThrow(RunNotPermitted::class, 'run_cancelled');

    G360::text('Fine.');
    g285Turn('send', 'Something else');

    expect($this->ran)->toBe(['search' => 1, 'weather' => 0]);

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
});

/**
 * From now on another worker cancels the run once, in the step that stores the
 * start of an approved call: after the policies were asked and the run was
 * checked, as that step reads the stored mode. What the cancel answered is noted.
 *
 * @return ArrayObject<int, CancelOutcome>
 */
function cancelsAsTheStartIsStored(): ArrayObject
{
    $level = DB::transactionLevel();
    $outcome = new ArrayObject;
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($outcome, $level, &$done): void {
        // That step holds the thread, in a transaction.
        if ($done || DB::transactionLevel() <= $level || preg_match('/^\s*select\b/i', $query->sql) !== 1
            || array_filter($query->bindings, static fn (mixed $value): bool => is_string($value) && str_ends_with($value, ':mode') && ! str_starts_with($value, 'lock:')) === []) {
            return;
        }
        $done = true;
        $outcome[] = g285Cancel(g285Web(), g285RunId());
    });

    return $outcome;
}

// The cancel lands after the turn read the conversation and checked the run,
// in the step that would store the start of the call: it is not stored.
it('stores no start for an approved call when the cancel lands just before it', function (): void {
    [$asked] = answeredAndNotActedOn([['weather', ['city' => 'Detroit']]]);
    $outcome = cancelsAsTheStartIsStored();

    expect(g285Turn('send', '')?->code())->toBe('run_cancelled')
        ->and($outcome[0])->toBe(CancelOutcome::Ok)
        ->and($this->ran['weather'])->toBe(0)
        ->and(G360::threadText())->not->toContain('"harness_started"')
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran['weather'])->toBe(0);
});

/** The database store, noting when an entry is read as committed now, and how deep in transactions. */
final class NotesCurrentReads extends DatabaseSessionStore
{
    /** @var list<array{string, int}> */
    public array $reads = [];

    #[Override]
    public function current(string $key): ?array
    {
        $this->reads[] = [$key, DB::transactionLevel()];

        return parent::current($key);
    }
}

it('reads the cancel record as committed now right before it stores the start of an approved call', function (): void {
    answeredAndNotActedOn([['weather', ['city' => 'Detroit']]]);
    $level = DB::transactionLevel();
    $store = new NotesCurrentReads(DB::connection());
    $session = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $store, $store, runtime: app(AgentRuntime::class));
    $after = null;
    DB::listen(function (QueryExecuted $query) use ($store, &$after): void {
        if ($after === null && str_contains(implode(' ', array_filter($query->bindings, is_string(...))), '"harness_started"')) {
            $after = count($store->reads);
        }
    });
    G360::text('Sunny.');
    $session->send('');

    expect($this->ran['weather'])->toBe(1)
        ->and($store->reads)->not->toBe([])
        // All of them before the start is stored, inside its transaction.
        ->and($after)->toBe(count($store->reads))
        ->and(array_column($store->reads, 0))->toContain($session->key().':cancel')
        ->and(min(array_column($store->reads, 1)))->toBeGreaterThan($level);
});

it('locks the row it reads as committed now, and only that one', function (): void {
    // The queries as they are handed to the connection. It pretends, so none is sent.
    $connection = new MySqlConnection(new PDO('sqlite::memory:'));
    $queries = new ArrayObject;
    $connection->beforeExecuting(static function (string $query) use ($queries): void {
        $queries[] = $query;
    });
    $store = new DatabaseSessionStore($connection);
    $sql = static function (Closure $read) use ($connection, $queries): string {
        $queries->exchangeArray([]);
        $connection->pretend(static fn (): mixed => $read());

        return implode("\n", $queries->getArrayCopy());
    };

    expect($sql(fn (): ?array => $store->current('a:cancel')))->toContain('`key` = ?')->toEndWith('lock in share mode')
        ->and($sql(fn (): ?array => $store->get('a:cancel')))->toContain('`key` = ?')->not->toContain('lock in share mode');
});

it('sees a cancel just before a start with a store that has no such read', function (): void {
    $store = SwitchingStore::forTheApplication('database');
    app()->forgetInstance(PrismHarness::class);
    app()->forgetInstance(AgentRuntime::class);
    expect($store)->not->toBeInstanceOf(ReadsCurrentState::class);
    [$asked] = answeredAndNotActedOn([['weather', ['city' => 'Detroit']]]);
    $outcome = cancelsAsTheStartIsStored();

    expect(g285Turn('send', '')?->code())->toBe('run_cancelled')
        ->and($outcome[0])->toBe(CancelOutcome::Ok)
        ->and($this->ran['weather'])->toBe(0)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
});

/** The database store, whose read of an entry as committed now fails once when told to. */
final class RefusesACurrentRead extends DatabaseSessionStore
{
    public bool $refuses = false;

    #[Override]
    public function current(string $key): ?array
    {
        if ($this->refuses) {
            $this->refuses = false;

            throw new RuntimeException('Lock wait timeout exceeded.');
        }

        return parent::current($key);
    }
}

it('starts no call when the cancel record cannot be locked, and leaves its approval as it was', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    dropAfterTheAnswer(g285Worker(), $asked, [true, true]);
    $store = new RefusesACurrentRead(DB::connection());
    $session = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $store, $store, runtime: app(AgentRuntime::class));
    $this->during['search'] = function () use ($store): void {
        $store->refuses = true;
    };

    expect(fn () => $session->send('Something else'))->toThrow(RuntimeException::class, 'Lock wait timeout exceeded.')
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(substr_count(G360::threadText(), '"harness_started"'))->toBe(1)
        ->and(G360::threadText())->not->toContain('Something else')
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('approved');

    // The yes stands: the next turn carries it out, once.
    foreach (['', 'And more'] as $prompt) {
        G360::text('Fine.');
        g285Turn('send', $prompt);
        expect($this->ran)->toBe(['search' => 1, 'weather' => 1]);
    }
});

// The run that asked has ended, and so has one that began to carry the answers
// out and did not finish. A Stop by either id ends what still waits.
it('cancels the waiting step of a session whose last run ended without carrying it out', function (string $way, string $by): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    $asking = g285RunId();
    dropAfterTheAnswer(g285Worker(), $asked, [true, true]);
    $store = new RefusesACurrentRead(DB::connection());
    $session = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $store, $store, runtime: app(AgentRuntime::class));
    $context = RunContext::root('host_run', new RunBudget(20));
    $this->during['search'] = function () use ($way, $store, $context): void {
        match ($way) {
            'cancelled on its ledger' => $context->ledger->cancel(RunLedger::CANCELLED),
            'stopped by the application' => $context->ledger->cancel('the person closed the window'),
            'failed' => $store->refuses = true,
        };
    };
    $ended = null;
    try {
        $session->send('', null, [], $context);
    } catch (Throwable $ended) {
    }
    $last = g285RunId();
    expect($ended)->not->toBeNull()
        ->and($last)->not->toBe($asking)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(g285Web()->run()['status'])->toBe($way === 'cancelled on its ledger' ? 'cancelled' : 'failed')
        // The yes still stands: without a Stop the next turn carries it out.
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('approved');
    $this->events = [];
    $runId = $by === 'the run that asked' ? $asking : $last;

    expect(g285Cancel(g285Web(), 'run_'.str_repeat('e', 24)))->toBe(CancelOutcome::Refused)
        ->and(g285Cancel(g285Web(), $runId))->toBe(CancelOutcome::Ok)
        ->and(g285Cancel(g285Web(), $asking))->toBe(CancelOutcome::NotRunning)
        ->and(g285Cancel(g285Web(), $last))->toBe(CancelOutcome::NotRunning)
        // A run that ended cancelled has said so already.
        ->and(g285EventNames($this->events))->toBe($way === 'cancelled on its ledger' && $runId === $last ? ['RunCancelRequested'] : ['RunCancelRequested', 'RunCancelled'])
        ->and($this->events[0]->runId)->toBe($runId)
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled')
        ->and(fn () => g285Worker()->send(''))->toThrow(RunNotPermitted::class, 'run_cancelled');

    $this->during = [];
    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(G360::outputs()['call_g360_2'])->toBe(RUN_WAS_CANCELLED);

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
})->with(['cancelled on its ledger', 'stopped by the application', 'failed'])->with(['the run that asked', 'the last run']);

it('leaves the question of a running run alone when an ended one is cancelled', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    g285Worker()->send('go');
    $asking = g285RunId();
    $outcome = null;
    $this->during['search'] = function () use (&$outcome, $asking): void {
        $outcome = g285Cancel(g285Web(), $asking);
    };
    G360::calls([['search', ['query' => 'lions']], ['weather', ['city' => 'Rome']]]);
    $asked = g285Worker()->send('Something else')->pendingApprovals();
    expect($outcome)->toBe(CancelOutcome::NotRunning)
        ->and($asked)->toHaveCount(1)
        // Nothing of the ended run waits any more, and the new question is not its own.
        ->and(g285Cancel(g285Web(), $asking))->toBe(CancelOutcome::NotRunning)
        ->and(g285Web()->approvalStatus($asked[0]->approvalId))->toBe('pending');

    G360::text('Sunny.');
    g285Worker()->approve($asked[0]->approvalId);
    expect($this->ran['weather'])->toBe(1)
        ->and(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::NotRunning);
});

// A child answers in a session of its own. In a tree the application built,
// only the child's own cancel says that it stopped.
it('never starts an approved call of a cancelled subagent child', function (?string $host): void {
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    G360::text('Root done.');
    g285Worker()->send('go', null, [], $host === null ? null : RunContext::root($host, new RunBudget(20)));
    $child = fn (): Session => app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::run_op');
    $asked = $child()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(1);
    dropAfterTheAnswer($child(), $asked, [true], $host === null ? null : RunContext::root('host_answer', new RunBudget(20)));
    expect(g285Cancel(g285ChildWeb(), (string) (g285ChildWeb()->run()['id'] ?? '')))->toBe(CancelOutcome::Ok);

    foreach ([null, RunContext::root('host_later', new RunBudget(20))] as $context) {
        G360::text('Fine.');
        try {
            $child()->send('Carry on', null, [], $context);
        } catch (RunNotPermitted) {
        }
    }
    // And the runner starts it again.
    G360::$queue = [];
    G360::calls([['run_op', ['task' => 'Again']]]);
    G360::text('Child done.');
    G360::text('Root done.');
    try {
        g285Worker()->send('again');
    } catch (RunNotPermitted) {
    }

    expect($this->ran['weather'])->toBe(0)
        ->and(g285ChildWeb()->approvalStatus($asked[0]))->toBe('cancelled')
        // And the model of the child reads the same.
        ->and((string) json_encode(g285ChildWeb()->thread()->storedMessages()->get()->pluck('payload')))
        ->toContain(RUN_WAS_CANCELLED)
        ->not->toContain('Not run: the delegation');
})->with(['a tree of the harness' => [null], 'a tree of the application' => ['host_root']]);

// Flags are bounded. Those of the step the session still waits on stay: one
// that would fall out is put behind the newest again, here at the 20th later
// cancel and at the 40th.
it('keeps the cancel of a step that still waits, however many runs are cancelled later', function (string $flag): void {
    [$asked] = answeredAndNotActedOn([['weather', ['city' => 'Detroit']]]);
    $session = g285Web();
    // The run that asked.
    $runId = (string) $session->thread()->approvalRunId($asked);
    $key = $session->key().':cancel';
    $store = new DatabaseSessionStore(DB::connection());
    expect(g285Cancel($session, $runId))->toBe(CancelOutcome::Ok);
    $record = $store->get($key);
    expect(array_keys($record['runs']))->toBe([$runId])
        ->and(array_keys($record['approvals']))->toBe([$asked]);
    if ($flag === 'the run') {
        // As a version that kept only the runs stored it.
        unset($record['approvals']);
    } else {
        $record['runs'] = [];
        $record['approvals'] += array_fill_keys(array_map(fn (int $n): string => 'other_'.$n, range(1, 250)), 'then');
    }
    $store->put($key, $record);
    foreach (range(1, 40) as $n) {
        (fn () => $this->recordCancel('run_'.str_pad((string) $n, 24, '0', STR_PAD_LEFT), false))->call($session);
    }

    expect($store->get($key)['runs'])->toHaveCount($flag === 'the run' ? 21 : 20)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran['weather'])->toBe(0);
})->with(['the run', 'the approval']);

// The reverse: a Stop ends what was asked before it, and nothing after it.
it('runs the calls of a new turn after a cancel, and an approved one once', function (): void {
    answeredAndNotActedOn([['weather', ['city' => 'Detroit']]]);
    g285Cancel(g285Web(), g285RunId());

    G360::calls([['search', ['query' => 'lions']], ['weather', ['city' => 'Rome']]]);
    $asked = g285Worker()->send('Something else')->pendingApprovals();
    expect($asked)->toHaveCount(1)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(g285Web()->approvalStatus($asked[0]->approvalId))->toBe('pending');

    G360::text('It is sunny in Rome.');
    g285Worker()->approve($asked[0]->approvalId);
    expect($this->ran)->toBe(['search' => 1, 'weather' => 1])
        ->and(g285Web()->approvalStatus($asked[0]->approvalId))->toBe('approved');
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran)->toBe(['search' => 1, 'weather' => 1]);
});

/**
 * A plan of `$steps` steps a person approved, not advanced yet. `$gated` names
 * the tools that need an approval: the modes are read once, when first used.
 *
 * @param  list<string>  $gated
 */
function approvedPlan(int $steps, array $gated = ['weather']): void
{
    config()->set('prism-harness.agent.modes.chat.plans', true);
    config()->set('prism-harness.plans.enabled', true);
    config()->set('prism-harness.agent.modes.chat.requires_approval', $gated);
    G360::calls([['plan_draft', ['goal' => 'Plan the trip', 'steps' => G360::steps($steps)]]]);
    $pending = g285Worker()->send('Plan the trip')->pendingApprovals()[0];
    G360::text('Plan approved.');
    g285Worker()->approve($pending->approvalId);
}

function advancePlan(string $path): void
{
    if ($path === 'advance') {
        g285Worker()->plan()->advance();

        return;
    }
    iterator_to_array(g285Worker()->plan()->streamAdvance(), false);
}

it('never starts an approved call of a cancelled run when its plan is resumed', function (string $path): void {
    approvedPlan(2);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    advancePlan($path);
    $asked = g285Worker()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(1);
    dropAfterTheAnswer(g285Worker(), $asked, [true]);
    expect(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::Ok);
    advancePlan($path);
    expect(g285Worker()->plan()->current()?->toArray()['blockedReason'] ?? null)->toBe('run_cancelled');

    g285Worker()->plan()->resume(RunContext::metadata(actor: 'user:ada'));
    $requests = count(Http::recorded());
    G360::text('Fine.');
    advancePlan($path);

    expect($this->ran['weather'])->toBe(0)
        ->and(Http::recorded())->toHaveCount($requests + 1)
        ->and(g285Web()->approvalStatus($asked[0]))->toBe('cancelled');

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
})->with(['advance', 'streamAdvance']);

it('never starts an approved call of a cancelled run when its plan goes on to the next step', function (string $path): void {
    approvedPlan(2);
    G360::calls([['weather', ['city' => 'Detroit']], ['weather', ['city' => 'Rome']]]);
    advancePlan($path);
    $asked = g285Worker()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(2);
    dropAfterTheAnswer(g285Worker(), $asked, [false, true]);
    expect(g285Cancel(g285Web(), g285RunId()))->toBe(CancelOutcome::Ok);
    $requests = count(Http::recorded());

    G360::text('Fine.');
    advancePlan($path);

    expect($this->ran['weather'])->toBe(0)
        ->and(Http::recorded())->toHaveCount($requests + 1)
        ->and(g285Web()->approvalStatus($asked[0]))->toBe('denied')
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled');

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
})->with(['advance', 'streamAdvance']);

const PLAN_WAS_CANCELLED = 'Not run: the plan this call was proposed under was cancelled.';

const PLAN_NOT_ACTIVE = 'Not run: the plan this call was proposed under is no longer active.';

/** The step of an approved plan asks a person about one call. Returns its approval id. */
function planAsks(string $path = 'advance'): string
{
    approvedPlan(2);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    advancePlan($path);
    $asked = g285Worker()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(1)
        ->and(g285Web()->approvalStatus($asked[0]))->toBe('pending');

    return $asked[0];
}

/** Another process cancels the plan. */
function cancelPlan(): void
{
    expect(g285Web()->plan()->cancel(RunContext::metadata(actor: 'user:ada'))->toArray()['status'])->toBe('cancelled');
}

it('never starts an approved call that the step of a cancelled plan asked for', function (string $plan, string $path): void {
    $asked = planAsks($plan);
    dropAfterTheAnswer(g285Worker(), [$asked], [true]);
    expect(g285Web()->approvalStatus($asked))->toBe('approved');
    cancelPlan();
    expect(g285Web()->approvalStatus($asked))->toBe('cancelled')
        ->and(fn () => g285Worker()->send(''))->toThrow(RunNotPermitted::class, 'run_cancelled');

    $path === 'sendStructured' ? G360::text('{"title":"Fine."}') : G360::text('Fine.');
    expect(sayThrough($path, 'Something else'))->toBeNull();
    expect($this->ran['weather'])->toBe(0)
        ->and(array_values(G360::outputs()))->toContain(PLAN_WAS_CANCELLED);
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
})->with(['advance', 'streamAdvance'])->with('turns with a message');

it('refuses a yes to what the step of a cancelled plan asked', function (string $plan): void {
    $asked = planAsks($plan);
    cancelPlan();
    expect(g285Web()->approvalStatus($asked))->toBe('cancelled')
        ->and(fn () => g285Worker()->approve($asked))->toThrow(ApprovalNotPending::class);

    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran['weather'])->toBe(0)
        ->and(array_values(G360::outputs()))->toContain(PLAN_WAS_CANCELLED);

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
})->with(['advance', 'streamAdvance']);

// The plan learns of an approval only after the turn. The question itself says
// which plan it was asked for, also where the plan was cancelled before it.
it('refuses a yes to what a turn asked after its plan was cancelled', function (string $plan): void {
    approvedPlan(2);
    $this->during['search'] = fn () => cancelPlan();
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    advancePlan($plan);
    $asked = g285Worker()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(1)
        // The call that needs no approval ran: a cancelled plan does not stop its running turn.
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(g285Web()->plan()->current()?->toArray()['steps'][0]['approvalIds'] ?? null)->toBe([])
        ->and(g285Web()->approvalStatus($asked[0]))->toBe('cancelled')
        ->and(fn () => g285Worker()->approve($asked[0]))->toThrow(ApprovalNotPending::class);

    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran['weather'])->toBe(0);

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
})->with(['advance', 'streamAdvance']);

it('starts no further approved call once the plan is cancelled between two of them', function (): void {
    approvedPlan(2, ['search', 'weather']);
    $this->during['search'] = fn () => cancelPlan();
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    advancePlan('advance');
    $asked = g285Worker()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(2);

    G360::text('Fine.');
    g285Worker()->decide([new ToolApprovalResponse($asked[0], true), new ToolApprovalResponse($asked[1], true)]);
    expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(array_values(G360::outputs()))->toContain(PLAN_WAS_CANCELLED)
        ->and(array_values(G360::outputs()))->toContain('Found it')
        ->and(g285Web()->approvalStatus($asked[0]))->toBe('approved')
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled');

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
});

it('does not bring the call of a cancelled plan back with a new plan', function (): void {
    $asked = planAsks();
    dropAfterTheAnswer(g285Worker(), [$asked], [true]);
    cancelPlan();
    G360::calls([['plan_draft', ['goal' => 'Plan it again', 'steps' => G360::steps(2)]]]);
    $draft = g285Worker()->send('Make a new plan')->pendingApprovals();
    expect($draft)->toHaveCount(1);
    G360::text('Plan approved.');
    g285Worker()->approve($draft[0]->approvalId);
    expect(g285Web()->plan()->current()?->toArray()['status'] ?? null)->toBe('active');

    G360::text('Fine.');
    advancePlan('advance');
    expect($this->ran['weather'])->toBe(0)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
});

it('never starts an approved call whose plan is replaced, rejected or gone', function (string $now): void {
    $asked = planAsks();
    dropAfterTheAnswer(g285Worker(), [$asked], [true]);
    $store = new DatabaseSessionStore(DB::connection());
    $key = g285Web()->key().':plan';
    $plan = $store->get($key)['plan'];
    match ($now) {
        'replaced' => $store->put($key, ['plan' => [...$plan, 'id' => 'plan_other']]),
        'rejected' => $store->put($key, ['plan' => [...$plan, 'status' => 'rejected']]),
        'gone' => $store->forget($key),
    };
    expect(g285Web()->approvalStatus($asked))->toBe('cancelled');

    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran['weather'])->toBe(0)
        ->and(array_values(G360::outputs()))->toContain(PLAN_NOT_ACTIVE);

    // Nor at the message after it.
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0);
})->with(['replaced', 'rejected', 'gone']);

it('still starts the approved call of an ordinary turn when a plan is cancelled', function (string $when): void {
    approvedPlan(2);
    if ($when === 'before it was asked') {
        cancelPlan();
    }
    G360::calls([['weather', ['city' => 'Rome']]]);
    $asked = g285Worker()->send('What is it like in Rome?')->pendingApprovals();
    expect($asked)->toHaveCount(1);
    if ($when === 'after it was asked') {
        cancelPlan();
    }
    expect(g285Web()->approvalStatus($asked[0]->approvalId))->toBe('pending');
    G360::text('Sunny.');
    g285Worker()->approve($asked[0]->approvalId);
    expect($this->ran['weather'])->toBe(1);
})->with(['before it was asked', 'after it was asked']);

it('starts the approved call of a live plan once, and what its resumed turn asks belongs to the plan too', function (): void {
    $asked = planAsks();
    G360::calls([['weather', ['city' => 'Rome']]]);
    $next = g285Worker()->approve($asked)->pendingApprovals();
    expect($this->ran['weather'])->toBe(1)
        ->and($next)->toHaveCount(1);
    cancelPlan();
    expect(g285Web()->approvalStatus($next[0]->approvalId))->toBe('cancelled')
        ->and(fn () => g285Worker()->approve($next[0]->approvalId))->toThrow(ApprovalNotPending::class)
        ->and($this->ran['weather'])->toBe(1);
});

/** Cannot read the plan as committed now: a lock wait that ran out, say. */
final class RefusesThePlan extends DatabaseSessionStore
{
    public bool $refuses = true;

    #[Override]
    public function current(string $key): ?array
    {
        if ($this->refuses && str_ends_with($key, ':plan')) {
            throw new RuntimeException('Lock wait timeout exceeded.');
        }

        return parent::current($key);
    }
}

it('starts no call when its plan cannot be read, and leaves its approval standing', function (): void {
    $asked = planAsks();
    $store = new RefusesThePlan(DB::connection());
    $session = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $store, $store, runtime: app(AgentRuntime::class));
    $failed = null;
    try {
        $session->approve($asked);
    } catch (Throwable $failed) {
    }
    expect($failed)->not->toBeNull()
        ->and($this->ran['weather'])->toBe(0)
        ->and(g285Web()->approvalStatus($asked))->toBe('approved');

    G360::text('Sunny.');
    g285Worker()->send('');
    expect($this->ran['weather'])->toBe(1);
});

// The last step asks and reports in one reply. Its yes is stored, the process is
// gone before the call starts, and the plan then settles as done.
it('starts the approved call of a plan that was completed meanwhile, once', function (string $plan): void {
    approvedPlan(1);
    G360::calls([['plan_complete_step', ['summary' => 'Looked it up']], ['weather', ['city' => 'Detroit']]]);
    advancePlan($plan);
    $asked = g285Worker()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(1);
    dropAfterTheAnswer(g285Worker(), $asked, [true]);
    $requests = count(Http::recorded());
    advancePlan($plan);
    expect(g285Web()->plan()->current()?->toArray()['status'] ?? null)->toBe('done')
        ->and(Http::recorded())->toHaveCount($requests)
        ->and($this->ran['weather'])->toBe(0)
        ->and(g285Web()->approvalStatus($asked[0]))->toBe('approved');

    G360::text('Sunny.');
    g285Worker()->send('');
    expect($this->ran['weather'])->toBe(1);
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(1)
        ->and(g285Web()->approvalStatus($asked[0]))->toBe('approved');
})->with(['advance', 'streamAdvance']);

/** The step of an approved plan starts a subagent, which asks about one call. Returns its session. */
function planChild(int $steps, bool $reports = false): Closure
{
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 6,
    ]);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 6],
    ]);
    approvedPlan($steps);
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    if ($reports) {
        G360::calls([['plan_complete_step', ['summary' => 'Started the Op']]]);
    }
    G360::text('Root done.');
    advancePlan('advance');

    return fn (): Session => app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::run_op');
}

// The subagent of the last step still waits when its parent's plan is done.
it('starts the approved call of a subagent whose parent plan was completed, and none of its later calls is held by a new plan', function (): void {
    $child = planChild(1, reports: true);
    $asked = $child()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(1);
    advancePlan('advance');
    expect(g285Web()->plan()->current()?->toArray()['status'] ?? null)->toBe('done')
        ->and($this->ran['weather'])->toBe(0)
        ->and(g285ChildWeb()->approvalStatus($asked[0]))->toBe('pending');
    G360::text('Sunny.');
    $child()->approve($asked[0]);
    expect($this->ran['weather'])->toBe(1)
        ->and(g285ChildWeb()->approvalStatus($asked[0]))->toBe('approved');

    // An ordinary turn on the subagent, after the plan: not the plan's question.
    G360::calls([['weather', ['city' => 'Rome']]]);
    $later = $child()->send('And Rome?')->pendingApprovals();
    expect($later)->toHaveCount(1);
    approvedPlan(2);
    expect(g285Web()->plan()->current()?->toArray()['status'] ?? null)->toBe('active')
        ->and(g285ChildWeb()->approvalStatus($later[0]->approvalId))->toBe('pending');
    G360::text('Sunny too.');
    $child()->approve($later[0]->approvalId);
    expect($this->ran['weather'])->toBe(2)
        ->and(g285ChildWeb()->approvalStatus($later[0]->approvalId))->toBe('approved');
});

// A subagent asks in a session of its own, for the step that started it.
it('holds the approved call of a subagent to the plan whose step started it', function (string $then): void {
    $child = planChild(2);
    $asked = $child()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(1);
    if ($then === 'the plan is live') {
        G360::text('Sunny.');
        $child()->approve($asked[0]);
        expect($this->ran['weather'])->toBe(1);

        return;
    }
    if ($then === 'cancelled after the yes') {
        dropAfterTheAnswer($child(), $asked, [true]);
    }
    cancelPlan();
    expect(g285ChildWeb()->approvalStatus($asked[0]))->toBe('cancelled');
    if ($then === 'cancelled before the yes') {
        expect(fn () => $child()->approve($asked[0]))->toThrow(ApprovalNotPending::class);
    }
    G360::text('Fine.');
    $child()->send('Carry on');
    expect($this->ran['weather'])->toBe(0)
        ->and(array_values(G360::outputs()))->toContain(PLAN_WAS_CANCELLED);

    // Nor at the message after it.
    G360::text('Fine.');
    $child()->send('And more');
    expect($this->ran['weather'])->toBe(0);
})->with(['cancelled after the yes', 'cancelled before the yes', 'the plan is live']);

// Another request asks the session to forget its state while a run works. The
// run is still there to be stopped, and nothing else of the state is.
it('stops a run whose session was told to forget its state meanwhile', function (string $path): void {
    g285Web()->usingModel('gpt-4o-mini')->usingMaxSteps(7);
    $outcome = null;
    $foreign = null;
    $left = null;
    $this->during['search'] = function () use (&$outcome, &$foreign, &$left): void {
        $runId = g285RunId();
        g285Web()->forget();
        $left = g285Web()->state();
        $foreign = g285Cancel(g285Web(), 'run_'.str_repeat('e', 24));
        $outcome = g285Cancel(g285Web(), $runId);
    };
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    G360::text('This step must never be asked for.');

    expect(g285Turn($path)?->code())->toBe('run_cancelled')
        ->and($foreign)->toBe(CancelOutcome::Refused)
        ->and($outcome)->toBe(CancelOutcome::Ok)
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(array_keys($left))->toBe(['run', 'run_history'])
        ->and(array_intersect_key($left['run'], ['mode' => 1, 'provider' => 1, 'model' => 1]))->toBe([])
        ->and(g285Web()->run()['status'])->toBe('cancelled')
        ->and([g285Web()->model(), g285Web()->maxSteps()])->toBe([null, null])
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled']);

    // The run has ended: the next one that asks drops its record too.
    g285Web()->forget();
    expect(g285Web()->state())->toBe([]);
})->with(['send', 'stream', 'streamSteps']);

it('stops a run that waits for a person after its session forgot its state', function (string $form): void {
    if ($form === 'answered') {
        [$asked] = answeredAndNotActedOn([['weather', ['city' => 'Detroit']]]);
    } else {
        config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
        G360::calls([['weather', ['city' => 'Detroit']]]);
        $asked = g285Worker()->send('go')->pendingApprovals()[0]->approvalId;
    }
    $runId = g285RunId();
    g285Web()->forget();
    G360::text('Bob is done.');
    g285Worker('Bob')->send('mine');
    $foreign = g285RunId('Bob');
    $this->events = [];

    expect(g285Cancel(g285Web(), $foreign))->toBe(CancelOutcome::Refused)
        ->and($this->events)->toBe([])
        ->and(g285Cancel(g285Web(), $runId))->toBe(CancelOutcome::Ok)
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested', 'RunCancelled'])
        ->and([$this->events[1]->parentRunId, $this->events[1]->rootRunId, $this->events[1]->turnId])->toBe([null, null, null])
        ->and(g285Cancel(g285Web(), $runId))->toBe(CancelOutcome::NotRunning)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');

    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran['weather'])->toBe(0)
        ->and(G360::outputs())->toBe(['call_g360_1' => RUN_WAS_CANCELLED])
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
})->with(['answered', 'not answered']);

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

/** A root waiting on a tool that outlasts its turn, with a subagent child parked on an approval: one run tree. */
function g501AwaitingRoot(ArrayObject $capabilities, int $deadline = 900): array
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
    g285Worker()->send('go');

    $root = g285RunId();
    $child = g285ChildWeb()->run()['id'] ?? null;
    expect(g285Web()->runStatus($root))->toBe('awaiting_tool')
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

it('stops a run that waits for a tool after its session forgot its state', function (): void {
    $capabilities = new ArrayObject;
    [$root] = g501AwaitingRoot($capabilities);
    g285Web()->forget();
    $this->events = [];

    expect(g285Web()->runStatus($root))->toBe('awaiting_tool')
        ->and(g285Cancel(g285Web(), $root))->toBe(CancelOutcome::Ok)
        ->and(g285Web()->runStatus($root))->toBe('cancelled')
        ->and(g501Cancelled($this->events, $root))->toBe(1)
        ->and(g285Worker()->pendingTools())->toBe([])
        ->and(g285Worker()->completeTool($capabilities[0], 'Late.'))->toBe(CompleteOutcome::AlreadyDone)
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

/** Hold Ada's chat cancel lock from a store instance of its own, as another process would. */
function g501HoldCancelLock(int $ttl): Closure
{
    $store = new DatabaseSessionStore(DB::connection());
    $key = g285Web()->key().':cancel-lock';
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

// One step starts a tool that outlasts its turn and asks a person about
// another call, and its run ends while the step is held. A Stop of that run
// ends the question too: the run keeps the status it ended with.

/**
 * @param  ?string  $plan  how the plan is advanced whose step the run works on; null: a turn with a message
 * @return array{0: string, 1: string} the run that ended, and the approval its held step asks for
 */
function endedWhileItsStepIsHeld(string $ended, ArrayObject $capabilities, ?string $plan = null): array
{
    config()->set('prism-harness.agent.modes.chat.tools', ['write_report', 'weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    app(ToolRegistry::class)->register((new Tool)->as('write_report')->for('Write a long report.')
        ->withStringParameter('topic', 'Topic')
        ->using(fn (string $topic): PendingTool => PendingTool::start(function (string $capability) use ($capabilities): void {
            $capabilities[] = $capability;
        }, 900)));
    if ($plan !== null) {
        approvedPlan(2);
    }
    G360::calls([['write_report', ['topic' => 'billing']], ['weather', ['city' => 'Detroit']]]);
    $plan === null ? g285Worker()->send('go') : advancePlan($plan);
    $run = g285RunId();
    expect(g285Web()->runStatus($run))->toBe('awaiting_tool')
        ->and($capabilities->getArrayCopy())->toHaveCount(1);
    $ended === 'failed' ? g285Worker()->failRun($run, 'listener') : g285Worker()->completeRun($run, 'stop');
    $asked = g285Web()->pendingToolRecord()['held'][0]['payload']['tool_approval_requests'][0]['approval_id'] ?? null;
    expect($asked)->toBeString()
        ->and(g285Web()->runStatus($run))->toBe($ended)
        // The conversation does not know the question yet.
        ->and(g285Web()->thread()->pendingApprovalIds())->toBe([]);

    return [$run, $asked];
}

it('ends what a held step asked for with the Stop of its run that had ended', function (string $ended, string $answer): void {
    [$run, $asked] = endedWhileItsStepIsHeld($ended, new ArrayObject);
    if ($answer === 'a yes before the Stop') {
        expect(fn () => g285Worker()->approve($asked))->toThrow(ApprovalNotPending::class);
    }
    $this->events = [];
    $closed = [];
    Event::listen(HeldToolsCancelled::class, function (HeldToolsCancelled $event) use (&$closed): void {
        $closed[] = [$event->runId, count($event->toolCallIds)];
    });

    $outcome = g285Cancel(g285Web(), $run);
    if ($answer === 'a yes after the Stop') {
        G360::text('This step must never be asked for.');
        $refusals = [];
        foreach ([
            fn () => g285Worker()->approve($asked),
            fn () => g285Worker()->decide([new ToolApprovalResponse($asked, true)]),
            fn () => iterator_to_array(g285Worker()->streamDecision([new ToolApprovalResponse($asked, true)]), false),
            fn () => g285Worker()->deny($asked),
        ] as $decide) {
            try {
                $decide();
                $refusals[] = 'taken';
            } catch (ApprovalNotPending) {
                $refusals[] = 'refused';
            }
        }
        expect($this->ran['weather'])->toBe(0)
            ->and($refusals)->toBe(['refused', 'refused', 'refused', 'refused']);
        G360::$queue = [];
    }

    expect($this->ran['weather'])->toBe(0)
        ->and($outcome)->toBe(CancelOutcome::Ok)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled')
        ->and(g285Web()->run()['status'])->toBe($ended)
        ->and(g285Web()->run()['held_cancelled'] ?? null)->toBeTrue()
        ->and(g285Web()->cancelRequestedFor($run))->toBeFalse()
        ->and(g285EventNames($this->events))->toBe(['RunCancelRequested'])
        ->and($this->events[0]->state)->toBe('ended_holding')
        ->and($closed)->toBe([[$run, 1]])
        ->and(g285Cancel(g285Web(), $run))->toBe(CancelOutcome::NotRunning)
        ->and(fn () => g285Worker()->send(''))->toThrow(RunNotPermitted::class, 'run_cancelled')
        ->and($this->ran['weather'])->toBe(0);

    foreach (['Something else', 'And more'] as $prompt) {
        G360::text('Fine.');
        expect(g285Turn('send', $prompt))->toBeNull()
            ->and($this->ran['weather'])->toBe(0)
            ->and(G360::outputs())->toBe(['call_g360_1' => PendingTools::CANCELLED_TEXT, 'call_g360_2' => RUN_WAS_CANCELLED])
            ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
    }
})->with(['failed', 'completed'])->with(['a yes before the Stop', 'a yes after the Stop', 'no answer']);

it('stops the plan whose step asked in a held step of an ended run that was cancelled', function (string $ended, string $path): void {
    [$run, $asked] = endedWhileItsStepIsHeld($ended, new ArrayObject, $path);
    expect(g285Cancel(g285Web(), $run))->toBe(CancelOutcome::Ok);
    $requests = count(Http::recorded());
    advancePlan($path);
    expect($this->ran['weather'])->toBe(0)
        ->and(g285Worker()->plan()->current()?->toArray()['blockedReason'] ?? null)->toBe('run_cancelled')
        ->and(Http::recorded())->toHaveCount($requests)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');

    g285Worker()->plan()->resume(RunContext::metadata(actor: 'user:ada'));
    G360::text('Fine.');
    advancePlan($path);
    expect($this->ran['weather'])->toBe(0)
        ->and(Http::recorded())->toHaveCount($requests + 1)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
})->with(['failed', 'completed'])->with(['advance', 'streamAdvance']);

it('starts what a held step of an ended run asked for once when nobody cancelled it', function (string $ended): void {
    $capabilities = new ArrayObject;
    [, $asked] = endedWhileItsStepIsHeld($ended, $capabilities);
    expect(g285Worker()->completeTool($capabilities[0], 'The report.'))->toBe(CompleteOutcome::Ok)
        ->and(g285Web()->approvalStatus($asked))->toBe('pending');
    G360::text('Sunny.');
    g285Worker()->approve($asked);
    expect($this->ran['weather'])->toBe(1);
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(1)
        ->and(g285Web()->approvalStatus($asked))->toBe('approved');
})->with(['failed', 'completed']);

/** Many cancels that came later, each of a run and of approvals of its own. */
function manyLaterCancels(): void
{
    $session = g285Web();
    $store = new DatabaseSessionStore(DB::connection());
    $key = $session->key().':cancel';
    $record = $store->get($key) ?? [];
    $record['approvals'] = ($record['approvals'] ?? []) + array_fill_keys(array_map(fn (int $n): string => 'other_'.$n, range(1, 250)), 'then');
    $store->put($key, $record);
    foreach (range(1, 40) as $n) {
        (fn () => $this->recordCancel('run_'.str_pad((string) $n, 24, '0', STR_PAD_LEFT), false))->call($session);
    }
}

// The process that cancels is gone after it stored the cancel, before it could
// store the step. Whatever stores the step later, the question stays ended.
it('keeps the question of a held step ended when the step is stored only later', function (string $by, bool $many): void {
    $capabilities = new ArrayObject;
    [$run, $asked] = endedWhileItsStepIsHeld('failed', $capabilities);
    expect(g285Worker()->fencedLock(fn (Session $session): ?array => $session->cancelEndedHolding($run)))->toBeArray()
        ->and(g285Web()->pendingToolRecord()['held'] ?? [])->not->toBe([])
        ->and(g285Web()->thread()->pendingApprovalIds())->toBe([]);
    if ($many) {
        manyLaterCancels();
    }
    G360::text('Fine.');
    match ($by) {
        'a message' => g285Turn('send', 'Something else'),
        'its completion' => g285Worker()->completeTool($capabilities[0], 'The report.'),
        'its expiry' => g285Worker()->expirePendingTools(),
    };
    if ($many) {
        manyLaterCancels();
    }

    expect($this->ran['weather'])->toBe(0)
        ->and(G360::threadText())->toContain(PendingTools::CANCELLED_TEXT)->not->toContain('The report.')
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled')
        ->and(fn () => g285Worker()->approve($asked))->toThrow(ApprovalNotPending::class);
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran['weather'])->toBe(0)
        ->and(G360::outputs())->toBe(['call_g360_1' => PendingTools::CANCELLED_TEXT, 'call_g360_2' => RUN_WAS_CANCELLED]);
})->with(['a message', 'its completion', 'its expiry'])->with(['no later cancel' => [false], 'many later cancels' => [true]]);

/** Fails once when the cancel of an ended run's held tools is stored. */
final class RefusesAHeldCancel extends DatabaseSessionStore
{
    public bool $refuses = true;

    #[Override]
    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        if ($this->refuses && str_ends_with($key, ':held-cancel')) {
            $this->refuses = false;

            throw new RuntimeException('The store is gone.');
        }
        parent::put($key, $payload, $ttlSeconds);
    }
}

it('stores the cancel of held tools and of what their step asked for together, or neither', function (): void {
    [$run, $asked] = endedWhileItsStepIsHeld('completed', new ArrayObject);
    $store = new RefusesAHeldCancel(DB::connection());
    $session = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $store, $store, runtime: app(AgentRuntime::class));
    $this->events = [];
    expect(fn () => $session->cancel($run))->toThrow(RuntimeException::class, 'The store is gone.')
        ->and($store->refuses)->toBeFalse()
        ->and($this->events)->toBe([])
        ->and($store->get($session->key().':cancel')['approvals'] ?? [])->not->toHaveKey($asked)
        ->and(g285Web()->heldCancelRequestedFor($run))->toBeFalse();

    // The person presses Stop again.
    expect(g285Cancel(g285Web(), $run))->toBe(CancelOutcome::Ok)
        ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran['weather'])->toBe(0);
});

/** Turns with a message, each refused by the application right after it began: nothing of it is stored. */
function refusedTurns(int $count): void
{
    $refuse = true;
    Event::listen(RunStarted::class, function () use (&$refuse): void {
        if ($refuse) {
            throw new RuntimeException('Not now.');
        }
    });
    $requests = count(Http::recorded());
    $refused = 0;
    foreach (range(1, $count) as $n) {
        try {
            g285Worker()->send('Turn '.$n);
        } catch (RuntimeException $failed) {
            $refused += $failed->getMessage() === 'Not now.' ? 1 : 0;
        }
    }
    $refuse = false;
    expect($refused)->toBe($count)
        ->and(Http::recorded())->toHaveCount($requests);
}

// The person stops the subagent, so only the run tree says it. The run of the
// session that carried the answers out did not ask: its tree is remembered all
// the same while the step waits.
it('remembers that the run that carried answers out was stopped through its tree, however many turns are refused later', function (): void {
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['search'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['run_op', 'weather']);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
    G360::calls([['run_op', ['task' => 'Run the billing Op']], ['weather', ['city' => 'Detroit']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    expect($asked)->toHaveCount(2);
    $asking = g285RunId();
    dropAfterTheAnswer(g285Worker(), $asked, [true, true]);
    $carrying = null;
    $outcome = null;
    G360::$onRequest = function () use (&$carrying, &$outcome): void {
        if ($outcome === null) {
            $carrying = g285RunId();
            $outcome = g285Cancel(g285ChildWeb(), (string) (g285ChildWeb()->run()['id'] ?? ''));
        }
    };
    G360::text('The Op is done.');
    $refused = g285Turn('send', 'Something else');
    $store = new DatabaseSessionStore(DB::connection());
    $key = g285Web()->key();
    expect($this->ran['weather'])->toBe(0)
        ->and($outcome)->toBe(CancelOutcome::Ok)
        ->and($refused?->code())->toBe('run_cancelled')
        ->and($carrying)->not->toBe($asking)
        // No flag of this session: only the mark of the tree.
        ->and($store->get($key.':cancel'))->toBeNull()
        ->and(g285Web()->thread()->decidedApprovalIdsAwaitingResult())->toContain($asked[1])
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled');

    refusedTurns(20);
    G360::$queue = [];
    G360::text('Fine.');
    g285Turn('send', 'And more');

    expect($this->ran['weather'])->toBe(0)
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled')
        ->and(G360::outputs()['call_g360_2'])->toBe(RUN_WAS_CANCELLED)
        // The newest 20, the run that asked, and the one that carried the answers out.
        ->and($store->get($key.':run-trees')['runs'])->toHaveCount(22)->toHaveKeys([$asking, (string) $carrying]);
});

it('keeps the cancel of the run that carried answers out while the step waits, however many runs are cancelled later', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    dropAfterTheAnswer(g285Worker(), $asked, [true, true]);
    $carrying = null;
    $this->during['search'] = function () use (&$carrying): void {
        $carrying = g285RunId();
        expect(g285Cancel(g285Web(), $carrying))->toBe(CancelOutcome::Ok);
    };
    // In a tree of the application, so no tree is marked.
    expect(fn () => g285Worker()->send('Something else', null, [], RunContext::root('host_run', new RunBudget(20))))->toThrow(RunNotPermitted::class);
    $store = new DatabaseSessionStore(DB::connection());
    $key = g285Web()->key().':cancel';
    $record = $store->get($key);
    // As a version that kept only the runs stored it.
    unset($record['approvals']);
    $store->put($key, $record);
    $session = g285Web();
    foreach (range(1, 40) as $n) {
        (fn () => $this->recordCancel('run_'.str_pad((string) $n, 24, '0', STR_PAD_LEFT), false))->call($session);
    }
    $this->during = [];
    G360::text('Fine.');
    g285Turn('send', 'And more');

    expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled')
        ->and($store->get($key)['runs'])->toHaveCount(21)->toHaveKey((string) $carrying);
});

it('starts the second approved call once after many refused turns when nobody stopped the run that started the first', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    dropAfterTheAnswer(g285Worker(), $asked, [true, true]);
    $store = new RefusesACurrentRead(DB::connection());
    $session = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $store, $store, runtime: app(AgentRuntime::class));
    $this->during['search'] = function () use ($store): void {
        $store->refuses = true;
    };
    expect(fn () => $session->send('Something else'))->toThrow(RuntimeException::class, 'Lock wait timeout exceeded.')
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0]);
    $this->during = [];

    refusedTurns(20);
    G360::text('Fine.');
    g285Turn('send', 'And more');
    expect($this->ran)->toBe(['search' => 1, 'weather' => 1])
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('approved');
    G360::text('Fine.');
    g285Turn('send', 'And then?');
    expect($this->ran)->toBe(['search' => 1, 'weather' => 1]);
});

/** One question about a call whose asking run has no run tree of its own, or none that is known. Returns its approval id. */
function askedWithoutATree(string $by): string
{
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    if ($by === 'a run under a context of the application') {
        G360::calls([['weather', ['city' => 'Detroit']]]);

        return g285Worker()->send('go', null, [], RunContext::root('host_run', new RunBudget(20)))->pendingApprovals()[0]->approvalId;
    }
    g285Worker()->thread()->record([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('own_1', 'weather', ['city' => 'Detroit'], 'call_g360_1')],
            toolApprovalRequests: [new ToolApprovalRequest('own_apr_1', 'own_1')]),
    ]);

    return 'own_apr_1';
}

// The run that carries the answer out ends before the call starts. The session
// then no longer knows it as its last run.
it('starts an approved call later only when the run that was to carry the answer out was not stopped', function (string $by, bool $stopped, string $lost, string $path): void {
    $asked = askedWithoutATree($by);
    dropAfterTheAnswer(g285Worker(), [$asked], [true]);
    expect(g285Web()->approvalStatus($asked))->toBe('approved');
    $carrying = null;
    $outcome = null;
    Event::listen(RunStarted::class, function (RunStarted $event) use ($stopped, &$carrying, &$outcome): void {
        if ($carrying !== null) {
            return;
        }
        $carrying = $event->runId;
        if (! $stopped) {
            throw new RuntimeException('The run ends here.');
        }
        $outcome = g285Cancel(g285Web(), $carrying);
    });
    $ended = null;
    try {
        g285Worker()->send('');
    } catch (Throwable $ended) {
    }
    expect($ended)->toBeInstanceOf($stopped ? RunNotPermitted::class : RuntimeException::class)
        ->and($outcome)->toBe($stopped ? CancelOutcome::Ok : null)
        ->and(g285RunId())->toBe($carrying)
        ->and($this->ran['weather'])->toBe(0);

    if ($lost === 'its state is gone') {
        (new DatabaseSessionStore(DB::connection()))->forget(g285Web()->key().':ephemeral');
        expect(g285Web()->run())->toBeNull();
    } else {
        refusedTurns(1);
        expect(g285RunId())->not->toBe($carrying);
    }

    if (! $stopped) {
        G360::text('Fine.');
    }
    $refused = g285Turn($path, '');
    expect($refused?->code())->toBe($stopped ? 'run_cancelled' : null)
        ->and($this->ran['weather'])->toBe($stopped ? 0 : 1)
        ->and(g285Web()->approvalStatus($asked))->toBe($stopped ? 'cancelled' : 'approved');

    foreach (['Something else', 'And more'] as $prompt) {
        G360::text('Fine.');
        expect(g285Turn('send', $prompt))->toBeNull()
            ->and($this->ran['weather'])->toBe($stopped ? 0 : 1)
            ->and(G360::outputs())->toBe(['call_g360_1' => $stopped ? RUN_WAS_CANCELLED : 'Sunny']);
    }
})->with(['a run under a context of the application', 'the application'])
    ->with(['stopped' => [true], 'not stopped' => [false]])
    ->with(['its state is gone', 'a later turn failed'])
    ->with(['send', 'stream']);

/**
 * While the run waits for the provider, the application stores a step of its
 * own with a question, and `$then` happens. The provider then fails, so the
 * run stores nothing behind that step.
 *
 * @param  Closure(string): void  $then  given the id of the run
 * @param  (Closure(string): ?string)|null  $names  called before the step is stored, gives the run id it is stored with
 */
function askedByTheApplicationMeanwhile(Closure $then, ?Closure $names = null): void
{
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    $done = false;
    G360::$onRequest = function () use ($then, $names, &$done): void {
        if ($done) {
            return;
        }
        $done = true;
        $run = g285RunId();
        $named = $names === null ? null : $names($run);
        g285Web()->thread()->record([
            new AssistantMessage('', [new ToolCall('own_1', 'weather', ['city' => 'Detroit'], 'own_1')],
                toolApprovalRequests: [new ToolApprovalRequest('own_apr_1', 'own_1')]),
        ], $named);
        $then($run);
    };
    G360::$queue[] = G360::FAIL;
    $ended = null;
    try {
        g285Worker()->send('go');
    } catch (Throwable $ended) {
    }
    expect($ended)->not->toBeNull()
        ->and($done)->toBeTrue();
    G360::$queue = [];
}

/** A person answers while the run goes on: the answer is stored, and nothing acts on it yet. */
function answeredMeanwhile(string $approvalId, ?Session $session = null): void
{
    (fn () => $this->recordDecisions([new ToolApprovalResponse($approvalId, true)]))->call($session ?? g285Web());
}

it('ends with a second Stop what a person answered after the first', function (string $first): void {
    $seen = [];
    $stopped = null;
    askedByTheApplicationMeanwhile(function (string $run) use ($first, &$seen, &$stopped): void {
        $stopped = $run;
        $first === 'of the run'
            ? $seen[] = g285Cancel(g285Web(), $run)
            : app(RunTrees::class)->cancelTree(g285Web(), ['session' => g285Web()->key(), 'run' => $run]);
        $seen[] = g285Web()->approvalStatus('own_apr_1');
        answeredMeanwhile('own_apr_1');
        $seen[] = g285Web()->approvalStatus('own_apr_1');
        $seen[] = g285Cancel(g285Web(), $run);
        $seen[] = g285Web()->approvalStatus('own_apr_1');
    });
    foreach (['Something else', 'And more'] as $prompt) {
        G360::text('Fine.');
        g285Turn('send', $prompt);
        expect($this->ran['weather'])->toBe(0);
    }

    $record = (new DatabaseSessionStore(DB::connection()))->get(g285Web()->key().':cancel');
    expect($seen)->toBe([...($first === 'of the run' ? [CancelOutcome::Ok] : []), 'pending', 'approved', CancelOutcome::Ok, 'cancelled'])
        ->and(g285Web()->approvalStatus('own_apr_1'))->toBe('cancelled')
        ->and(array_keys($record['runs'] ?? []))->toBe([$stopped])
        ->and(array_keys($record['approvals'] ?? []))->toBe(['own_apr_1'])
        // Announced once, by the first Stop of the run; one of its tree announces nothing for it.
        ->and(count(array_filter($this->events, fn (object $event): bool => $event instanceof RunCancelRequested)))->toBe($first === 'of the run' ? 1 : 0);
})->with(['of the run', 'of its tree']);

it('leaves a question open that nobody answered before the second Stop, and starts its call once', function (): void {
    askedByTheApplicationMeanwhile(function (string $run): void {
        g285Cancel(g285Web(), $run);
        g285Cancel(g285Web(), $run);
    });
    expect($this->ran['weather'])->toBe(0)
        ->and(g285Web()->approvalStatus('own_apr_1'))->toBe('pending');
    answeredMeanwhile('own_apr_1');

    foreach (['Something else', 'And more'] as $prompt) {
        G360::text('Fine.');
        g285Turn('send', $prompt);
        expect($this->ran['weather'])->toBe(1)
            ->and(g285Web()->approvalStatus('own_apr_1'))->toBe('approved');
    }
});

/** The application's question is ended: a yes to it is refused, and no later turn starts its call. */
function expectOwnQuestionEnded(): void
{
    expect(g285Web()->approvalStatus('own_apr_1'))->toBe('cancelled')
        ->and(fn () => g285Worker()->approve('own_apr_1'))->toThrow(ApprovalNotPending::class)
        ->and(test()->ran['weather'])->toBe(0);
    foreach (['Something else', 'And more'] as $prompt) {
        G360::text('Fine.');
        g285Turn('send', $prompt);
        expect(test()->ran['weather'])->toBe(0)
            ->and(g285Web()->approvalStatus('own_apr_1'))->toBe('cancelled');
    }
}

it('ends with a Stop a question the application stored with a run id, whichever run that is', function (string $named): void {
    $seen = [];
    askedByTheApplicationMeanwhile(function (string $run) use (&$seen): void {
        $seen[] = g285Web()->approvalStatus('own_apr_1');
        $seen[] = g285Cancel(g285Web(), $run);
    }, fn (string $run): string => $named === 'the stopped run' ? $run : 'run_'.str_repeat('1', 24));
    expect($seen)->toBe(['pending', CancelOutcome::Ok]);

    expectOwnQuestionEnded();
})->with(['the stopped run', 'another run']);

it('takes no yes to a question the application stores after the Stop with the id of the stopped run', function (): void {
    $seen = [];
    askedByTheApplicationMeanwhile(function () use (&$seen): void {
        $seen[] = g285Web()->approvalStatus('own_apr_1');
    }, function (string $run) use (&$seen): string {
        $seen[] = g285Cancel(g285Web(), $run);

        return $run;
    });
    expect($seen)->toBe([CancelOutcome::Ok, 'cancelled']);

    expectOwnQuestionEnded();
});

it('starts what a person answered during a run once when nobody stopped the run', function (): void {
    askedByTheApplicationMeanwhile(fn (string $run) => answeredMeanwhile('own_apr_1'));
    expect($this->ran['weather'])->toBe(0)
        ->and(g285Web()->approvalStatus('own_apr_1'))->toBe('approved');

    foreach (['Something else', 'And more'] as $prompt) {
        G360::text('Fine.');
        g285Turn('send', $prompt);
        expect($this->ran['weather'])->toBe(1);
    }
});

/** The root can start one subagent, whose one tool needs a yes. */
function withASubagentThatAsks(): void
{
    config()->set('prism-harness.agent.modes.op_runner', [
        'system_prompt' => 'You run one Op.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'skills' => [], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'run_op' => ['description' => 'Run an Op.', 'mode' => 'op_runner', 'max_steps' => 3],
    ]);
}

/** A subagent asked about one call and a person said yes; nothing acted on it yet. Returns its approval id. */
function subagentWithAStoredYes(): string
{
    withASubagentThatAsks();
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    G360::text('Root done.');
    g285Worker()->send('go');
    $asked = theSubagent()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(1);
    dropAfterTheAnswer(theSubagent(), $asked, [true]);
    expect(g285ChildWeb()->approvalStatus($asked[0]))->toBe('approved');

    return $asked[0];
}

/** The subagent's session, run by the worker. */
function theSubagent(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::run_op');
}

// The runner starts the subagent again, and that start first carries out the
// yes. The person stops it by its own id before the call starts.
it('ends the stored yes a subagent\'s start was to carry out when that start is stopped', function (): void {
    $asked = subagentWithAStoredYes();
    $parked = g285ChildWeb()->run()['id'] ?? null;
    $start = null;
    $outcome = null;
    Event::listen(RunStarted::class, function (RunStarted $event) use (&$start, &$outcome): void {
        if ($start === null && $event->sessionKey === g285ChildWeb()->key()) {
            $start = $event->runId;
            $outcome = g285Cancel(g285ChildWeb(), $start);
        }
    });
    G360::calls([['run_op', ['task' => 'Again']]]);
    G360::text('Never asked for.');
    g285Turn('send', 'again');
    expect($this->ran['weather'])->toBe(0)
        ->and($outcome)->toBe(CancelOutcome::Ok)
        ->and($start)->not->toBe($parked)
        // The start is undone: the run that asked is the current one again, and nobody stopped it.
        ->and(g285ChildWeb()->run()['id'] ?? null)->toBe($parked)
        ->and(g285ChildWeb()->cancelRequestedFor((string) $parked))->toBeFalse()
        ->and(g285ChildWeb()->approvalStatus($asked))->toBe('cancelled');

    // Started again with a new task, it asks a question of its own.
    G360::$queue = [];
    G360::calls([['run_op', ['task' => 'Once more']]]);
    G360::calls([['weather', ['city' => 'Rome']]]);
    G360::text('Root done.');
    expect(g285Turn('send', 'once more'))->toBeNull();
    $later = theSubagent()->thread()->pendingApprovalIds();
    $rows = (string) json_encode(g285ChildWeb()->thread()->storedMessages()->get()->pluck('payload'));
    expect($this->ran['weather'])->toBe(0)
        ->and($rows)->toContain('Once more')->toContain(RUN_WAS_CANCELLED)
        ->and(g285ChildWeb()->approvalStatus($asked))->toBe('cancelled')
        ->and($later)->toHaveCount(1)
        ->and($later[0])->not->toBe($asked)
        ->and(g285ChildWeb()->approvalStatus($later[0]))->toBe('pending');
    G360::text('Sunny.');
    theSubagent()->approve($later[0]);
    expect($this->ran['weather'])->toBe(1)
        ->and(g285ChildWeb()->approvalStatus($later[0]))->toBe('approved')
        ->and(g285ChildWeb()->approvalStatus($asked))->toBe('cancelled');
});

it('carries the stored yes out once when nobody stops the subagent\'s start', function (): void {
    $asked = subagentWithAStoredYes();
    foreach (['Again', 'Once more'] as $task) {
        G360::calls([['run_op', ['task' => $task]]]);
        G360::text('Child done.');
        G360::text('Root done.');
        expect(g285Turn('send', $task))->toBeNull()
            ->and($this->ran['weather'])->toBe(1)
            ->and(g285ChildWeb()->approvalStatus($asked))->toBe('approved');
    }
});

/**
 * A subagent that waits for nothing is started again. While that start waits
 * for the provider, the application stores a step of its own with a question
 * on the subagent's session, a yes to it is stored, and `$then` happens. The
 * provider then fails, so the start stores nothing and is undone.
 *
 * The session takes no decision before the start has stored its task: it is
 * refused, and nothing is stored. 'a decision' is the row a decision leaves
 * that was checked before the start and is written during it.
 *
 * @param  Closure(string): void  $then  given the id of the start
 */
function answeredWhileTheSubagentStarts(string $stored, Closure $then): void
{
    withASubagentThatAsks();
    G360::calls([['run_op', ['task' => 'Run the billing Op']]]);
    G360::text('Child done.');
    G360::text('Root done.');
    g285Worker()->send('go');
    $before = g285ChildWeb()->run()['id'] ?? null;
    $start = null;
    $refused = null;
    $done = false;
    Event::listen(RunStarted::class, function (RunStarted $event) use (&$start): void {
        if ($event->sessionKey === g285ChildWeb()->key()) {
            $start ??= $event->runId;
        }
    });
    G360::$onRequest = function () use ($stored, $then, $before, &$start, &$refused, &$done): void {
        if ($start === null || $done) {
            return;
        }
        $done = true;
        g285ChildWeb()->thread()->record([
            new AssistantMessage('', [new ToolCall('own_1', 'weather', ['city' => 'Detroit'], 'own_1')],
                toolApprovalRequests: [new ToolApprovalRequest('own_apr_1', 'own_1')]),
        ]);
        try {
            answeredMeanwhile('own_apr_1', g285ChildWeb());
        } catch (RunNotPermitted $refusal) {
            $refused = [$refusal->code(), g285ChildWeb()->approvalStatus('own_apr_1')];
        }
        $yes = new ToolResultMessage([], [new ToolApprovalResponse('own_apr_1', true)]);
        $stored === 'record()'
            ? g285ChildWeb()->thread()->record([$yes])
            : g285ChildWeb()->thread()->recordDecisions($yes, $before);
        $then($start);
    };
    G360::calls([['run_op', ['task' => 'Again']]]);
    G360::$queue[] = G360::FAIL;
    G360::text('Root done.');
    g285Turn('send', 'again');
    G360::$onRequest = null;
    G360::$queue = [];

    expect($done)->toBeTrue()
        ->and($refused)->toBe(['child_binding_missing', 'pending'])
        ->and($before)->not->toBeNull()
        ->and(g285ChildWeb()->run()['id'] ?? null)->toBe($before)
        ->and(g285ChildWeb()->thread()->storedMessages()->where('run_id', $start)->exists())->toBeFalse()
        ->and(test()->ran['weather'])->toBe(0);
}

/** One turn on the subagent's own session. */
function subagentTurn(string $prompt): ?RunNotPermitted
{
    G360::$queue = [];
    G360::text('Fine.');
    try {
        theSubagent()->send($prompt);
    } catch (RunNotPermitted $refused) {
        return $refused;
    }

    return null;
}

it('starts no call that was answered while a subagent started, when that start was stopped and then failed', function (string $stored): void {
    $outcome = null;
    answeredWhileTheSubagentStarts($stored, function (string $start) use (&$outcome): void {
        $outcome = g285Cancel(g285ChildWeb(), $start);
    });
    expect($outcome)->toBe(CancelOutcome::Ok);

    $refused = subagentTurn('');
    expect($this->ran['weather'])->toBe(0);
    if ($stored === 'a decision') {
        expect($refused?->code())->toBe('run_cancelled')
            ->and(g285ChildWeb()->approvalStatus('own_apr_1'))->toBe('cancelled');
    }

    subagentTurn('Something else');
    expect($this->ran['weather'])->toBe(0);
})->with(['a decision', 'record()']);

// A yes stored with record() starts no call of a step the application stored
// itself: only a decision does.
it('starts a call that was answered while a subagent started once when nobody stopped that start', function (): void {
    answeredWhileTheSubagentStarts('a decision', function (): void {});
    expect(g285ChildWeb()->approvalStatus('own_apr_1'))->toBe('approved');

    foreach (['', 'Something else'] as $prompt) {
        subagentTurn($prompt);
        expect($this->ran['weather'])->toBe(1);
    }
});

/**
 * The pending record with a held step whose first row holds a value no version
 * here can read.
 *
 * @param  array<string, mixed>  $record
 * @return array<string, mixed>
 */
function withAnUnreadableHeldRow(array $record): array
{
    $record['held'][0]['payload']['additional_content'] = ['__prism_class' => 'Prism\Prism\ValueObjects\NoSuchValue'];

    return $record;
}

it('stores the Stop of a run also when a held row cannot be read', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['search', 'weather']);
    G360::calls([['search', ['query' => 'tigers']], ['weather', ['city' => 'Detroit']]]);
    $asked = array_map(fn (object $request): string => $request->approvalId, g285Worker()->send('go')->pendingApprovals());
    dropAfterTheAnswer(g285Worker(), $asked, [true, true]);
    $stopped = null;
    $outcome = null;
    $this->during['search'] = function () use (&$stopped, &$outcome): void {
        $stopped = g285RunId();
        g285Web()->putPendingToolRecord(withAnUnreadableHeldRow(['run_id' => 'run_'.str_repeat('a', 24), 'calls' => [], 'journal' => [], 'tool_names' => [],
            'held' => [['type' => 'assistant', 'payload' => ['content' => '', 'tool_calls' => [], 'tool_approval_requests' => [['approval_id' => 'held_apr_1', 'tool_call_id' => 'held_1']]]]]]));
        $outcome = g285Cancel(g285Web(), $stopped);
    };
    $refused = g285Turn('send', '');
    g285Web()->putPendingToolRecord(null);

    $record = (new DatabaseSessionStore(DB::connection()))->get(g285Web()->key().':cancel');
    expect($this->ran)->toBe(['search' => 1, 'weather' => 0])
        ->and($outcome)->toBe(CancelOutcome::Ok)
        ->and($refused?->code())->toBe('run_cancelled')
        ->and(array_keys($record['runs'] ?? []))->toBe([$stopped])
        ->and($record['approvals'] ?? [])->toHaveKey($asked[1])
        ->and(g285Web()->approvalStatus($asked[1]))->toBe('cancelled');
    $this->during = [];
    G360::text('Fine.');
    g285Turn('send', 'Something else');
    expect($this->ran)->toBe(['search' => 1, 'weather' => 0]);
});

it('ends what a held step asked for also when the step cannot be read at the Stop', function (): void {
    [$run, $asked] = endedWhileItsStepIsHeld('failed', new ArrayObject);
    $record = g285Web()->pendingToolRecord() ?? [];
    g285Web()->putPendingToolRecord(withAnUnreadableHeldRow($record));
    // The step cannot be stored, and the caller is told: the Stop itself stands.
    expect(fn () => g285Cancel(g285Web(), $run))->toThrow(UnmappableContent::class)
        // The conversation does not hold the step, so it does not know the question.
        ->and(g285Web()->approvalStatus($asked))->toBe('unknown')
        ->and($this->ran['weather'])->toBe(0)
        ->and(g285Web()->heldCancelRequestedFor($run))->toBeTrue();

    // The row is readable again: the step is stored, and its call stays ended.
    g285Web()->putPendingToolRecord($record);
    foreach (['Something else', 'And more'] as $prompt) {
        G360::text('Fine.');
        g285Turn('send', $prompt);
        expect($this->ran['weather'])->toBe(0)
            ->and(G360::outputs())->toBe(['call_g360_1' => PendingTools::CANCELLED_TEXT, 'call_g360_2' => RUN_WAS_CANCELLED])
            ->and(g285Web()->approvalStatus($asked))->toBe('cancelled');
    }
});
