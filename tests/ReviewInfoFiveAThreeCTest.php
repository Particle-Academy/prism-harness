<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Illuminate\Contracts\Concurrency\Driver;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Plans\Plans;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Subagents\RunTrees;
use Prism\Harness\Subagents\SubagentRunner;
use Prism\Harness\Support\RunHooks;
use Prism\Harness\Support\StepRows;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Support\G360;

// G-387 round-16 final review, Info 5a and Info 3c (PHP, the reference).
//
//  5a. An ungated call core runs in a CHILD PROCESS (a `concurrent()` tool:
//      core's Concurrency::run) gets the same write-ahead journal row as one
//      it runs in-process, written by the PARENT before the call is
//      dispatched: the child holds none of the runtime's hooks. A crash or a
//      store failure then never leaves the call with no outcome; it replays
//      as interrupted. A journal write that fails stops the call before it
//      runs.
//  3c. An approval nobody decided whose call the HOST answered with a
//      result of its own reads `answered_by_host`, not `superseded`: nothing
//      replaced the step, the host supplied the outcome.
//
// The child process is simulated by a Concurrency driver that runs each task
// with RunHooks emptied, as a fresh `php artisan` process would see it. No
// request leaves the process: G360 refuses stray requests and fakes each one.

const I5_INTERRUPTED = 'Tool call was interrupted, it may have run';
const I5_REPLACED = 'Tool call was not run because a later step replaced it';

/** Run each task as a child process would: none of the parent's run hooks. */
final class I5ChildMemoryDriver implements Driver
{
    /** @var list<int> journal rows stored when each batch was dispatched */
    public static array $journaledAtDispatch = [];

    public function run(Closure|array $tasks, CarbonInterval|int|null $timeout = null): array
    {
        self::$journaledAtDispatch[] = ThreadMessage::query()->get()
            ->filter(fn (ThreadMessage $row): bool => isset($row->payload[StepRows::JOURNAL]))->count();
        $hooks = new ReflectionClass(RunHooks::class);
        $saved = [$hooks->getStaticPropertyValue('runs'), $hooks->getStaticPropertyValue('hooks')];
        $hooks->setStaticPropertyValue('runs', null);
        $hooks->setStaticPropertyValue('hooks', []);
        try {
            $out = [];
            foreach (is_array($tasks) ? $tasks : [$tasks] as $key => $task) {
                $out[$key] = $task();
            }

            return $out;
        } finally {
            $hooks->setStaticPropertyValue('runs', $saved[0]);
            $hooks->setStaticPropertyValue('hooks', $saved[1]);
        }
    }

    public function defer(Closure|array $tasks): DeferredCallback
    {
        throw new LogicException('Not used.');
    }
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake([]);
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'echo', 'together']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    foreach ([ModeRegistry::class, PrismHarness::class, AgentRuntime::class, SubagentRunner::class, RunTrees::class, Plans::class] as $class) {
        app()->forgetInstance($class);
    }
    I5ChildMemoryDriver::$journaledAtDispatch = [];
    Concurrency::extend('i5-child-memory', fn (): Driver => new I5ChildMemoryDriver);
    config()->set('concurrency.default', 'i5-child-memory');
    Concurrency::forgetInstance('i5-child-memory');
    $this->ran = [];
    $this->together = [];
    $ran = &$this->ran;
    $together = &$this->together;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran[] = $city;

                return "Sunny in {$city}";
            }),
        (new Tool)->as('echo')->for('Echo.')->withStringParameter('text', 'Text')
            ->using(fn (string $text): string => "echo:{$text}"),
        (new Tool)->as('together')->for('Runs in a child process.')->withStringParameter('text', 'Text')
            ->using(function (string $text) use (&$together): string {
                $together[] = $text;

                return "together:{$text}";
            })->concurrent(),
    ]);
});

afterEach(function (): void {
    ThreadMessage::flushEventListeners();
});

function i5Session(): Session
{
    return G360::session('Ada');
}

/** What a write did: `recorded`, `locked`, a refusal code, or the exception's class. */
function i5Try(Closure $write): string
{
    try {
        $write();

        return 'recorded';
    } catch (SessionLocked) {
        return 'locked';
    } catch (ApprovalNotPending $refused) {
        return $refused->code();
    } catch (RunNotPermitted $refused) {
        return 'run_not_permitted:'.$refused->code();
    } catch (Throwable $other) {
        return $other::class;
    }
}

/** The outputs the model was last sent, in order. @return list<string> */
function i5Told(): array
{
    $told = [];
    foreach (G360::lastRequest()['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call_output') {
            $told[] = (string) $item['output'];
        }
    }

    return $told;
}

