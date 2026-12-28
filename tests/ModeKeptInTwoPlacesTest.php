<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Contracts\SessionStore;
use Prism\Harness\Models\Thread;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Tools\CurrentModeTool;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;
use Tests\Fixtures\SwitchingStore;

require_once __DIR__.'/Support/AskedPayments.php';

// The mode of a session is stored twice: in its short-lived state and in a
// lasting copy. Workers can have a short-lived store each, share one with a
// worker of an earlier version, or stop between the two writes. "open" pays
// without asking, "strict" asks before each payment, "none" has no tool. The
// default mode "chat" asks too.

beforeEach(function (): void {
    paySetUp($this);
    $chat = config('prism-harness.agent.modes.chat');
    config()->set('prism-harness.agent.modes', ['chat' => $chat, 'strict' => $chat, 'open' => [...$chat, 'requires_approval' => []], 'none' => [...$chat, 'tools' => [], 'requires_approval' => []]]);
    $this->names = [];
    foreach ([1, 2] as $worker) {
        Schema::create('copies_state_'.$worker, function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->json('payload');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }
});

/** From here on the application is this worker: its short-lived store is its own, the lasting one is shared. */
function copiesWorker(int $worker): void
{
    app()->instance(SessionStoreManager::class, new class(app(), [], $worker) extends SessionStoreManager
    {
        public function __construct($container, array $config, private readonly int $worker)
        {
            parent::__construct($container, $config);
        }

        #[Override]
        public function slot(string $slot): SessionStore
        {
            return new DatabaseSessionStore(DB::connection(), $slot === self::SLOT_EPHEMERAL ? 'copies_state_'.$this->worker : 'harness_session_state');
        }
    });
}

/** What another worker does, while this one goes on afterwards. */
function copiesElsewhere(Closure $does): void
{
    copiesWorker(2);
    try {
        $does();
    } finally {
        copiesWorker(1);
    }
}

/** A worker of an earlier version switches the mode: it writes one field, and no lasting copy. */
function copiesEarlierSwitch(string $mode): void
{
    $store = app(SessionStoreManager::class)->ephemeral();
    $key = paySession()->key().':ephemeral';
    $store->put($key, [...$store->get($key) ?? [], 'mode' => $mode]);
}

/** What one of the first releases left: the state at the key without a suffix, with a mode and a model. */
function copiesFirstRelease(string $mode): void
{
    app(SessionStoreManager::class)->ephemeral()->put(paySession()->key(), ['mode' => $mode, 'model' => 'gpt-4o-mini']);
}

/** A worker stops once it has written the lasting copy of a switch. */
function copiesStoppedSwitch(string $mode): void
{
    app(SessionStoreManager::class)->durable()->put(paySession()->key().':mode', ['mode' => $mode]);
}

/** One turn whose reply pays ALICE. @return int how many calls a person is asked about */
function copiesTurn(object $test, string $way = 'send'): int
{
    $test->names = ['ALICE'];
    if ($way === 'send') {
        return count(paySession()->send('go')->pendingApprovals());
    }
    $asked = 0;
    foreach (paySession()->stream('go') as $event) {
        $asked += $event instanceof ToolApprovalRequestEvent ? 1 : 0;
    }

    return $asked;
}

/** @return array<string, mixed>|null */
function copiesLasting(): ?array
{
    return app(SessionStoreManager::class)->durable()->get(paySession()->key().':mode');
}

it('takes the mode another worker switched to, and keeps it', function (string $way, string $from, string $to): void {
    copiesWorker(1);
    paySession()->usingMode($from);
    paySession()->send('hello');
    copiesElsewhere(static fn () => paySession()->usingMode($to));
    $asked = copiesTurn($this, $way);

    expect($asked)->toBe($to === 'strict' ? 1 : 0)
        ->and($this->paid)->toBe($to === 'strict' ? [] : ['ALICE'])
        ->and(paySession()->mode())->toBe($to)
        ->and(copiesLasting())->toBe(['mode' => $to]);
    copiesElsewhere(static fn () => expect(paySession()->mode())->toBe($to));
})->with(['send', 'stream'])->with(['to one that asks' => ['open', 'strict'], 'to one that pays' => ['strict', 'open']]);

it('takes the mode another worker switched to while the run was going on', function (string $call, string $to, string $told): void {
    copiesWorker(1);
    $began = $call === 'free' ? 'open' : 'strict';
    paySession()->usingMode($began);
    $this->names = ['ALICE', 'BOB'];
    $this->during = static fn () => copiesElsewhere(static fn () => paySession()->usingMode($to));
    if ($call === 'free') {
        paySession()->send('go');
    } else {
        [$alice, $bob] = payAsk();
        expect(payAnswer($call, [[$alice, true], [$bob, true]]))->toBeNull();
    }

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => $told])
        ->and(paySession()->mode())->toBe($to)
        ->and(copiesLasting())->toBe(['mode' => $to]);
})->with([
    'a free call the new mode asks about' => ['free', 'strict', sprintf(CurrentModeTool::ASKS_NOW, 'pay')],
    'a free call the new mode does not offer' => ['free', 'none', 'Tool call was not run because its tool is not offered'],
    'an approved call the new mode does not offer' => ['decide()', 'none', 'Tool call was not run because its tool is not offered'],
    'an approved call the new mode does not offer, streamed' => ['streamDecision()', 'none', 'Tool call was not run because its tool is not offered'],
]);

