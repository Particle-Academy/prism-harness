<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;
use Tests\Fixtures\SwitchingStore;

require_once __DIR__.'/Support/AskedPayments.php';

// A second worker changes the session at the moment a run stores its start or
// its end. "open" pays without asking, "strict" asks before each payment,
// "none" has no tool. The default mode "chat" asks too.

beforeEach(function (): void {
    paySetUp($this);
    $chat = config('prism-harness.agent.modes.chat');
    config()->set('prism-harness.agent.modes', ['chat' => $chat, 'strict' => $chat, 'open' => [...$chat, 'requires_approval' => []], 'none' => [...$chat, 'tools' => [], 'requires_approval' => []]]);
    $this->names = [];
});

/** The store of the application, and the mode the session starts from. */
function switchedStore(string $driver, ?string $mode = 'open'): SwitchingStore
{
    $store = SwitchingStore::forTheApplication($driver);
    if ($mode !== null) {
        paySession()->usingMode($mode);
    }

    return $store;
}

/** @return Closure(array<string, mixed>): bool */
function switchedAt(string $moment): Closure
{
    return static fn (array $payload): bool => ($payload['run']['status'] ?? null) === ['start' => 'running', 'end' => 'completed', 'failed end' => 'failed'][$moment];
}

/** Takes one turn of the given form. */
function turnBesideASwitch(string $way): void
{
    $way === 'send' ? paySession()->send('go') : iterator_to_array(paySession()->stream('go'), false);
}

/** The next turn, whose reply calls pay for BOB. @return int how many calls a person is asked about */
function switchedNext(object $test): int
{
    $test->names = [5 => 'BOB'];
    try {
        return count(paySession()->send('next')->pendingApprovals());
    } catch (Throwable) {
        // A reply calling a tool the mode does not offer can be refused whole.
        return 0;
    }
}

dataset('switched stores', ['database', 'redis']);

it('follows a switch made while a run stores its start or its end', function (string $moment, string $way, string $to, string $driver): void {
    $store = switchedStore($driver);
    if ($moment === 'failed end') {
        paySession()->usingProvider('absent');
    }
    $store->beside(switchedAt($moment), fn () => paySession()->usingMode($to));
    // The faked stream answers with a text only.
    $this->names = $moment === 'start' && $way === 'send' ? ['ALICE'] : [];
    $failed = false;
    try {
        turnBesideASwitch($way);
    } catch (Throwable) {
        $failed = true;
    }
    paySession()->usingProvider('openai');
    $asked = switchedNext($this);

    expect($this->paid)->toBe([])
        ->and($asked)->toBe($to === 'strict' ? 1 : 0)
        ->and(paySession()->mode())->toBe($to)
        ->and($failed)->toBe($moment === 'failed end')
        ->and([$store->acted, $store->askedTwice])->toBe([1, 0]);
})->with(['start', 'end', 'failed end'])->with(['send', 'stream'])->with(['strict', 'none'])->with('switched stores');

it('follows a switch made while the first run after an update stores its start', function (): void {
    $store = switchedStore('database');
    // An earlier version kept no lasting copy of the mode, and no note of one.
    $store->forget(paySession()->key().':mode');
    $state = $store->get(paySession()->key().':ephemeral') ?? [];
    unset($state['mode_kept']);
    $store->put(paySession()->key().':ephemeral', $state);
    $store->beside(switchedAt('start'), fn () => paySession()->usingMode('strict'));
    $this->names = ['ALICE'];
    paySession()->send('go');
    $asked = switchedNext($this);

    expect($this->paid)->toBe([])
        ->and($asked)->toBe(1)
        ->and(paySession()->mode())->toBe('strict')
        ->and($store->acted)->toBe(1);
});

it('follows a switch made while the model or the provider is being set', function (string $field, string $to, string $driver): void {
    $store = switchedStore($driver);
    $store->beside(static fn (array $payload): bool => isset($payload[$field]), fn () => paySession()->usingMode($to));
    $field === 'model' ? paySession()->usingModel('gpt-4o') : paySession()->usingProvider('openai');
    $asked = switchedNext($this);

    expect($this->paid)->toBe([])
        ->and($asked)->toBe($to === 'strict' ? 1 : 0)
        ->and(paySession()->mode())->toBe($to)
        ->and($field === 'model' ? paySession()->model() : paySession()->provider())->toBe($field === 'model' ? 'gpt-4o' : 'openai')
        ->and([$store->acted, $store->askedTwice])->toBe([1, 0]);
})->with(['model', 'provider'])->with(['strict', 'none'])->with('switched stores');