/** Whether every tool call of the last request has exactly one output. */
function i5RequestAnswersEveryCall(): bool
{
    $calls = [];
    $outputs = [];
    foreach (G360::lastRequest()['input'] ?? [] as $item) {
        if (($item['type'] ?? null) === 'function_call') {
            $calls[] = $item['call_id'];
        }
        if (($item['type'] ?? null) === 'function_call_output') {
            $outputs[] = $item['call_id'];
        }
    }
    sort($calls);
    sort($outputs);

    return $calls === $outputs;
}

/** @return int journal rows left standing on the session's thread */
function i5StandingJournal(): int
{
    return i5Session()->thread()->storedMessages()->get()
        ->filter(fn (ThreadMessage $row): bool => isset($row->payload[StepRows::JOURNAL]))->count();
}

// ---------------------------------------------------------------------------
// Info 5a. Child-process ungated calls are journaled by the parent.
// ---------------------------------------------------------------------------

it('journals an ungated call core runs in a child process, from the parent, before it is dispatched', function (string $path): void {
    G360::calls([['together', ['text' => 'hi'], 'call_together']]);
    G360::text('Done.');

    $turn = i5Try(fn () => $path === 'send' ? i5Session()->send('Together hi.')
        : iterator_to_array(i5Session()->streamSteps('Together hi.'), false));

    expect($turn)->toBe('recorded')
        ->and($this->together)->toBe(['hi'])
        ->and(I5ChildMemoryDriver::$journaledAtDispatch)->toBe([1])
        // Its result is durable, so its journal row went with that write.
        ->and(i5StandingJournal())->toBe(0);
})->with(['send', 'streamSteps']);

it('never leaves a child-process ungated call that ran without an outcome when its results write fails (5a, T4 shape)', function (string $path): void {
    G360::calls([['together', ['text' => 'hi'], 'call_together'], ['weather', ['city' => 'Paris'], 'call_paris']]);
    ThreadMessage::creating(function (ThreadMessage $row): void {
        foreach ($row->payload['tool_results'] ?? [] as $entry) {
            if (($entry['result'] ?? null) === 'together:hi') {
                throw new RuntimeException('store down');
            }
        }
    });
    $turn = i5Try(fn () => $path === 'send' ? i5Session()->send('Together hi and the weather.')
        : iterator_to_array(i5Session()->streamSteps('Together hi and the weather.'), false));
    ThreadMessage::flushEventListeners();

    G360::text('Next.');
    i5Try(fn () => i5Session()->send('Go on.'));

    expect($turn)->not->toBe('recorded')
        ->and($this->together)->toBe(['hi'])
        ->and(i5Told())->toContain(I5_INTERRUPTED)
        ->and(i5RequestAnswersEveryCall())->toBeTrue()
        ->and($this->ran)->toBe([]);
})->with(['send', 'streamSteps']);

it('does not run a child-process ungated call whose journal row cannot be written', function (): void {
    G360::calls([['together', ['text' => 'hi'], 'call_together']]);
    ThreadMessage::creating(function (ThreadMessage $row): void {
        if (isset($row->payload[StepRows::JOURNAL])) {
            throw new RuntimeException('store down');
        }
    });

    $turn = i5Try(fn () => i5Session()->send('Together hi.'));

    expect($turn)->not->toBe('recorded')
        ->and($this->together)->toBe([]);
});

it('journals nothing for a gated call that runs in a child process: it has its own started row', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'together']);
    app()->forgetInstance(ModeRegistry::class);
    G360::calls([['together', ['text' => 'hi'], 'call_together']]);

    $pending = i5Session()->send('Together hi.')->pendingApprovals();

    expect($pending)->toHaveCount(1)
        ->and($this->together)->toBe([])
        ->and(i5StandingJournal())->toBe(0);
});

// ---------------------------------------------------------------------------
// Info 3c. A call the host answered reads answered_by_host.
// ---------------------------------------------------------------------------

it('reads an undecided approval whose call the host answered as answered_by_host, never superseded (3c)', function (): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = i5Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;

    i5Session()->thread()->record([new ToolResultMessage([new ToolResult('call_paris', 'weather', ['city' => 'Paris'], 'Done by hand.')])]);

    expect(i5Session()->approvalStatus($approval))->toBe('answered_by_host')
        ->and(i5Session()->thread()->pendingApprovalIds())->toBe([])
        ->and($this->ran)->toBe([]);
});