it('takes the mode a worker of an earlier version switched to, and brings the lasting copy up to it', function (string $way, string $from, string $to): void {
    copiesWorker(1);
    paySession()->usingMode($from);
    paySession()->send('hello');
    copiesEarlierSwitch($to);

    expect(paySession()->mode())->toBe($to)
        ->and(copiesLasting())->toBe(['mode' => $from]);

    $asked = copiesTurn($this, $way);

    expect($asked)->toBe($to === 'strict' ? 1 : 0)
        ->and($this->paid)->toBe($to === 'strict' ? [] : ['ALICE'])
        ->and(copiesLasting())->toBe(['mode' => $to])
        ->and(paySession()->state()['mode_kept'] ?? null)->toBe($to);
    copiesElsewhere(static fn () => expect(paySession()->mode())->toBe($to));
})->with(['send', 'stream'])->with(['to one that asks' => ['open', 'strict'], 'to one that pays' => ['strict', 'open']]);

it('takes the lasting copy before a mode one of the first releases left', function (string $way, string $made): void {
    copiesWorker(1);
    copiesFirstRelease('open');
    copiesElsewhere(static fn () => $made === 'a switch' ? paySession()->usingMode('strict') : paySession()->forget());
    $lasting = copiesLasting();
    $asked = copiesTurn($this, $way);

    expect($asked)->toBe(1)
        ->and($this->paid)->toBe([])
        ->and($this->requests[0]['model'])->toBe('gpt-4o-mini')
        ->and(paySession()->mode())->toBe($made === 'a switch' ? 'strict' : null)
        ->and($lasting)->toBe($made === 'a switch' ? ['mode' => 'strict'] : ['mode' => null, 'forgotten' => true])
        ->and(copiesLasting())->toBe($lasting);
})->with(['send', 'stream'])->with(['a switch', 'a mark']);

it('takes a mode one of the first releases left where there is no lasting copy, and keeps it', function (string $way, string $mode): void {
    copiesWorker(1);
    copiesFirstRelease($mode);

    expect(paySession()->mode())->toBe($mode)
        ->and(copiesLasting())->toBeNull();

    $asked = copiesTurn($this, $way);

    expect($asked)->toBe($mode === 'strict' ? 1 : 0)
        ->and($this->paid)->toBe($mode === 'strict' ? [] : ['ALICE'])
        ->and($this->requests[0]['model'])->toBe('gpt-4o-mini')
        ->and(copiesLasting())->toBe(['mode' => $mode])
        ->and(paySession()->state()['mode_kept'] ?? null)->toBe($mode);
    copiesElsewhere(static fn () => expect(paySession()->mode())->toBe($mode));
})->with(['send', 'stream'])->with(['strict', 'open']);

