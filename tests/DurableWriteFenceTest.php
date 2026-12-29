<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Fallback\FallbackTimer;
use Prism\Harness\Fallback\LimitWindows;
use Prism\Harness\Models\Thread;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Support\DurableFence;
use Prism\Harness\Support\RunLeases;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;
use Tests\Support\G360;

require_once __DIR__.'/Support/PendingFixtures.php';

// A durable write made on a run's behalf lands only while the run holds its
// session lease. Each row lets the run reach the write, then has another
// worker take the session (and, where it has one, write its own value) just
// before the write's transaction opens. The stale run then writes NOTHING:
// the key holds the new holder's bytes, and every other key the stale run
// tries to write afterwards keeps the bytes it had.

final class TakeoverFence extends DurableFence
{
    public ?string $target = null;

    public int $skip = 0;

    /** @var (Closure(): void)|null the new holder's own write, after it takes the session */
    public ?Closure $newHolder = null;

    public bool $stale = false;

    /** The session whose lease was taken: another run's writes, under a lease it still holds, land. */
    public ?string $taken = null;

    /** @var array<string, ?string> every key the stale run tried to write, with its bytes then */
    public array $after = [];

    #[Override]
    protected function beforeTransaction(array $lease, string $storeKey): void
    {
        if ($this->stale) {
            if ($lease['key'] === $this->taken && ! array_key_exists($storeKey, $this->after)) {
                $this->after[$storeKey] = fenceBytes($storeKey);
            }

            return;
        }
        if ($storeKey !== $this->target || $this->skip-- > 0) {
            return;
        }
        $this->stale = true;
        $this->taken = $lease['key'];
        RunLeases::take($lease['key'], 'another-worker', RunLeases::nowMs() + 600_000);
        if ($this->newHolder !== null) {
            ($this->newHolder)();
        }
        $this->after[$storeKey] = fenceBytes($storeKey);
    }
}

/** What one key holds: its stored bytes, or for a thread link the link's columns. */
function fenceBytes(string $storeKey): ?string
{
    if (str_ends_with($storeKey, ':thread-link')) {
        $thread = DB::table('harness_threads')->where('scope', 'like', '%::sub::%')->first(['parent_thread_id', 'root_run_id']);

        return json_encode([$thread?->parent_thread_id, $thread?->root_run_id]);
    }
    $payload = DB::table('harness_session_state')->where('key', $storeKey)->value('payload');

    return is_string($payload) ? $payload : null;
}

function takeoverAt(string $storeKey, int $skip = 0, ?Closure $newHolder = null): TakeoverFence
{
    $fence = new TakeoverFence;
    $fence->target = $storeKey;
    $fence->skip = $skip;
    $fence->newHolder = $newHolder;
    app()->instance(DurableFence::class, $fence);

    return $fence;
}

/** The new holder's own value for a key, written as the host would, with no run. */
function newHolderWrites(string $storeKey): Closure
{
    return static function () use ($storeKey): void {
        app(SessionStoreManager::class)->durable()->put($storeKey, ['written_by' => 'the new holder']);
    };
}

/** Run the entry; a stale run is refused somewhere inside it, which is fine. */
function asStaleRun(Closure $entry): void
{
    try {
        $entry();
    } catch (Throwable) {
    }
}

/** The run reached the fence, the takeover happened, and nothing it wrote after landed. */
function expectNothingWritten(TakeoverFence $fence): void
{
    expect($fence->stale)->toBeTrue();
    foreach ($fence->after as $storeKey => $bytes) {
        expect(fenceBytes($storeKey))->toBe($bytes, "the stale run wrote {$storeKey}");
    }
}

beforeEach(function (): void {
    app()->instance(FallbackWire::class, new FallbackWire);
    app()->instance(FallbackTimer::class, new FakeTimer);
    app()->instance(PendingProbe::class, new PendingProbe);
    app(LimitWindows::class)->flush();
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('resolves the checking fence by default', function (): void {
    expect(get_class(app(DurableFence::class)))->toBe(DurableFence::class);
});

it('writes no held call for a stale run, and starts nothing', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $key = $session->key().':pending-tools';
    $fence = takeoverAt($key, newHolder: newHolderWrites($key));

    asStaleRun(fn () => $session->send('write'));

    expectNothingWritten($fence);
    expect(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']))
        ->and(probe()->starts)->toBe(0);
});

it('writes no held step for a stale run', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $key = $session->key().':pending-tools';
    $fence = takeoverAt($key, skip: 1, newHolder: newHolderWrites($key));

    asStaleRun(fn () => $session->send('write'));

    expectNothingWritten($fence);
    expect(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']));
});

it('settles nothing for a stale completion, and drops no held call', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'done'))->install();
    $session = pendingSession();
    $session->send('write');
    $key = $session->key().':pending-tools';
    $held = fenceBytes($key);
    $fence = takeoverAt($key);

    asStaleRun(fn () => $session->completeTool(probe()->capabilities[0], 'written'));

    expectNothingWritten($fence);
    expect(fenceBytes($key))->toBe($held)
        ->and(pwire()->models())->toBe(['gpt-a']);
});