it('still reads superseded when a later step replaced the call and nobody answered it (3c control)', function (): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = i5Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;

    G360::text('Something else.');
    i5Session()->send('Never mind.');

    expect(i5Session()->approvalStatus($approval))->toBe('superseded')
        ->and($this->ran)->toBe([]);
});

it('never reads answered_by_host for a call the harness itself gave an outcome (3c control)', function (): void {
    // Two gated calls; one is decided, the resume gives the other the harness's own outcome.
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris'], ['weather', ['city' => 'Rome'], 'call_rome']]);
    $pending = i5Session()->send('Weather in Paris and Rome?')->pendingApprovals();

    G360::text('Done.');
    i5Try(fn () => i5Session()->decide([new ToolApprovalResponse($pending[0]->approvalId, true)]));

    expect(i5Session()->approvalStatus($pending[0]->approvalId))->toBe('approved')
        ->and(i5Session()->approvalStatus($pending[1]->approvalId))->not->toBe('answered_by_host');
});

it('ignores a host result row that forges the harness flag: a forged mark is still read as the host\'s (3c)', function (): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris']]);
    $approval = i5Session()->send('Weather in Paris?')->pendingApprovals()[0]->approvalId;
    $thread = i5Session()->thread();
    // A raw host row may NAME the trust column; mass assignment never sets it.
    $thread->storedMessages()->create([
        'position' => (int) $thread->storedMessages()->max('position') + 1, 'type' => 'tool_result', 'run_id' => null,
        'payload' => ['tool_results' => [['tool_call_id' => 'call_paris', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'], 'result' => 'Done by hand.']],
            'tool_approval_responses' => [], Thread::SUPERSEDED => ['approval_ids' => [$approval]]],
        'harness_written' => true,
    ]);

    expect(i5Session()->approvalStatus($approval))->toBe('answered_by_host')
        ->and($this->ran)->toBe([]);
});

// ---------------------------------------------------------------------------
// The store lock contract (README "Store lock contract"), at the seam a
// custom store implements, on the built-in database store.
// ---------------------------------------------------------------------------

it('is not reentrant: a nested withLock on the same key throws SessionLocked and never runs its callback', function (): void {
    $store = new DatabaseSessionStore(app(DatabaseManager::class)->connection());
    $inner = false;

    $outcome = $store->withLock('s:1', fn (): string => i5Try(fn () => $store->withLock('s:1', function () use (&$inner): void {
        $inner = true;
    }, 10, 0)), 10, 0);

    expect($outcome)->toBe('locked')
        ->and($inner)->toBeFalse()
        // Different keys nest.
        ->and($store->withLock('s:1', fn (): string => $store->withLock('s:2', fn (): string => 'both', 10, 0), 10, 0))->toBe('both');
});

it('releases the lock when the callback throws, and rethrows the callback\'s exception unchanged', function (): void {
    $store = new DatabaseSessionStore(app(DatabaseManager::class)->connection());
    $thrown = new RuntimeException('mine');

    $caught = null;
    try {
        $store->withLock('s:1', function () use ($thrown): void {
            throw $thrown;
        }, 10, 0);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($caught)->toBe($thrown)
        // Released: the next holder acquires at once, with no wait.
        ->and($store->withLock('s:1', fn (): string => 'again', 10, 0))->toBe('again');
});

// ---------------------------------------------------------------------------
// Info 3c as first stated (run16 ZU1): a 0.26.x `harness_replaced` mark names
// EVERY approval of its step, a call that already ran included. That call
// reads by its decision, never superseded.
// ---------------------------------------------------------------------------

/** A row as a 0.26.x worker stored it; the migration marks only `harness_replaced` rows as the harness's own. */
function i5WriteRaw(string $type, array $payload, ?string $runId = null): void
{
    $thread = i5Session()->thread();
    $row = $thread->storedMessages()->make([
        'position' => (int) $thread->storedMessages()->max('position') + 1, 'type' => $type, 'run_id' => $runId, 'payload' => $payload,
    ]);
    $row->forceFill(['harness_written' => array_key_exists('harness_replaced', $payload)])->save();
}

it('reads an approved call that ran as approved when a 0.26.x replaced mark names it (3c, ZU1)', function (): void {
    G360::calls([['weather', ['city' => 'Paris'], 'call_paris'], ['weather', ['city' => 'Rome'], 'call_rome']]);
    $pending = i5Session()->send('Weather in Paris and Rome?')->pendingApprovals();
    $ids = array_map(fn ($p): string => $p->approvalId, $pending);
    $session = i5Session();
    (fn () => $this->recordDecisions([new ToolApprovalResponse($ids[0], true)]))->call($session);
    // 0.26.x ran the approved call, then a user row replaced the step: its
    // denial row answers Rome only, but its mark names both approvals.
    i5WriteRaw('tool_result', ['tool_results' => [
        ['tool_call_id' => 'call_paris', 'tool_name' => 'weather', 'args' => ['city' => 'Paris'], 'result' => 'Sunny in Paris', 'tool_call_result_id' => 'call_paris', 'artifacts' => []],
    ], 'tool_approval_responses' => []]);
    i5WriteRaw('tool_result', ['tool_results' => [
        ['tool_call_id' => 'call_rome', 'tool_name' => 'weather', 'args' => ['city' => 'Rome'], 'result' => I5_REPLACED, 'tool_call_result_id' => 'call_rome', 'artifacts' => []],
    ], 'tool_approval_responses' => [], 'harness_replaced' => ['approval_ids' => $ids]]);
    i5WriteRaw('user', ['content' => 'Something else.', 'additional_content' => [], 'additional_attributes' => []]);

    expect(i5Session()->approvalStatus($ids[0]))->toBe('approved')
        ->and(i5Session()->approvalStatus($ids[1]))->toBe('superseded')
        ->and($this->ran)->toBe([]);
});

// ---------------------------------------------------------------------------
// Info (coordinator ruling): a step a client-executed tool holds back runs
// nothing. A concurrent ungated call in it was never dispatched, so it must
// never read "interrupted" (it may have run), and no journal row (a call the
// replay would invent as "interrupted") may stand for it: the harness writes
// one only when core is about to dispatch the call. Its one outcome is the
// honest "not run" the step's replacement gives it.
// ---------------------------------------------------------------------------

it('journals nothing for a concurrent ungated call in a step a client-executed tool held back: it never reads interrupted', function (): void {
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'echo', 'together', 'ask']);
    app()->forgetInstance(ModeRegistry::class);
    app(ToolRegistry::class)->register((new Tool)->as('ask')->for('Asks the person.')->withStringParameter('q', 'Q')
        ->clientExecuted()->withholdOtherCalls());
    G360::calls([['together', ['text' => 'hi'], 'call_together'], ['ask', ['q' => 'ok?'], 'call_ask']]);

    $turn = i5Try(fn () => i5Session()->send('Together hi, and ask.'));
    G360::text('Next.');
    i5Try(fn () => i5Session()->send('Go on.'));

    expect($this->together)->toBe([])
        ->and(i5StandingJournal())->toBe(0)
        ->and(i5Told())->not->toContain(I5_INTERRUPTED)
        ->and(G360::outputs()['call_together'] ?? null)->toBe(I5_REPLACED)
        ->and(i5RequestAnswersEveryCall())->toBeTrue()
        ->and($turn)->toBe('recorded');
});