it('uses the default mode after the TypeScript package told the session to forget in a shared store', function (string $way): void {
    $manager = app(SessionStoreManager::class);
    $key = paySession()->key();
    copiesFirstRelease('open');
    // Its forget() writes this text and removes the state at the suffixed key only.
    DB::table('harness_session_state')->insert(['key' => $key.':mode', 'payload' => '{"mode":null,"forgotten":true}', 'created_at' => now(), 'updated_at' => now()]);

    expect($manager->ephemeral()->get($key.':mode'))->toBe($manager->durable()->get($key.':mode'))
        ->and($manager->ephemeral()->get($key.':ephemeral'))->toBeNull()
        ->and($manager->ephemeral()->get($key)['mode'] ?? null)->toBe('open');

    $asked = copiesTurn($this, $way);

    expect($asked)->toBe(1)
        ->and($this->paid)->toBe([])
        ->and($this->requests[0]['model'])->toBe('gpt-4o-mini')
        ->and(paySession()->mode())->toBeNull()
        ->and(copiesLasting())->toBe(['mode' => null, 'forgotten' => true]);
})->with(['send', 'stream']);

it('counts a mode an earlier version left in a short-lived state of its own, and writes it over a newer lasting copy', function (string $way): void {
    copiesWorker(1);
    copiesEarlierSwitch('open');
    copiesElsewhere(static fn () => paySession()->usingMode('strict'));

    expect(paySession()->mode())->toBe('open')
        ->and(copiesLasting())->toBe(['mode' => 'strict'])
        ->and(copiesTurn($this, $way))->toBe(0)
        ->and($this->paid)->toBe(['ALICE'])
        ->and(copiesLasting())->toBe(['mode' => 'open']);

    // The switch is made again, as the notes ask.
    paySession()->usingMode('strict');
    $this->paid = [];
    $this->from = 1;

    expect(copiesTurn($this, $way))->toBe(1)
        ->and($this->paid)->toBe([]);
})->with(['send', 'stream']);

it('stores no start of an approved call when the lasting copy is switched while a policy is asked', function (string $way, bool $switched): void {
    copiesWorker(1);
    paySession()->usingMode('strict');
    $asked = 0;
    config()->set('prism-harness.agent.authorize_tools', true);
    app()->forgetInstance(ToolAuthorizer::class);
    app()->forgetInstance(AgentRuntime::class);
    Gate::define(ToolAuthorizer::ABILITY, static fn (?Participant $user, Session $session, Tool $tool): bool => true);
    Gate::define(ToolAuthorizer::CALL_ABILITY, static function (?Participant $user, Session $session, Tool $tool, array $arguments) use (&$asked, $switched): bool {
        $asked++;
        if ($switched) {
            copiesElsewhere(static fn () => paySession()->usingMode('none'));
        }

        return true;
    });
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    expect(payAnswer($way, [[$alice, true]]))->toBeNull()
        ->and($asked)->toBe(1)
        ->and($this->paid)->toBe($switched ? [] : ['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => $switched ? 'Tool call was not run because its tool is not offered' : 'PAID ALICE'])
        ->and(DB::table('harness_thread_messages')->where('payload', 'like', '%'.Thread::STARTED.'%')->count())->toBe($switched ? 0 : 1)
        ->and(paySession()->state()['mode'] ?? null)->toBe('strict');
})->with(['decide()', 'streamDecision()'])->with(['switched' => [true], 'not switched' => [false]]);

it('follows a switch by a worker of an earlier version while the run is going on', function (string $to, string $told): void {
    copiesWorker(1);
    paySession()->usingMode('open');
    $this->names = ['ALICE', 'BOB'];
    $this->during = static fn () => copiesEarlierSwitch($to);
    paySession()->send('go');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => $told]);
})->with([
    'a mode that asks' => ['strict', sprintf(CurrentModeTool::ASKS_NOW, 'pay')],
    'a mode without the tool' => ['none', 'Tool call was not run because its tool is not offered'],
]);