it('writes no run-tree membership for a stale run', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'hello'))->install();
    $session = pendingSession();
    $key = $session->key().':run-trees';
    $fence = takeoverAt($key, newHolder: newHolderWrites($key));

    asStaleRun(fn () => $session->send('hi'));

    expectNothingWritten($fence);
    expect(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']));
});

it('writes no held-cancel mark for a stale cancel', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');
    $runId = $session->run()['id'];
    $session->failRun($runId, 'listener');
    $key = $session->key().':held-cancel';
    $fence = takeoverAt($key, newHolder: newHolderWrites($key));

    asStaleRun(fn () => $session->cancel($runId));

    expectNothingWritten($fence);
    expect(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']));
});

it('writes no task claim and releases none for a stale run', function (string $at): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->reply('gpt-a', 200, fakeOpenaiText('gpt-a', 'done'))->install();
    $session = pendingSession();
    $tasks = $session->tasks();
    $tasks->add('one');
    $tasks->claim('worker-1', 600);
    $key = $session->key().':tasks';
    if ($at === 'complete') {
        $session->send('write', context: RunContext::metadata(null, 'worker-1'));
    }
    $fence = takeoverAt($key, newHolder: newHolderWrites($key));

    asStaleRun(fn () => $at === 'hold'
        ? $session->send('write', context: RunContext::metadata(null, 'worker-1'))
        : $session->completeTool(probe()->capabilities[0], 'written', RunContext::metadata(null, 'worker-2')));

    expectNothingWritten($fence);
    expect(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']));
})->with(['hold', 'complete']);

it('lets the host write its own task list with no run', function (): void {
    $session = pendingSession();
    $fence = takeoverAt($session->key().':tasks');

    $task = $session->tasks()->add('mine');

    expect($fence->stale)->toBeFalse()
        ->and($session->tasks()->find($task->id)?->instruction)->toBe('mine');
});

it('lands a cancel from a worker holding no lease while another holds the session', function (): void {
    pwire()->reply('gpt-a', 200, fakeOpenaiCall('write_report'))->install();
    $session = pendingSession();
    $session->send('write');
    $runId = $session->run()['id'];

    $outcome = pendingSession()->fencedLock(fn (): CancelOutcome => pendingSession()->cancel($runId));

    expect($outcome)->toBe(CancelOutcome::Ok)
        ->and(pendingSession()->cancelRequestedFor($runId))->toBeTrue();
});

// A runner start writes the child's binding, its thread link and a hold on
// the child's step budget. A stale start writes none of them, and refunds
// nothing: a hold it took before it went stale stays counted.

function fenceRunnerSetup(int $workerSteps = 2): Session
{
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', []);
    config()->set('prism-harness.agent.modes.chat.max_steps', 8);
    config()->set('prism-harness.agent.modes.chat.subagents', [
        'worker' => ['description' => 'Work.', 'mode' => 'work', 'max_steps' => $workerSteps],
    ]);
    config()->set('prism-harness.agent.modes.work', [
        'system_prompt' => 'Work.', 'tools' => ['echo'], 'skills' => [], 'max_steps' => 8, 'requires_approval' => [],
    ]);
    app(ToolRegistry::class)->register((new Tool)->as('echo')->for('Echo.')->withStringParameter('text', 'Text')
        ->using(fn (string $text): string => $text));
    G360::calls([['worker', ['task' => 'First']]]);   // root
    G360::calls([['echo', ['text' => 'First']]]);      // child: 1
    G360::text('Done First.');                         // child: 2
    G360::text('Fine.');                               // root

    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

function fenceChildKey(string $suffix): string
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::worker')->key().$suffix;
}