it('does not bring back the mode when the session is forgotten during a run', function (string $moment, string $driver): void {
    $store = switchedStore($driver);
    $forget = static fn () => paySession()->forget();
    if ($moment === 'while a tool runs') {
        $this->names = ['ALICE'];
        $this->during = $forget;
    } else {
        $store->beside(switchedAt($moment), $forget);
    }
    paySession()->send('go');
    $state = $store->get(paySession()->key().':ephemeral') ?? [];
    $asked = switchedNext($this);

    // The run that was going on pays in its own mode; the default mode asks.
    expect($this->paid)->toBe($moment === 'while a tool runs' ? ['ALICE'] : [])
        ->and($asked)->toBe(1)
        ->and($state)->not->toHaveKey('mode')
        ->and($state['run'] ?? [])->not->toHaveKey('mode')
        // `forget()` leaves one entry in the durable store that says the mode was forgotten. After it nothing of the run is left.
        ->and($state['run']['status'] ?? null)->toBe($moment === 'end' ? null : 'completed')
        ->and(paySession()->mode())->toBeNull()
        ->and($store->askedTwice)->toBe(0);
})->with(['start', 'while a tool runs', 'end'])->with('switched stores');

it('keeps paying without a question when nothing is switched', function (string $moment, string $driver): void {
    $store = switchedStore($driver);
    $store->beside(switchedAt($moment), static fn (): null => null);
    $this->names = ['ALICE'];
    paySession()->send('go');
    $asked = switchedNext($this);

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and($asked)->toBe(0)
        ->and(paySession()->mode())->toBe('open')
        ->and([$store->acted, $store->askedTwice])->toBe([1, 0]);
})->with(['start', 'end'])->with('switched stores');

it('lets a tool or a policy switch the mode during the run, which waits for no lock of its own', function (string $by, string $driver): void {
    $store = switchedStore($driver);
    $switch = static fn () => paySession()->usingMode('strict');
    $once = static function (string $policy) use ($by, &$switch): bool {
        if ($by === $policy && $switch !== null) {
            [$now, $switch] = [$switch, null];
            $now();
        }

        return true;
    };
    if ($by === 'a tool') {
        $this->during = $switch;
    } else {
        config()->set('prism-harness.agent.authorize_tools', true);
        app()->forgetInstance(ToolAuthorizer::class);
        app()->forgetInstance(AgentRuntime::class);
        Gate::define(ToolAuthorizer::ABILITY, static fn (?Participant $user, Session $session, Tool $tool): bool => $once('the policy for the offer'));
        Gate::define('harness.tool.call', static fn (?Participant $user, Session $session, Tool $tool, array $arguments): bool => $once('the policy for a call'));
    }
    $this->names = ['ALICE', 'CAROL'];
    $first = count(paySession()->send('go')->pendingApprovals());
    $asked = switchedNext($this);
    $offer = $by === 'the policy for the offer';

    // A call that runs already ends. One whose policy made the switch does
    // not start, and neither does the call after it.
    expect($this->paid)->toBe($by === 'a tool' ? ['ALICE'] : [])
        ->and([$first, $asked])->toBe([$offer ? 2 : 0, 1])
        ->and(paySession()->mode())->toBe('strict')
        ->and($store->askedTwice)->toBe(0);
})->with(['a tool', 'the policy for the offer', 'the policy for a call'])->with('switched stores');

it('lets the tool of an approved call switch the mode', function (string $driver): void {
    $store = switchedStore($driver, 'strict');
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    $this->during = static fn () => paySession()->usingMode('none');
    $told = payAnswer('decide()', [[$alice, true]]);
    $asked = switchedNext($this);

    expect($this->paid)->toBe(['ALICE'])
        ->and($asked)->toBe(0)
        ->and(paySession()->mode())->toBe('none')
        ->and($told)->toBeNull()
        ->and($store->askedTwice)->toBe(0);
})->with('switched stores');

it('starts no run when its start cannot be stored', function (): void {
    $store = switchedStore('database');
    $store->refuses = true;
    $this->names = ['ALICE'];
    $told = null;
    try {
        paySession()->send('go');
    } catch (Throwable $failure) {
        $told = $failure;
    }

    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and($store->refused)->toBeGreaterThan(0)
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toBe([]);
});

it('keeps results and answers when the end of a run cannot be stored, and the next turn goes on from them', function (string $way): void {
    $store = switchedStore('database', null);
    $this->names = ['ALICE', 'CAROL'];
    [$alice, $carol] = payAsk();
    $this->during = static function () use ($store): void {
        $store->refuses = true;
    };
    $told = payAnswer($way, [[$alice, true], [$carol, false]]);
    $store->refuses = false;
    paySession()->send('next');

    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and($store->refused)->toBeGreaterThan(0)
        ->and($this->paid)->toBe(['ALICE'])
        ->and(array_keys(payTold($this)))->toBe(['call_1', 'call_2'])
        ->and(payTold($this)['call_1'])->toBe('PAID ALICE')
        ->and(paySession()->run()['status'] ?? null)->toBe('completed');
})->with(['decide()', 'streamDecision()']);