it('takes the new mode when the switch stopped after its first write', function (string $from, string $to): void {
    copiesWorker(1);
    paySession()->usingMode($from);
    paySession()->send('hello');
    copiesStoppedSwitch($to);
    $asked = copiesTurn($this);

    expect($asked)->toBe($to === 'strict' ? 1 : 0)
        ->and($this->paid)->toBe($to === 'strict' ? [] : ['ALICE'])
        ->and(paySession()->mode())->toBe($to)
        ->and(copiesLasting())->toBe(['mode' => $to]);
})->with(['to one that asks' => ['open', 'strict'], 'to one that pays' => ['strict', 'open']]);

it('looks at the mode again under the lock before it brings the lasting copy up to it', function (string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    paySession()->usingMode('strict');
    copiesEarlierSwitch('open');
    // Another worker switches right before this run stores its start.
    $store->beforeTheLock(static fn () => paySession()->usingMode('strict'));
    $asked = copiesTurn($this);

    expect($store->acted)->toBe(1)
        ->and($asked)->toBe(1)
        ->and($this->paid)->toBe([])
        ->and(paySession()->mode())->toBe('strict')
        ->and(copiesLasting())->toBe(['mode' => 'strict']);
})->with(['database', 'redis']);

it('runs nothing when the lasting copy cannot be read, also while the short-lived state holds a mode', function (string $moment, string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    paySession()->usingMode('open');
    $damage = static fn () => $store->damage(paySession()->key().':mode', '{"mode":"op');
    if ($moment === 'before the turn') {
        $damage();

        expect(fn () => copiesTurn($this))->toThrow(RuntimeException::class, 'The stored mode of the session cannot be read.')
            ->and($this->paid)->toBe([])
            ->and($this->requests)->toBe([]);

        return;
    }
    $this->names = ['ALICE', 'BOB'];
    $this->during = $damage;
    paySession()->send('go');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this)['call_2'] ?? null)->toBe('Tool call was not run because its tool is not offered');
})->with(['before the turn', 'during the run'])->with(['database', 'redis']);

it('goes back to the default mode when another worker told the session to forget, although this one still holds a mode', function (string $way): void {
    copiesWorker(1);
    paySession()->usingMode('open');
    paySession()->send('hello');
    copiesElsewhere(static fn () => paySession()->forget());

    expect(paySession()->mode())->toBeNull()
        ->and(copiesTurn($this, $way))->toBe(1)
        ->and($this->paid)->toBe([])
        ->and(paySession()->state()['mode'] ?? null)->toBe('open')
        ->and(copiesLasting())->toBe(['mode' => null, 'forgotten' => true]);
})->with(['send', 'stream']);

it('keeps the mode of the run when another worker tells the session to forget meanwhile', function (): void {
    copiesWorker(1);
    paySession()->usingMode('open');
    $this->names = ['ALICE', 'BOB'];
    $this->during = static fn () => copiesElsewhere(static fn () => paySession()->forget());
    paySession()->send('go');
    $this->from = 2;

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(copiesTurn($this))->toBe(1)
        ->and($this->paid)->toBe(['ALICE', 'BOB']);
});

it('leaves the mark also in a session that never had a mode, and a later switch writes over it', function (): void {
    copiesWorker(1);
    paySession()->forget();

    expect(copiesLasting())->toBe(['mode' => null, 'forgotten' => true])
        ->and(paySession()->mode())->toBeNull();

    paySession()->usingMode('open');

    expect(copiesLasting())->toBe(['mode' => 'open'])
        ->and(copiesTurn($this))->toBe(0)
        ->and($this->paid)->toBe(['ALICE']);
});