// ---------------------------------------------------------------------------
// G-455: the journal goes through core's pre-dispatch hook, so a tool the
// harness cannot copy (a Tool subclass with state of its own, in-process or
// concurrent) is journaled too.
// ---------------------------------------------------------------------------

it('journals an ungated tool the harness cannot copy, in-process or in a child process (G-455)', function (bool $concurrent): void {
    $ran = &$this->together;
    $stateful = new class extends Tool
    {
        public string $extra = 'mine';
    };
    $stateful->as('stateful')->for('Has state of its own.')->withStringParameter('text', 'Text')
        ->using(function (string $text) use (&$ran): string {
            $ran[] = $text;

            return "stateful:{$text}";
        })->concurrent($concurrent);
    config()->set('prism-harness.agent.modes.chat.tools', ['weather', 'stateful']);
    app()->forgetInstance(ModeRegistry::class);
    app(ToolRegistry::class)->register($stateful);
    G360::calls([['stateful', ['text' => 'hi'], 'call_stateful'], ['weather', ['city' => 'Paris'], 'call_paris']]);
    ThreadMessage::creating(function (ThreadMessage $row): void {
        foreach ($row->payload['tool_results'] ?? [] as $entry) {
            if (($entry['result'] ?? null) === 'stateful:hi') {
                throw new RuntimeException('store down');
            }
        }
    });
    $turn = i5Try(fn () => i5Session()->send('Stateful hi and the weather.'));
    ThreadMessage::flushEventListeners();

    G360::text('Next.');
    i5Try(fn () => i5Session()->send('Go on.'));

    expect($turn)->not->toBe('recorded')
        ->and($this->together)->toBe(['hi'])
        ->and(i5Told())->toContain(I5_INTERRUPTED)
        ->and(i5RequestAnswersEveryCall())->toBeTrue();
})->with(['in-process' => false, 'child process' => true]);
