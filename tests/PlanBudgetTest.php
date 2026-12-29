<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Events\PlanBudgetExhausted;
use Prism\Harness\Exceptions\PlanRefused;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Plans\PlanMachine;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\Subagent;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Tests\Fixtures\Participant;
use Tests\Support\G360;

// G-366: a plan's budget is the app's choice (Wish, q_fb920047): one shared
// budget for all of a plan's steps, the per-turn budget per step (the
// default), or no plan-level budget. Driven through the public session API
// over Prism's real OpenAI handler on faked HTTP with stray requests refused.

beforeEach(function (): void {
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'lookup']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    config()->set('prism-harness.agent.modes.chat.plans', true);
    config()->set('prism-harness.plans.enabled', true);

    $this->lookups = 0;
    $this->weatherRan = 0;
    $lookups = &$this->lookups;
    $weather = &$this->weatherRan;
    app(ToolRegistry::class)->register((new Tool)->as('lookup')->for('Look something up.')->withStringParameter('q', 'Query')
        ->using(function (string $q) use (&$lookups): string {
            $lookups++;

            return 'Found';
        }));
    app(ToolRegistry::class)->register((new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$weather): string {
            $weather++;

            return 'Sunny';
        }));
});

/** Draft a plan of $count steps and have the person approve it. */
function g366Active(int $count = 3): void
{
    G360::calls([['plan_draft', ['goal' => 'Plan the trip', 'steps' => G360::steps($count)]]]);
    $pending = G360::session()->send('Plan the trip')->pendingApprovals()[0];
    G360::text('Plan approved.');
    G360::session()->approve($pending->approvalId);
}

/** One step's turn: `$lookups` lookup calls, then the report, then text: lookups + 2 model steps. */
function g366Step(int $lookups, string $summary): void
{
    for ($i = 0; $i < $lookups; $i++) {
        G360::calls([['lookup', ['q' => 'q'.$i]]]);
    }
    G360::calls([['plan_complete_step', ['summary' => $summary]]]);
    G360::text('Step done.');
}

function g366Plan(): array
{
    return G360::session()->plan()->current()?->toArray() ?? [];
}

it('keeps per_step as the default: every step gets the whole per-turn budget and nothing is recorded', function (): void {
    config()->set('prism-harness.plans.budget', null);
    g366Active(2);
    $before = count(Http::recorded());

    g366Step(3, 'one');
    expect(G360::session()->plan()->advance()->status)->toBe('ran');
    g366Step(3, 'two');
    expect(G360::session()->plan()->advance()->status)->toBe('ran');
    expect(G360::session()->plan()->advance()->status)->toBe('done');

    // 5 model steps per step turn, both taken in full.
    expect(count(Http::recorded()) - $before)->toBe(10)
        ->and($this->lookups)->toBe(6)
        ->and(G360::session()->plan()->budget())->toMatchArray(['mode' => 'per_step', 'steps' => 0])
        ->and(G360::session()->planStore()->get(G360::session()->key().':plan-budget'))->toBeNull();
});

it('ignores configured limits under per_step: they apply only to a shared budget', function (): void {
    config()->set('prism-harness.plans.budget', ['mode' => 'per_step', 'max_steps' => 1]);
    g366Active(1);
    g366Step(2, 'one');
    G360::session()->plan()->advance();

    expect($this->lookups)->toBe(2)
        ->and(G360::session()->plan()->advance()->status)->toBe('done');
});

it('keeps the per-turn step limit and the plan advance limit under none', function (): void {
    config()->set('prism-harness.plans.budget', ['mode' => 'none']);
    config()->set('prism-harness.agent.modes.chat.max_steps', 2);
    config()->set('prism-harness.plans.max_advances', 2);
    g366Active(3);
    $before = count(Http::recorded());

    // The step wants four model steps; its turn stops at the per-turn two.
    g366Step(2, 'one');
    G360::session()->plan()->advance();
    expect(count(Http::recorded()) - $before)->toBe(2)
        ->and($this->lookups)->toBe(2);

    G360::$queue = [];
    g366Step(0, 'two');
    G360::session()->plan()->advance();
    // The advance limit still stops the plan.
    $outcome = G360::session()->plan()->advance();
    expect($outcome->status)->toBe('blocked')
        ->and($outcome->reason)->toBe('budget');
});