it('keeps its mode when only the lasting copy is lost, and puts the copy back', function (string $moment, string $mode): void {
    copiesWorker(1);
    paySession()->usingMode($mode);
    $lose = static fn () => app(SessionStoreManager::class)->durable()->forget(paySession()->key().':mode');
    if ($moment === 'before the turn') {
        $lose();

        expect(copiesTurn($this))->toBe($mode === 'strict' ? 1 : 0)
            ->and($this->paid)->toBe($mode === 'strict' ? [] : ['ALICE'])
            ->and(copiesLasting())->toBe(['mode' => $mode]);

        return;
    }
    // The run begins in "open"; the switch made during it loses its lasting copy.
    paySession()->usingMode('open');
    $this->names = ['ALICE', 'BOB'];
    $this->during = static function () use ($mode, $lose): void {
        paySession()->usingMode($mode);
        $lose();
    };
    paySession()->send('go');

    expect($this->paid)->toBe($mode === 'strict' ? ['ALICE'] : ['ALICE', 'BOB'])
        ->and(paySession()->mode())->toBe($mode);
    paySession()->send('next');
    expect(copiesLasting())->toBe(['mode' => $mode]);
})->with(['before the turn', 'during the run'])->with(['strict', 'open']);

it('does not put a lost copy back over a switch or a mark made right before', function (string $made, ?array $lasting, string $driver): void {
    $store = SwitchingStore::forTheApplication($driver);
    paySession()->usingMode('open');
    $store->forget(paySession()->key().':mode');
    $store->beforeTheLock(static fn () => $made === 'a switch' ? paySession()->usingMode('strict') : paySession()->forget());
    $asked = copiesTurn($this);

    // Both the mode switched to and the default ask; a run whose session was
    // told to forget keeps the mode it began in.
    expect($store->acted)->toBe(1)
        ->and($asked)->toBe($made === 'a switch' ? 1 : 0)
        ->and(copiesLasting())->toBe($lasting);
})->with([
    'a switch' => ['a switch', ['mode' => 'strict']],
    'a mark' => ['a mark', ['mode' => null, 'forgotten' => true]],
])->with(['database', 'redis']);

it('takes an entry without a mode for damaged when forget() did not write it', function (string $moment, array $entry): void {
    copiesWorker(1);
    paySession()->usingMode('open');
    $damage = static fn () => app(SessionStoreManager::class)->durable()->put(paySession()->key().':mode', $entry);
    if ($moment === 'before the turn') {
        $damage();

        expect(fn () => copiesTurn($this))->toThrow(RuntimeException::class, 'The stored mode of the session cannot be read.')
            ->and($this->paid)->toBe([])
            ->and($this->requests)->toBe([]);

        return;
    }
    $this->names = ['ALICE', 'BOB'];
    $this->during = $damage;
    paySession()->send('go');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this)['call_2'] ?? null)->toBe('Tool call was not run because its tool is not offered');
})->with(['before the turn', 'during the run'])->with([
    'no mode' => [['mode' => null]],
    'a mark of another kind' => [['mode' => null, 'forgotten' => 1]],
    'the mark without its mode' => [['forgotten' => true]],
]);

it('takes the mode of a worker that is alone', function (string $way, string $mode): void {
    copiesWorker(1);
    paySession()->usingMode($mode);
    paySession()->send('hello');
    $asked = copiesTurn($this, $way);

    expect($asked)->toBe($mode === 'strict' ? 1 : 0)
        ->and($this->paid)->toBe($mode === 'strict' ? [] : ['ALICE'])
        ->and(paySession()->mode())->toBe($mode)
        ->and(copiesLasting())->toBe(['mode' => $mode]);
})->with(['send', 'stream'])->with(['strict', 'open']);