it('leaves the record of a newer run as it is when the older run ends after it', function (string $moment, string $driver): void {
    $store = switchedStore($driver);
    $newer = static fn () => paySession()->beginRun('run_newer', 'strict', 'openai', 'gpt-4o');
    $older = paySession()->beginRun('run_older', 'open', 'openai', 'gpt-4o');
    $moment === 'before the lock' ? $store->beforeTheLock($newer) : $store->beside(switchedAt('end'), $newer);
    $older->completeRun('run_older', 'stop');
    $run = paySession()->run();

    expect([$store->acted, $store->askedTwice])->toBe([1, 0])
        ->and([$run['id'], $run['status'], $run['mode']])->toBe(['run_newer', 'running', 'strict'])
        ->and($run)->not->toHaveKey('finished_at')
        ->and($run)->not->toHaveKey('finish_reason');
})->with(['before the lock', 'before it is stored'])->with('switched stores');

it('leaves the record of a newer run as it is when a turn ends after it, and says when the turn had lost the session', function (string $way, bool $lost, bool $fails): void {
    $store = switchedStore('database');
    if ($fails) {
        // No provider has this name, so the run fails before a request.
        paySession()->usingProvider('absent');
    }
    $sent = [];
    foreach ([RunFinished::class, RunFailed::class] as $event) {
        Event::listen($event, static function () use (&$sent, $event): void {
            $sent[] = $event;
        });
    }
    Event::listen(RunStarted::class, static fn () => $store->beforeTheLock(static function () use ($store, $lost): void {
        if ($lost) {
            $store->forget('lock:'.paySession()->key());
        }
        paySession()->beginRun('run_newer', 'strict', 'openai', 'gpt-4o');
    }));
    $told = null;
    try {
        turnBesideASwitch($way);
    } catch (Throwable $failure) {
        $told = $failure;
    }
    $run = paySession()->run();

    expect([$store->acted, $store->askedTwice])->toBe([1, 0])
        ->and([$run['id'], $run['status'], $run['mode']])->toBe(['run_newer', 'running', 'strict'])
        ->and($run)->not->toHaveKey('finished_at')
        ->and($told instanceof SessionLockLost)->toBe($lost)
        ->and($told instanceof Throwable)->toBe($lost || $fails)
        ->and(str_contains((string) $told?->getMessage(), 'absent'))->toBe($fails && ! $lost)
        ->and($sent)->toBe($lost ? [] : [$fails ? RunFailed::class : RunFinished::class]);
})->with(['send', 'stream'])
    ->with(['the session was lost' => [true], 'the session was still held' => [false]])
    ->with(['the run ended well' => [false], 'the run ended with an error' => [true]]);

it('gives the app the error that ended the run when its record cannot be stored', function (string $way): void {
    match ($way) {
        'stream, with a time limit' => config()->set('prism-harness.agent.max_seconds', 60),
        'stream, with a cost limit' => config()->set('prism-harness.agent.max_cost_usd', 1.0),
        default => null,
    };
    app()->forgetInstance(AgentRuntime::class);
    $store = switchedStore('database');
    $refuse = false;
    Event::listen(RunStarted::class, static function () use ($store, &$refuse): void {
        $store->refuses = $refuse;
    });
    $sent = [];
    Event::listen(RunFailed::class, static function (RunFailed $event) use (&$sent): void {
        $sent[] = $event->exception;
    });
    // No provider has this name, so the run fails before a request.
    paySession()->usingProvider('absent');
    $fails = static function () use ($way): ?Throwable {
        try {
            match ($way) {
                'send' => paySession()->send('go'),
                'sendStructured' => paySession()->sendStructured('go', new ObjectSchema('answer', 'The answer', [new StringSchema('text', 'Text')], ['text'])),
                default => iterator_to_array(paySession()->stream('go'), false),
            };
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    };
    $usual = $fails();
    $rows = DB::table('harness_thread_messages')->count();
    $refuse = true;
    $told = $fails();
    $status = paySession()->run()['status'] ?? null;
    $store->refuses = $refuse = false;
    paySession()->usingProvider('openai');
    config()->set('prism-harness.agent.max_cost_usd', null);
    app()->forgetInstance(AgentRuntime::class);
    paySession()->send('next');

    expect($store->refused)->toBeGreaterThan(0)
        ->and($usual)->toBeInstanceOf(Throwable::class)
        ->and($usual)->not->toBeInstanceOf(SessionLocked::class)
        ->and([$told === null ? null : $told::class, $told?->getMessage()])->toBe([$usual::class, $usual->getMessage()])
        ->and($sent)->toBe([$usual::class, $usual::class])
        ->and(DB::table('harness_thread_messages')->count())->toBe($rows + 2)
        ->and($status)->toBe('running')
        ->and(paySession()->run()['status'] ?? null)->toBe('completed');
})->with(['send', 'sendStructured', 'stream', 'stream, with a time limit', 'stream, with a cost limit']);