it('stops a plan whose shared budget is spent across several steps, once, with plan_budget_exhausted', function (): void {
    Event::fake([PlanBudgetExhausted::class]);
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => 5]);
    g366Active(3);
    $before = count(Http::recorded());

    g366Step(1, 'one');                         // 3 model steps
    G360::session()->plan()->advance();
    g366Step(3, 'two');                         // wants 5; 2 are left
    G360::session()->plan()->advance();

    expect(count(Http::recorded()) - $before)->toBe(5)
        ->and($this->lookups)->toBe(3)
        ->and(G360::session()->plan()->budget())->toMatchArray(['mode' => 'shared', 'max_steps' => 5, 'steps' => 5]);

    $outcome = G360::session()->plan()->advance();
    expect($outcome->status)->toBe('blocked')
        ->and($outcome->reason)->toBe('plan_budget_exhausted')
        ->and(g366Plan()['status'])->toBe('blocked')
        ->and(g366Plan()['blockedReason'])->toBe('plan_budget_exhausted')
        ->and(g366Plan()['steps'][0]['state'])->toBe('done');
    Event::assertDispatchedTimes(PlanBudgetExhausted::class, 1);
    Event::assertDispatched(PlanBudgetExhausted::class, fn (PlanBudgetExhausted $event): bool => $event->code === 'plan_budget_exhausted' && $event->limit === 'steps' && $event->steps === 5);

    // Spent is spent: no resume, no further model call, no second event.
    expect(fn () => G360::session()->plan()->resume(RunContext::metadata(actor: 'user:ada')))
        ->toThrow(PlanRefused::class, 'cannot be resumed');
    expect(G360::session()->plan()->advance()->status)->toBe('not_active')
        ->and(count(Http::recorded()) - $before)->toBe(5);
    Event::assertDispatchedTimes(PlanBudgetExhausted::class, 1);
});

it('continues one shared ledger across an approval pause and a restart, without counting a step twice', function (): void {
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => 4]);
    g366Active(2);
    $before = count(Http::recorded());

    G360::calls([['weather', ['city' => 'Paris']]]);   // 1 model step, then the pause
    G360::session()->plan()->advance();
    $held = g366Plan()['steps'][0];
    expect($held['state'])->toBe('held')
        ->and(G360::session()->plan()->budget()['steps'])->toBe(1);

    // A new process: nothing of the ledger is held in memory.
    app()->forgetInstance(Plans::class);
    app()->singleton(Plans::class, fn (): Plans => new Plans);

    // The resumed turn may take the 3 the plan has left, not a fresh 8.
    G360::calls([['lookup', ['q' => 'a']]]);
    G360::calls([['lookup', ['q' => 'b']]]);
    G360::calls([['lookup', ['q' => 'c']]]);
    G360::calls([['lookup', ['q' => 'd']]]);
    G360::session()->decide([new ToolApprovalResponse($held['approvalIds'][0], true)], RunContext::metadata(actor: 'user:ada'));

    expect($this->weatherRan)->toBe(1)
        ->and($this->lookups)->toBe(3)
        ->and(count(Http::recorded()) - $before)->toBe(4)
        ->and(G360::session()->plan()->budget()['steps'])->toBe(4);

    G360::$queue = [];
    $outcome = G360::session()->plan()->advance();
    expect($outcome->status)->toBe('blocked')
        ->and($outcome->reason)->toBe('plan_budget_exhausted')
        ->and(count(Http::recorded()) - $before)->toBe(4);
});