it('writes no child binding for a stale start, and refunds no hold', function (): void {
    $root = fenceRunnerSetup();
    $key = fenceChildKey(':child');
    $fence = takeoverAt($key, newHolder: newHolderWrites($key));

    asStaleRun(fn () => $root->send('Go'));

    expectNothingWritten($fence);
    expect(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']))
        // The start's own restore of the budget hold reached the fence too.
        ->and(array_keys($fence->after))->toContain(fenceChildKey(':delegation-steps'));
});

it('writes no thread link for a stale start, and undoes nothing', function (): void {
    $root = fenceRunnerSetup();
    $fence = takeoverAt(fenceChildKey(':thread-link'));
    // A link written and then undone ends where it began, so the writes
    // themselves are counted: a stale start makes none.
    $staleLinks = 0;
    Thread::saving(function (Thread $thread) use ($fence, &$staleLinks): void {
        if ($fence->stale && $thread->isDirty(['parent_thread_id', 'root_run_id'])) {
            $staleLinks++;
        }
    });

    asStaleRun(fn () => $root->send('Go'));

    expectNothingWritten($fence);
    expect($staleLinks)->toBe(0)
        // The start's undo reached the fence for the binding it restores.
        ->and(array_keys($fence->after))->toContain(fenceChildKey(':child'));
});

it('settles nothing back to the child budget for a stale run', function (): void {
    $root = fenceRunnerSetup();
    $key = fenceChildKey(':delegation-steps');
    $fence = takeoverAt($key, newHolder: newHolderWrites($key));

    asStaleRun(fn () => $root->send('Go'));

    expectNothingWritten($fence);
    expect(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']));
});

it('keeps a hold a stale start takes on the child budget: over-counting fails safe', function (): void {
    $child = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::worker');
    $key = $child->key().':delegation-steps';

    $child->fencedLock(function (Session $child): void {
        RunLeases::take($child->key(), 'another-worker', RunLeases::nowMs() + 600_000);
        app(RunTrees::class)->commitChild($child, 'dlg_stale', 3, static fn (): Closure => static function (): void {});
    });

    expect(json_decode((string) fenceBytes($key), true))->toMatchArray(['planId' => 'dlg_stale']);
});

it('refunds no budget hold when a stale run undoes its start', function (): void {
    $child = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::worker');
    $key = $child->key().':delegation-steps';
    $undo = $child->fencedLock(fn (Session $child): ?Closure => app(RunTrees::class)->commitChild($child, 'dlg_undo', 3, static fn (): Closure => static function (): void {}));
    $held = fenceBytes($key);
    $fence = takeoverAt($key);

    $child->fencedLock(function () use ($undo): void {
        asStaleRun(fn () => $undo());
    });

    expectNothingWritten($fence);
    expect(fenceBytes($key))->toBe($held)
        ->and(json_decode((string) $held, true))->toMatchArray(['planId' => 'dlg_undo']);
});

// A run tree's budget record is credited only under the lease of the run
// that spends from it: a hold a stale run took stays, and is charged in
// full once it expires. Its bytes are read the moment the lease is taken.

/** The run tree budget record's stored bytes (its cancel mark aside). */
function runTreeBytes(): ?string
{
    $payload = DB::table('harness_session_state')->where('key', 'like', '%:run-tree:%')
        ->where('key', 'not like', '%:cancelled')->value('payload');

    return is_string($payload) ? $payload : null;
}

it('settles nothing to the run tree when a stale run ends its turn, and the run gets session_lock_lost', function (): void {
    // Room for a turn of the host's own on the child once the runner's is done.
    $root = fenceRunnerSetup(workerSteps: 4);
    $root->send('Go');
    $child = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat::sub::worker');
    G360::text('Again.');
    $tree = $turn = null;
    // The child's own count is settled first as the turn ends; the session
    // is another worker's from there on.
    $fence = takeoverAt(fenceChildKey(':delegation-steps'), newHolder: function () use ($child, &$tree, &$turn): void {
        $tree = runTreeBytes();
        $turn = $child->run()['id'] ?? null;
    });

    $error = staleError(fn () => $child->send('Once more'));

    expect($fence->stale)->toBeTrue()
        // The turn holds part of the tree when the session is taken.
        ->and(json_decode((string) $tree, true)['holds'] ?? [])->toHaveKey((string) $turn)
        ->and(runTreeBytes())->toBe($tree)
        ->and($error)->toBeInstanceOf(SessionLockLost::class);
});

it('returns no run tree hold when a stale start is undone, and the start fails on the lost lease', function (string $at): void {
    $root = fenceRunnerSetup();
    $tree = null;
    $fence = takeoverAt(fenceChildKey($at), newHolder: function () use (&$tree): void {
        $tree = runTreeBytes();
    });

    // The root's tool reports the start's failure to the model.
    asStaleRun(fn () => $root->send('Go'));

    expect($fence->stale)->toBeTrue()
        ->and(json_decode((string) $tree, true)['holds'] ?? [])->not->toBe([])
        ->and(runTreeBytes())->toBe($tree)
        ->and(implode("\n", G360::outputs()))->toContain('subagent failed before it made a call.')
        ->and(implode("\n", G360::outputs()))->not->toContain('SessionLockLost');
})->with([':child', ':thread-link']);

/** A plans session over the G360 fake, the session's plan key, and the run's last error. */
function planFenceSession(): Session
{
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    config()->set('prism-harness.agent.modes.chat.plans', true);
    config()->set('prism-harness.plans.enabled', true);
    if (! in_array('weather', app(ToolRegistry::class)->names(), true)) {
        app(ToolRegistry::class)->register((new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(fn (string $city): string => 'Sunny'));
    }

    return G360::session();
}

/** Draft a plan and have the person approve it, as the host would. */
function planFenceActive(Session $session): void
{
    G360::calls([['plan_draft', ['goal' => 'Plan the trip', 'steps' => G360::steps(2)]]]);
    $pending = $session->send('Plan the trip')->pendingApprovals()[0];
    G360::text('Plan approved.');
    $session->approve($pending->approvalId);
}

/** The error a stale run's entry ended with. */
function staleError(Closure $entry): ?Throwable
{
    try {
        $entry();
    } catch (Throwable $failure) {
        return $failure;
    }

    return null;
}

it('writes no plan record for a stale draft, and the run gets session_lock_lost', function (): void {
    $session = planFenceSession();
    $key = $session->key().':plan';
    $fence = takeoverAt($key, newHolder: newHolderWrites($key));
    G360::calls([['plan_draft', ['goal' => 'Plan the trip', 'steps' => G360::steps(2)]]]);

    $error = staleError(fn () => $session->send('Plan the trip'));

    expectNothingWritten($fence);
    expect($error)->toBeInstanceOf(SessionLockLost::class)
        ->and(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']));
});

it('writes no plans index entry for a stale run, and the run gets session_lock_lost', function (): void {
    $session = planFenceSession();
    $fence = takeoverAt(Plans::INDEX_KEY);
    G360::calls([['plan_draft', ['goal' => 'Plan the trip', 'steps' => G360::steps(2)]]]);

    $error = staleError(fn () => $session->send('Plan the trip'));

    expectNothingWritten($fence);
    expect($error)->toBeInstanceOf(SessionLockLost::class)
        ->and(fenceBytes(Plans::INDEX_KEY))->toBeNull();
});

it('saves nothing a stale plan tool writes, and the tool returns the lock refusal', function (): void {
    $session = planFenceSession();
    config()->set('prism-harness.plans.require_approval', false);
    $key = $session->key().':plan';

    $result = $session->fencedLock(function (Session $session): mixed {
        $draft = collect(app(Plans::class)->tools($session, 'chat'))->first(fn (Tool $tool): bool => $tool->name() === 'plan_draft');
        // Another worker takes the session while this run's tool works.
        RunLeases::take($session->key(), 'another-worker', RunLeases::nowMs() + 600_000);

        return $draft->handle(goal: 'Plan the trip', steps: G360::steps(2));
    });

    expect($result)->toBe('session_lock_lost: the harness run no longer owns the session lock.')
        ->and(fenceBytes($key))->toBeNull()
        ->and(fenceBytes(Plans::INDEX_KEY))->toBeNull();
});

it('writes no plan at turn start for a stale run, and asks the model nothing', function (): void {
    $session = planFenceSession();
    G360::calls([['plan_draft', ['goal' => 'Plan the trip', 'steps' => G360::steps(2)]]]);
    $session->send('Plan the trip');
    $key = $session->key().':plan';
    $held = fenceBytes($key);
    $requests = count(Http::recorded());
    $fence = takeoverAt($key);
    G360::text('Never asked.');

    $error = staleError(fn () => $session->send('Something else'));

    expectNothingWritten($fence);
    expect($error)->toBeInstanceOf(SessionLockLost::class)
        ->and(fenceBytes($key))->toBe($held)
        ->and(count(Http::recorded()))->toBe($requests);
});

it('writes no plan when a stale run parks', function (): void {
    $session = planFenceSession();
    planFenceActive($session);
    $key = $session->key().':plan';
    $fence = takeoverAt($key, newHolder: newHolderWrites($key));
    G360::calls([['weather', ['city' => 'Paris']]]);

    $error = staleError(fn () => $session->plan()->advance());

    expectNothingWritten($fence);
    expect($error)->toBeInstanceOf(SessionLockLost::class)
        ->and(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']));
});

it('settles nothing to a shared plan budget when a stale run ends its turn', function (): void {
    $session = planFenceSession();
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => 5]);
    planFenceActive($session);
    $key = $session->key().':plan-budget';
    $fence = takeoverAt($key, newHolder: newHolderWrites($key));
    G360::text('Shall I go on?');

    $error = staleError(fn () => $session->plan()->advance());

    expectNothingWritten($fence);
    expect($error)->toBeInstanceOf(SessionLockLost::class)
        ->and(fenceBytes($key))->toBe(json_encode(['written_by' => 'the new holder']));
});

it('lets the host write its own plan with no run', function (): void {
    $session = planFenceSession();
    planFenceActive($session);
    $fence = takeoverAt($session->key().':plan');

    $session->plan()->cancel(RunContext::metadata(actor: 'user:ada'));

    expect($fence->stale)->toBeFalse()
        ->and($session->plan()->current()?->toArray()['status'])->toBe('cancelled');
});