it('lets only one of two concurrent advances run, and charges only the one that ran', function (): void {
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => 4]);
    g366Active(2);
    $second = null;
    $lookups = &$this->lookups;
    app(ToolRegistry::class)->register((new Tool)->as('lookup')->for('Look something up.')->withStringParameter('q', 'Query')
        ->using(function (string $q) use (&$second, &$lookups): string {
            $lookups++;
            // A second worker advances the same plan while this turn runs.
            try {
                G360::session()->plan()->advance();
                $second = 'ran';
            } catch (SessionLocked) {
                $second = 'locked';
            }

            return 'Found';
        }));

    g366Step(1, 'one');
    G360::session()->plan()->advance();

    expect($second)->toBe('locked')
        ->and(G360::session()->plan()->budget()['steps'])->toBe(3);
});

it('never grants two turns the same remainder of a shared budget', function (): void {
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => 10]);
    config()->set('prism-harness.agent.modes.chat.max_steps', 8);
    g366Active(1);
    $plans = app(Plans::class);
    $session = G360::session();
    // Two turns that both passed their locks (two workers, two processes):
    // the ledger itself holds what each was granted.
    $plan = $plans->load($session);
    $claimed = PlanMachine::claim($plan, $plan['steps'][0]['id'], 'worker', $plans->now() + 300, $plans->now());
    $plans->write($session, $claimed, $plan['revision']);

    // Each as the step's own turn, as advance() runs it.
    $serving = $plans->servingStep($session);
    $first = $plans->planTurn($session, 'run_a', RunContext::root('run_a', new RunBudget(8)), null);
    $other = $plans->planTurn($session, 'run_b', RunContext::root('run_b', new RunBudget(8)), null);
    expect($first->budget->maxSteps)->toBe(8)
        ->and($other->budget->maxSteps)->toBe(2)
        ->and(fn () => $plans->planTurn($session, 'run_c', RunContext::root('run_c', new RunBudget(8)), null))
        ->toThrow(RunNotPermitted::class, 'plan_budget_exhausted');
    $serving();
});

it('ignores budget fields the model sends and refuses a run tree handed to a shared plan step', function (): void {
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => 3]);

    // The model cannot choose a budget: a draft that carries one is refused.
    G360::calls([['plan_draft', ['goal' => 'Plan', 'steps' => G360::steps(1), 'budget' => ['mode' => 'none', 'max_steps' => 999]]]]);
    G360::text('ok');
    G360::session()->send('Plan');
    expect(G360::session()->plan()->current())->toBeNull();

    g366Active(2);
    // A per-call run tree does not widen it either: refused before any call.
    $before = count(Http::recorded());
    G360::text('unused');
    expect(fn () => G360::session()->plan()->advance(RunContext::root('host', new RunBudget(100))))
        ->toThrow(PlanRefused::class);
    expect(count(Http::recorded()))->toBe($before)
        ->and(G360::session()->plan()->budget())->toMatchArray(['mode' => 'shared', 'max_steps' => 3]);
});

it('lets host code choose a plan budget, fixes it on first use, and only lowers it after', function (): void {
    config()->set('prism-harness.plans.budget', ['mode' => 'per_step', 'max_steps' => 50]);
    g366Active(2);
    $plan = G360::session()->plan();

    $plan->useBudget(['mode' => 'shared', 'max_steps' => 2]);
    expect($plan->budget())->toMatchArray(['mode' => 'shared', 'max_steps' => 2]);

    $plan->useBudget(['mode' => 'shared', 'max_steps' => 40]);   // raising is ignored
    expect($plan->budget()['max_steps'])->toBe(2);
    expect(fn () => $plan->useBudget(['mode' => 'none']))->toThrow(PlanRefused::class);

    g366Step(2, 'one');
    G360::session()->plan()->advance();
    expect($this->lookups)->toBe(2)
        ->and(G360::session()->plan()->advance()->reason)->toBe('plan_budget_exhausted');
});

it('refuses an invalid plan budget in config before anything runs', function (mixed $budget): void {
    config()->set('prism-harness.plans.budget', $budget);

    expect(fn () => G360::session()->plan())->toThrow(InvalidArgumentException::class);
})->with([
    'unknown mode' => [['mode' => 'unlimited']],
    'shared without a limit' => [['mode' => 'shared']],
    'zero steps' => [['mode' => 'shared', 'max_steps' => 0]],
    'steps as text' => [['mode' => 'shared', 'max_steps' => '5']],
    'negative cost' => [['mode' => 'shared', 'max_steps' => 5, 'max_cost_usd' => -1]],
    'unknown key' => [['mode' => 'shared', 'max_steps' => 5, 'per_call' => true]],
    'not a map' => ['shared'],
]);

// Only the plan's own turns spend from a shared budget: the turns advance()
// runs, and the resume of an approval its held step asked for. A person
// chatting while a step waits is not the plan, and is never refused for it.

/** A shared plan whose first step paused on a weather approval after one model step. */
function g366Held(int $maxSteps): string
{
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => $maxSteps]);
    g366Active(2);
    G360::calls([['weather', ['city' => 'Paris']]]);
    G360::session()->plan()->advance();
    $step = g366Plan()['steps'][0];
    expect($step['state'])->toBe('held')
        ->and(G360::session()->plan()->budget()['steps'])->toBe(1);

    return $step['approvalIds'][0];
}

it('does not charge a shared plan for a chat turn while its step is held', function (): void {
    g366Held(10);

    G360::calls([['lookup', ['q' => 'a']]]);
    G360::calls([['lookup', ['q' => 'b']]]);
    G360::text('Unrelated answer.');
    G360::session()->send('Unrelated question');

    expect($this->lookups)->toBe(2)
        ->and(G360::session()->plan()->budget()['steps'])->toBe(1);
});

it('lets the person chat when a shared budget is spent while a step is held', function (): void {
    g366Held(1);

    G360::text('Unrelated answer.');
    expect(G360::session()->send('Unrelated question')->text())->toBe('Unrelated answer.')
        ->and(G360::session()->plan()->budget()['steps'])->toBe(1);
});

it('does not charge a shared plan for a turn while its step is claimed by no running advance', function (): void {
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => 10]);
    g366Active(1);
    $plans = app(Plans::class);
    $session = G360::session();
    // A worker claimed the step and died before its turn ran.
    $plan = $plans->load($session);
    $plans->write($session, PlanMachine::claim($plan, $plan['steps'][0]['id'], 'worker', $plans->now() + 300, $plans->now()), $plan['revision']);

    G360::calls([['lookup', ['q' => 'a']]]);
    G360::text('Unrelated answer.');
    G360::session()->send('Unrelated question');

    expect($this->lookups)->toBe(1)
        ->and(G360::session()->plan()->budget()['steps'])->toBe(0);
});

// A decision on a step whose shared budget was spent on its last step is
// accepted and acted on (G-387): acting takes no model step, so the spent
// plan grants 0 steps, not a refusal. Then the plan blocks once.
it('acts on an approval a spent shared budget holds, with no model step, and blocks the plan once', function (): void {
    Event::fake([PlanBudgetExhausted::class]);
    $held = g366Held(1);
    $before = count(Http::recorded());

    expect(fn () => G360::session()->approve($held))->toThrow(RunNotPermitted::class, 'step budget exhausted');
    expect(G360::session()->thread()->pendingApprovalIds())->toBe([])
        ->and($this->weatherRan)->toBe(1)
        ->and(count(Http::recorded()))->toBe($before)
        ->and(G360::session()->plan()->budget()['steps'])->toBe(1);

    $outcome = G360::session()->plan()->advance();
    expect($outcome->status)->toBe('blocked')
        ->and($outcome->reason)->toBe('plan_budget_exhausted');
    Event::assertDispatchedTimes(PlanBudgetExhausted::class, 1);
    expect(G360::session()->plan()->advance()->status)->toBe('not_active');
    Event::assertDispatchedTimes(PlanBudgetExhausted::class, 1);
    expect($this->weatherRan)->toBe(1)
        ->and(count(Http::recorded()))->toBe($before);
});

it('closes the run when a shared plan budget cannot be written', function (): void {
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => 10]);
    g366Active(1);
    // The durable store fails on the plan budget record, and only there.
    DB::statement("CREATE TRIGGER g366_budget_down BEFORE INSERT ON harness_session_state
        WHEN NEW.key LIKE '%:plan-budget' AND NEW.key NOT LIKE 'lock:%'
        BEGIN SELECT RAISE(ABORT, 'store down'); END");
    G360::text('unused');

    expect(fn () => G360::session()->plan()->advance())->toThrow(QueryException::class);
    expect(G360::session()->run()['status'])->toBe('failed');
});

// A subagent that needs an approval itself, in a plan step with a shared
// budget: the next advance carries the stored yes out. The turn's own hold on
// the budget does not keep the subagent from starting.
it('starts an approved subagent once in the advance that carries the yes out, and charges the plan once', function (string $limit, string $way): void {
    config()->set('prism-harness.agent.modes.research', ['system_prompt' => 'Research.', 'tools' => [], 'max_steps' => 4]);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['research']);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'research' => ['description' => 'Research something.', 'mode' => 'research'],
    ]);
    if ($limit === 'cost') {
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing', ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
    }
    config()->set('prism-harness.plans.budget', match ($limit) {
        // Just enough: one step asks, one is the subagent's, two end the turn.
        'steps' => ['mode' => 'shared', 'max_steps' => 4],
        'cost' => ['mode' => 'shared', 'max_steps' => 50, 'max_cost_usd' => 5.0],
        'neither' => ['mode' => 'shared', 'max_steps' => 50],
    });
    g366Active(1);
    $requests = count(Http::recorded());
    $record = fn (): ?array => G360::session()->planStore()->get(G360::session()->key().':plan-budget');

    G360::calls([['research', ['task' => 'Find the weather.']]]);
    G360::session()->plan()->advance();
    $asked = G360::session()->thread()->pendingApprovalIds();
    expect($asked)->toHaveCount(1)
        ->and($record()['steps'])->toBe(1)
        ->and($record()['holds'])->toBe([]);

    // The yes is stored, and nothing acts on it: the stream is dropped there.
    $stream = G360::session()->streamDecision([new ToolApprovalResponse($asked[0], true)]);
    expect($stream->current()->type)->toBe('decision_recorded');
    unset($stream);
    expect(count(Http::recorded()) - $requests)->toBe(1);

    G360::text('Sunny in Paris.');                                     // the subagent
    G360::calls([['plan_complete_step', ['summary' => 'Asked.']]]);    // the plan's own turn
    G360::text('Step done.');
    $advance = function () use ($way): ?string {
        if ($way === 'advance') {
            return G360::session()->plan()->advance()->status;
        }
        $steps = G360::session()->plan()->streamAdvance();
        foreach ($steps as $step) {
            // Read to its end.
        }

        return $steps->getReturn()->status;
    };
    expect($advance())->toBe('ran');

    $child = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::research');
    $replies = fn (): int => $child->thread()->storedMessages()->where('type', 'assistant')->count();
    expect(count(Http::recorded()) - $requests)->toBe(4)
        ->and($replies())->toBe(1)
        ->and(implode(' ', G360::outputs()))->toContain('Sunny in Paris.')
        ->and($record()['steps'])->toBe(4)
        ->and($record()['holds'])->toBe([]);
    if ($limit === 'cost') {
        // Four requests, each 10 tokens in and 5 out: 75 millionths of a dollar.
        expect($record()['cost_micros'])->toBe(300)
            ->and($record()['unmetered'])->toBe(0);
    }

    expect($advance())->toBe('done')
        ->and(count(Http::recorded()) - $requests)->toBe(4)
        ->and($replies())->toBe(1)
        ->and($record()['steps'])->toBe(4)
        ->and($record()['holds'])->toBe([]);
})->with([
    'a limit on the steps' => ['steps', 'advance'],
    'a limit on the cost' => ['cost', 'advance'],
    'neither is near' => ['neither', 'advance'],
    'a limit on the steps, as a stream' => ['steps', 'streamAdvance'],
]);

// A subagent child that pauses on an approval is resumed later on its own
// session, outside the runner. When the turn that started it spent from a
// shared plan budget, the resumed child spends from the same one.

function g366ChildModes(): void
{
    config()->set('prism-harness.agent.modes.research', [
        'system_prompt' => 'Research.', 'tools' => ['weather'], 'requires_approval' => ['weather'], 'max_steps' => 4,
    ]);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'research' => ['description' => 'Research something.', 'mode' => 'research'],
    ]);
}

/** A plan step that delegates; the child pauses on weather. Returns the child session and its approval id. */
function g366PausedChild(int $maxSteps): array
{
    g366ChildModes();
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => $maxSteps]);
    g366Active(1);
    G360::calls([['research', ['task' => 'Find the weather.']]]);   // parent
    G360::calls([['weather', ['city' => 'Paris']]]);                 // child: pauses
    G360::calls([['plan_complete_step', ['summary' => 'Asked.']]]);  // parent
    G360::text('Step done.');                                        // parent
    G360::session()->plan()->advance();

    $child = app(PrismHarness::class)
        ->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::research');
    $pending = $child->thread()->pendingApprovalIds();
    expect($pending)->toHaveCount(1)
        ->and(G360::session()->plan()->budget()['steps'])->toBe(4);

    return [$child, $pending[0]];
}

it('charges a child resumed outside the runner to the shared plan budget it was started under', function (): void {
    [$child, $id] = g366PausedChild(10);

    G360::text('Child answer.');
    $child->approve($id);

    expect($this->weatherRan)->toBe(1)
        ->and(G360::session()->plan()->budget()['steps'])->toBe(5);
});

it('acts on an approval for a child whose shared plan budget is spent, with no model step', function (): void {
    [$child, $id] = g366PausedChild(4);
    $before = count(Http::recorded());

    expect(fn () => $child->approve($id))->toThrow(RunNotPermitted::class, 'step budget exhausted');
    expect($child->thread()->pendingApprovalIds())->toBe([])
        ->and($this->weatherRan)->toBe(1)
        ->and(count(Http::recorded()))->toBe($before)
        ->and(G360::session()->plan()->budget()['steps'])->toBe(4);
});

it('charges a host-supplied run context on a resumed child to the shared plan budget, never around it', function (): void {
    [$child, $id] = g366PausedChild(10);

    G360::text('Child answer.');
    $child->approve($id, true, null, RunContext::root('host_root', new RunBudget(100)));

    expect($this->weatherRan)->toBe(1)
        ->and(G360::session()->plan()->budget()['steps'])->toBe(5);
});

it('acts on a host-supplied run context on a child whose shared plan budget is spent, with no model step', function (): void {
    [$child, $id] = g366PausedChild(4);
    $before = count(Http::recorded());

    expect(fn () => $child->approve($id, true, null, RunContext::root('host_root', new RunBudget(100))))
        ->toThrow(RunNotPermitted::class, 'step budget exhausted');
    expect($child->thread()->pendingApprovalIds())->toBe([])
        ->and($this->weatherRan)->toBe(1)
        ->and(count(Http::recorded()))->toBe($before)
        ->and(G360::session()->plan()->budget()['steps'])->toBe(4);
});

it('charges a new message to a child session to the shared plan budget it was started under', function (): void {
    [$child] = g366PausedChild(10);

    G360::text('Child answer.');
    $child->send('New question');

    expect(G360::session()->plan()->budget()['steps'])->toBe(5);
});

it('settles the run tree hold when a streamed child resume fails on the plan budget write', function (): void {
    [$child, $id] = g366PausedChild(10);
    $tree = $child->childTree();
    expect($tree)->not->toBeNull();
    DB::statement("CREATE TRIGGER g366_budget_down_i BEFORE INSERT ON harness_session_state
        WHEN NEW.key LIKE '%:plan-budget' AND NEW.key NOT LIKE 'lock:%'
        BEGIN SELECT RAISE(ABORT, 'store down'); END");
    DB::statement("CREATE TRIGGER g366_budget_down_u BEFORE UPDATE ON harness_session_state
        WHEN NEW.key LIKE '%:plan-budget' AND NEW.key NOT LIKE 'lock:%'
        BEGIN SELECT RAISE(ABORT, 'store down'); END");
    G360::text('unused');

    expect(fn () => iterator_to_array($child->streamDecision([new ToolApprovalResponse($id, true)]), false))
        ->toThrow(QueryException::class);
    $record = $child->planStore()->get($tree['session'].':run-tree:'.$tree['run']);
    expect($record['holds'])->toBe([]);
});

// G-387 round 10 item 1 (Py F1): a child whose runner start failed after
// commit (b), with its undo failing too, still reads the plan ledger it was
// last CONFIRMED with, so a later host-driven start keeps it and the child's
// host turns keep spending from that plan's shared budget.
it('keeps a child on its confirmed shared plan budget after a failed start whose undo failed', function (): void {
    [$child, $id] = g366PausedChild(10);
    G360::text('Child answer.');
    $child->approve($id);
    $fresh = fn () => app(PrismHarness::class)
        ->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::research');
    $ledger = $fresh()->childPlanLedger();
    $tree = $fresh()->childTree();
    expect($ledger)->not->toBeNull()->and($tree)->not->toBeNull();

    // A direct start under a context the host built fails after (b); its undo fails too.
    $failing = true;
    app(ToolRegistry::class)->registerProvider(function ($session) use (&$failing): array {
        if ($failing && str_contains($session->key(), '::sub::research')) {
            // The outage begins once (b) has written: its undo fails too.
            foreach (['UPDATE', 'DELETE'] as $op) {
                DB::statement("CREATE TRIGGER IF NOT EXISTS g387_undo_{$op} BEFORE {$op} ON harness_session_state
                    WHEN OLD.key LIKE '%::sub::research:child' BEGIN SELECT RAISE(ABORT, 'store down'); END");
            }

            throw new RuntimeException('provider down');
        }

        return [];
    }, name: 'g387-flaky');
    $research = new Subagent('research', 'Research something.', 'research', new RunBudget(3));
    $host = 'run_'.str_repeat('f', 24);
    $failed = app(SubagentRunner::class)->run($research, G360::session(), RunContext::root($host, new RunBudget(8)), $host, 'Again');
    $failing = false;
    DB::statement('DROP TRIGGER IF EXISTS g387_undo_UPDATE');
    DB::statement('DROP TRIGGER IF EXISTS g387_undo_DELETE');
    expect($failed->outcome->value)->toBe('failed')
        ->and($fresh()->childBinding())->toBeNull()
        ->and($fresh()->childPlanLedger())->toBe($ledger)
        ->and($fresh()->childTree())->toBe($tree);

    // The next host-driven start keeps both.
    G360::text('Again answer.');
    $again = app(SubagentRunner::class)->run($research, G360::session(), RunContext::root($host, new RunBudget(8)), $host, 'Again');
    expect($again->outcome->value)->toBe('completed')
        ->and($fresh()->childPlanLedger())->toBe($ledger)
        ->and($fresh()->childTree())->toBe($tree);

    // A host turn on the child spends from the same plan ledger.
    $steps = G360::session()->plan()->budget()['steps'];
    G360::text('Child answer 2.');
    $fresh()->send('New question');
    expect(G360::session()->plan()->budget()['steps'])->toBe($steps + 1);
});
