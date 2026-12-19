<?php

declare(strict_types=1);

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Enums\CancelOutcome;
use Prism\Harness\Events\RunCancelled;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Harness\Events\RunIndexOverflowed;
use Prism\Harness\Events\RunReaped;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Events\RunSuspect;
use Prism\Harness\Exceptions\PlanRefused;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Exceptions\SessionLockLost;
use Prism\Harness\PrismHarness;
use Prism\Harness\Runs\Clock;
use Prism\Harness\Runs\ProcessIdentity;
use Prism\Harness\Runs\ProcRunProbe;
use Prism\Harness\Runs\ReapDecision;
use Prism\Harness\Runs\RunIndex;
use Prism\Harness\Runs\RunOwner;
use Prism\Harness\Runs\RunOwners;
use Prism\Harness\Runs\RunProbe;
use Prism\Harness\Runs\RunReaper;
use Prism\Harness\Runs\StoreWorkerRegistry;
use Prism\Harness\Runs\WorkerRegistry;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Sessions\SessionStoreManager;
use Prism\Harness\Stores\DatabaseSessionStore;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Support\DurableFence;
use Prism\Harness\Support\RunLeases;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use RuntimeException;
use Tests\Fixtures\Participant;
use Tests\Support\G360;

// G-391.5: the run reaper. Every clock is injected and nothing sleeps: the
// worker's clock and the reaper's are separate fakes, and "time passing in
// the store" is the store's own lease row being moved into the past, which is
// what the store's clock would do. The worker runs over Prism's real OpenAI
// handler on faked HTTP. The reaper is another host (host-b) unless a test
// says otherwise; the worker is host-a. Nothing real is probed or killed.

final class G391Clock implements Clock
{
    public function __construct(public int $at) {}

    public function now(): int
    {
        return $this->at;
    }
}

const G391_T0 = 1_800_000_000;
const G391_WORKER_START = 'linux:6b0c1f3e-1111-4222-8333-944455556666:pid:[4026531836]:777';

beforeEach(function (): void {
    G360::reset();
    config()->set('prism.providers.openai.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather']);
    config()->set('prism-harness.agent.modes.chat.requires_approval', []);
    config()->set('prism-harness.runs.installation_id', 'inst-a');

    $this->workerClock = new G391Clock(G391_T0);
    g391WorkerOwners('inst-a');

    $this->ran = ['search' => 0, 'weather' => 0];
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
    Event::listen([RunReaped::class, RunSuspect::class, RunCancelled::class, RunFinished::class, RunFailed::class, RunIndexOverflowed::class],
        function (object $event) use (&$events): void {
            $events[] = $event;
        });
});

/** The worker process's owner identity: host-a, pid 4242, started at G391_WORKER_START. */
function g391WorkerOwners(?string $installation): void
{
    app()->instance(RunOwners::class, new RunOwners(test()->workerClock, $installation, 'worker-1',
        new ProcessIdentity('host-a', 4242, G391_WORKER_START)));
}

function g391Worker(string $name = 'Ada'): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => $name]))->session('chat');
}

/** Another process's view of the same session: its own store instances. */
function g391Web(string $name = 'Ada'): Session
{
    return new Session(Participant::query()->firstOrCreate(['name' => $name]), 'chat',
        new DatabaseSessionStore(DB::connection()), new DatabaseSessionStore(DB::connection()),
        runtime: app(AgentRuntime::class));
}

/** A probe that answers from a fake process table: pid => start ticks. */
function g391Probe(array $table, string $identity = G391_WORKER_START): RunProbe
{
    return new ProcRunProbe(static fn (int $pid): ?string => $table[$pid] ?? null, static fn (): string => $identity);
}

/** A registry that always answers $verdict. */
function g391Registry(string $verdict): WorkerRegistry
{
    return new class($verdict) implements WorkerRegistry
    {
        public function __construct(private string $verdict) {}

        public function beat(string $installationId, string $host): void {}

        public function verdict(RunOwner $owner): string
        {
            return $this->verdict;
        }
    };
}

/** The reaper on another host (host-b) unless $host says otherwise; its own clock. */
function g391Reaper(int $at, ?WorkerRegistry $registry = null, string $host = 'host-b', ?RunProbe $probe = null, ?string $installation = 'inst-a'): RunReaper
{

    return new RunReaper(new DatabaseSessionStore(DB::connection()), new DatabaseSessionStore(DB::connection()),
        new G391Clock($at), $probe ?? g391Probe([]), $registry ?? g391Registry('unknown'), $installation, $host, 30, 86400);
}

/** What the store's clock does once a lease runs out: the lease row is in the past. */
function g391ExpireLease(string $sessionKey): void
{
    DB::table('harness_session_state')->where('key', 'lock:'.$sessionKey)->update(['expires_at' => '2000-01-01 00:00:00']);
}

/** @return list<string> */
function g391Names(array $events): array
{
    return array_map(fn (object $event): string => class_basename($event), $events);
}

/**
 * A worker that began a run and was killed: beginRun is the real writer of
 * the run record, under the session's fenced lock; the lock is never
 * released (a SIGKILL runs no finally), and the store's clock then passes it.
 */
function g391Crashed(string $name = 'Ada'): string
{
    $session = g391Worker($name);
    $session->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $session->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    g391ExpireLease($session->key());

    return $runId;
}

/** @param list<ReapDecision> $decisions */
function g391Verdicts(array $decisions): array
{
    return array_map(fn ($d): string => $d->verdict.($d->reason === null ? '' : ':'.$d->reason), $decisions);
}

const G391_LATE = G391_T0 + 300 + 31;

it('records the owner of every run it begins, and indexes it only on an installation that reaps', function (): void {
    $seen = null;
    $this->during['search'] = function () use (&$seen): void {
        $seen = [g391Web()->state()['run']['owner'] ?? null, RunIndex::all(app(SessionStoreManager::class)->durable())];
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('Done.');
    g391Worker()->send('go');

    [$owner, $index] = $seen;
    expect($owner['installation_id'])->toBe('inst-a')
        ->and($owner['host'])->toBe('host-a')
        ->and($owner['pid'])->toBe(4242)
        ->and($owner['process_started_at'])->toBe(G391_WORKER_START)
        ->and($owner['worker_id'])->toBe('worker-1')
        ->and($owner['lease_id'])->toMatch('/\A[0-9a-f]{32}\z/')
        ->and($owner['lease_until'])->toBe(G391_T0 + 300)
        ->and($index[g391Web()->key()]['run'] ?? null)->toBe(g391Web()->run()['id'])
        // Finished: no longer a candidate.
        ->and(RunIndex::all(app(SessionStoreManager::class)->durable()))->toBe([]);

    // No installation id: the owner is still written, nothing is indexed, and
    // nothing is reaped.
    config()->set('prism-harness.runs.installation_id', null);
    g391WorkerOwners(null);
    $crashed = g391Crashed('Bob');
    expect(RunIndex::all(app(SessionStoreManager::class)->durable()))->toBe([])
        ->and(g391Reaper(G391_LATE, g391Registry('expired'), installation: null)->sweep())->toBe([])
        ->and(g391Web('Bob')->run()['status'])->toBe('running')
        ->and(g391Web('Bob')->run()['id'])->toBe($crashed);
});

it('reaps a dead worker’s run on another host only on a positive death signal', function (string $verdict, string $expected): void {
    $runId = g391Crashed();

    $decisions = g391Reaper(G391_LATE, g391Registry($verdict))->sweep();

    expect(g391Verdicts($decisions))->toBe([$expected]);
    $run = g391Web()->run();
    if (str_starts_with($expected, 'reaped')) {
        expect($run['status'])->toBe('failed')
            ->and($run['failure'])->toBe('reaped')
            ->and($run['reaped']['reason'])->toBe(explode(':', $expected)[1])
            ->and(g391Names($this->events))->toBe(['RunReaped'])
            ->and($this->events[0]->runId)->toBe($runId)
            ->and($this->events[0]->reason)->toBe(explode(':', $expected)[1])
            ->and(RunIndex::all(app(SessionStoreManager::class)->durable()))->toBe([]);
    } else {
        // Suspect: reported and announced, never ended.
        expect($run['status'])->toBe('running')
            ->and(g391Names($this->events))->toBe(['RunSuspect'])
            ->and(array_keys(RunIndex::all(app(SessionStoreManager::class)->durable())))->toBe([g391Web()->key()]);
    }
})->with([
    'host heartbeat lapsed' => ['expired', 'reaped:host_expired'],
    'supervisor says gone' => ['gone', 'reaped:worker_gone'],
    'host heartbeat live' => ['live', 'suspect:host_live'],
    'host never seen' => ['unknown', 'suspect:host_unknown'],
]);

it('reaps a run on its own host only when the recorded pid and process start are gone, never for a reused pid', function (array $table, string $expected): void {
    g391Crashed();

    $decisions = g391Reaper(G391_LATE, g391Registry('expired'), host: 'host-a', probe: g391Probe($table))->sweep();

    expect(g391Verdicts($decisions))->toBe([$expected])
        ->and(g391Web()->run()['status'])->toBe(str_starts_with($expected, 'reaped') ? 'failed' : 'running');
})->with([
    // The pid now belongs to a process that started at another time: the owner is gone.
    'pid reused by another process' => [[4242 => '999'], 'reaped:process_gone'],
    'no such pid' => [[], 'reaped:process_gone'],
    // The very process that owns the run: alive, so suspect, whatever the registry says.
    'owner still running' => [[4242 => '777'], 'suspect:process_alive'],
]);

it('answers the identity questions of the process probe exactly', function (): void {
    $owner = fn (?string $start): RunOwner => new RunOwner('inst-a', 'host-a', 4242, $start, null, str_repeat('a', 32), G391_T0);
    $boot = '6b0c1f3e-1111-4222-8333-944455556666';

    expect(g391Probe([4242 => '777'])->status($owner(G391_WORKER_START)))->toBe('alive')
        ->and(g391Probe([4242 => '778'])->status($owner(G391_WORKER_START)))->toBe('gone')
        ->and(g391Probe([])->status($owner(G391_WORKER_START)))->toBe('gone')
        // The machine rebooted: every process of the old boot is gone, even a pid with the same ticks.
        ->and(g391Probe([4242 => '777'], 'linux:00000000-0000-4000-8000-000000000000:pid:[4026531836]:1')->status($owner(G391_WORKER_START)))->toBe('gone')
        // Another PID namespace (another container): its pids mean nothing here.
        ->and(g391Probe([], "linux:$boot:pid:[4026532999]:1")->status($owner(G391_WORKER_START)))->toBe('unknown')
        // No recorded start identity, or none readable here: never a death signal.
        ->and(g391Probe([])->status($owner(null)))->toBe('unknown')
        ->and((new ProcRunProbe(static fn (int $pid): ?string => null, static fn (): ?string => null))->status($owner(G391_WORKER_START)))->toBe('unknown')
        ->and(g391Probe([])->status($owner('darwin:something')))->toBe('unknown');
});

it('never reads a pid hidden from it as a dead one: a /proc mounted with hidepid answers unknown', function (): void {
    $owner = new RunOwner('inst-a', 'host-a', 4242, G391_WORKER_START, null, str_repeat('a', 32), G391_T0);
    $hidden = new ProcRunProbe(static fn (int $pid): ?string => null, static fn (): string => G391_WORKER_START, static fn (): bool => true);

    // Another user's live worker is invisible under hidepid: that is not a death signal.
    expect($hidden->status($owner))->toBe('unknown')
        // A reboot is still read from the boot id, which hidepid does not hide.
        ->and((new ProcRunProbe(static fn (int $pid): ?string => null, static fn (): string => 'linux:00000000-0000-4000-8000-000000000000:pid:[4026531836]:1', static fn (): bool => true))->status($owner))->toBe('gone');

    $line = static fn (string $point, string $type, string $options): string => "22 26 0:21 / $point rw,nosuid,nodev,noexec,relatime shared:12 - $type $type $options";
    expect(ProcessIdentity::hidesPids($line('/proc', 'proc', 'rw')))->toBeFalse()
        ->and(ProcessIdentity::hidesPids($line('/proc', 'proc', 'rw,hidepid=0')))->toBeFalse()
        ->and(ProcessIdentity::hidesPids($line('/proc', 'proc', 'rw,hidepid=off')))->toBeFalse()
        ->and(ProcessIdentity::hidesPids($line('/proc', 'proc', 'rw,hidepid=2')))->toBeTrue()
        ->and(ProcessIdentity::hidesPids($line('/proc', 'proc', 'rw,hidepid=invisible')))->toBeTrue()
        ->and(ProcessIdentity::hidesPids($line('/proc', 'proc', 'rw,hidepid=1')))->toBeTrue()
        // The last mount on /proc is the one a read sees.
        ->and(ProcessIdentity::hidesPids($line('/proc', 'proc', 'rw')."\n".$line('/proc', 'proc', 'rw,hidepid=2')))->toBeTrue()
        // Another file system, or another mount point, never decides it; no /proc mount at all is unknown, so hidden.
        ->and(ProcessIdentity::hidesPids($line('/proc', 'proc', 'rw')."\n".$line('/proc/sys', 'proc', 'rw,hidepid=2')))->toBeFalse()
        ->and(ProcessIdentity::hidesPids($line('/srv/proc', 'proc', 'rw')))->toBeTrue()
        ->and(ProcessIdentity::hidesPids(''))->toBeTrue()
        ->and(ProcessIdentity::hidesPids("garbage\n- proc proc"))->toBeTrue();
});

it('never touches another installation’s run, or a run with no owner', function (): void {
    g391WorkerOwners('inst-other');
    g391Crashed();
    // The other installation indexed it in the shared store; the reaper of inst-a sees it there.
    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['not_ours'])
        ->and(g391Web()->run()['status'])->toBe('running');

    // An owner a record could not have been written with: the same.
    $key = g391Web()->key();
    $state = DB::table('harness_session_state')->where('key', $key.':ephemeral')->value('payload');
    $state = json_decode((string) $state, true);
    $state['run']['owner'] = ['installation_id' => 'inst-a', 'host' => 'host-a', 'pid' => '4242', 'lease_id' => 'x', 'lease_until' => 0];
    DB::table('harness_session_state')->where('key', $key.':ephemeral')->update(['payload' => json_encode($state)]);
    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['not_ours'])
        ->and(g391Web()->run()['status'])->toBe('running')
        ->and($this->events)->toBe([]);
});

it('allows for clock skew: a reaper behind the worker reads live, and one far ahead still cannot take a held lease', function (): void {
    $seen = [];
    $this->during['search'] = function () use (&$seen): void {
        // The reaper's clock an hour BEHIND the worker's: the lease looks fresh.
        $seen[] = g391Verdicts(g391Reaper(G391_T0 - 3600, g391Registry('expired'))->sweep());
        // Within the skew margin past the lease: still live.
        $seen[] = g391Verdicts(g391Reaper(G391_T0 + 300 + 30, g391Registry('expired'))->sweep());
        // A DAY ahead, and the host registry says expired (a forged or lapsed
        // heartbeat): the run still holds its lease in the store, by the
        // store's own clock, so it is never ended.
        $seen[] = g391Verdicts(g391Reaper(G391_T0 + 86400, g391Registry('expired'))->sweep());
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('All done.');

    g391Worker()->send('go');

    expect($seen)->toBe([['live'], ['live'], ['held:host_expired']])
        ->and(g391Web()->run()['status'])->toBe('completed')
        ->and(G360::threadText())->toContain('All done.')
        ->and(g391Names($this->events))->toBe(['RunFinished']);
});

it('never reaps a slow but live run, and accepts its real result', function (string $path): void {
    $seen = [];
    $this->during['search'] = function () use (&$seen): void {
        // The tool has blocked far past the run's lease on the worker's own
        // clock, and the reaper on host-b runs every minute; host-a's
        // heartbeat process is live.
        foreach ([1, 2, 3] as $minute) {
            $this->workerClock->at = G391_T0 + 1200 + 60 * $minute;
            $seen[] = g391Verdicts(g391Reaper($this->workerClock->at, g391Registry('live'))->sweep());
        }
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('All done.');

    match ($path) {
        'send' => g391Worker()->send('go'),
        'streamSteps' => iterator_to_array(g391Worker()->streamSteps('go'), false),
    };

    expect($seen)->toBe([['suspect:host_live'], ['suspect:host_live'], ['suspect:host_live']])
        ->and($this->ran['search'])->toBe(1)
        ->and(g391Web()->run()['status'])->toBe('completed')
        ->and(G360::threadText())->toContain('Found it')
        ->and(G360::threadText())->toContain('All done.')
        ->and(g391Names($this->events))->toBe(['RunSuspect', 'RunSuspect', 'RunSuspect', 'RunFinished']);
})->with(['send', 'streamSteps']);

it('fences a reaped run: a worker that wakes after it was reaped writes nothing', function (): void {
    $reaped = null;
    $requestsAtReap = null;
    $this->during['search'] = function () use (&$reaped, &$requestsAtReap): void {
        // The store's clock passes this run's lease while its tool blocks, and
        // its host's heartbeat lapses: the reaper ends it.
        g391ExpireLease(g391Web()->key());
        $reaped = g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep());
        $requestsAtReap = count(Http::recorded());
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('Never asked for.');

    expect(fn () => g391Worker()->send('go'))->toThrow(SessionLockLost::class);

    $run = g391Web()->run();
    expect($reaped)->toBe(['reaped:host_expired'])
        // The reaper's end stands: the woken worker's terminal write was refused.
        ->and($run['status'])->toBe('failed')
        ->and($run['failure'])->toBe('reaped')
        // The woken worker sends nothing more: the lease is checked before
        // every model step, so its next request is never made.
        ->and($requestsAtReap)->toBe(1)
        ->and(Http::recorded())->toHaveCount(1)
        ->and(g391Names($this->events))->toBe(['RunReaped'])
        // The turn's thread writes are fenced by the run lease (round 18),
        // and the reap takes that lease: no row the woken worker writes
        // lands. Only the call's journal, written before the reap, is there.
        ->and(g391Web()->thread()->storedMessages()->where('run_id', $run['id'])->whereIn('type', ['user', 'assistant'])->count())->toBe(0)
        ->and(json_encode(g391Web()->thread()->storedMessages()->pluck('payload')->all()))
        ->not->toContain('Found it')
        ->not->toContain('Never asked for.');
});

it('never takes a lease a new holder took while the reaper stalled, nor deletes it', function (): void {
    $runId = g391Crashed();
    $key = g391Web()->key();
    $holder = null;
    // The reaper stalls after taking the session lock: its lock lapses, and
    // a new holder takes the session (and its run lease) before it resumes.
    $stalling = new class(DB::connection()) extends DatabaseSessionStore
    {
        public ?Closure $onState = null;

        private bool $locked = false;

        public function acquireFencedLock(string $key, int $ttlSeconds, int $waitSeconds): string
        {
            $token = parent::acquireFencedLock($key, $ttlSeconds, $waitSeconds);
            $this->locked = $this->locked || ! str_ends_with($key, ':cancel-lock');

            return $token;
        }

        public function get(string $key): ?array
        {
            $value = parent::get($key);
            if ($this->locked && $this->onState !== null && str_ends_with($key, ':ephemeral')) {
                $stall = $this->onState;
                $this->onState = null;
                $stall();
            }

            return $value;
        }
    };
    $stalling->onState = function () use ($key, &$holder): void {
        g391ExpireLease($key);
        $holder = g391Web();
        $holder->holdFencedLock(300, 0);
    };
    $reaper = new RunReaper($stalling, new DatabaseSessionStore(DB::connection()), new G391Clock(G391_LATE),
        g391Probe([]), g391Registry('expired'), 'inst-a', 'host-b', 30, 86400);

    expect(g391Verdicts($reaper->sweep()))->toBe(['held:host_expired']);
    $lease = $holder->runLease();
    expect($lease)->not->toBeNull()
        // The new holder's lease is still the session's, unexpired.
        ->and(DB::table('harness_run_leases')->where('session_hash', hash('sha256', $key))->value('token'))->toBe($lease['token'])
        ->and(g391Web()->run()['id'])->toBe($runId)
        ->and(g391Web()->run()['status'])->toBe('running')
        // No mark unless the lease was taken: a run it never ended stays unmarked.
        ->and(runRecordOf($key)[$runId])->not->toHaveKey('ended');
});

it('races a resume safely: a resume holding the session is never reaped under it, and a reaped run resumes as a new turn', function (): void {
    $runId = g391Crashed();

    // A resume in another process holds the session lock (it just took it).
    $release = g391Web()->holdFencedLock(300, 0);
    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['held:host_expired'])
        ->and(g391Web()->run()['status'])->toBe('running');
    $release();

    // Reaped first, then the session's next turn starts cleanly.
    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['reaped:host_expired']);
    G360::text('Fresh turn.');
    g391Worker()->send('again');
    expect(g391Web()->run()['status'])->toBe('completed')
        ->and(g391Web()->run()['id'])->not->toBe($runId)
        // The reaper ends a run once: a second sweep finds nothing.
        ->and(g391Reaper(G391_LATE, g391Registry('expired'))->sweep())->toBe([]);
});

it('is not fooled by a host row claiming a heartbeat or a lease', function (): void {
    $seen = [];
    $this->during['search'] = function () use (&$seen): void {
        $session = g391Web();
        $run = $session->run();
        // A host writes rows that claim the run's lease ran out long ago and
        // its heartbeat is stale. A thread row is never read for either.
        $session->thread()->record([new UserMessage(json_encode([
            'owner' => [...$run['owner'], 'lease_until' => 0, 'host' => 'host-b'],
            'heartbeat' => 0, 'status' => 'running', 'reaped' => true,
        ]))], $run['id']);
        $seen[] = g391Verdicts(g391Reaper(G391_T0 + 10, g391Registry('expired'))->sweep());
        $seen[] = g391Verdicts(g391Reaper(G391_LATE, g391Registry('live'))->sweep());
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::text('All done.');

    g391Worker()->send('go');

    expect($seen)->toBe([['live'], ['suspect:host_live']])
        ->and(g391Web()->run()['status'])->toBe('completed');
});

it('never reaps a run parked on a person, and its approval still needs a decision', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $pending = g391Worker()->send('go')->pendingApprovals()[0];
    // A worker killed between writing the parked rows and ending its run
    // leaves it `running`, as a port's parked run always reads.
    $key = g391Web()->key();
    $row = DB::table('harness_session_state')->where('key', $key.':ephemeral')->value('payload');
    $state = json_decode((string) $row, true);
    $runId = $state['run']['id'];
    $state['run'] = [...$state['run'], 'status' => 'running'];
    unset($state['run']['finished_at'], $state['run']['finish_reason']);
    DB::table('harness_session_state')->where('key', $key.':ephemeral')->update(['payload' => json_encode($state)]);
    RunIndex::add(app(SessionStoreManager::class)->durable(), $key, $runId, g391Web()->thread()->getKey());

    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['parked'])
        ->and(g391Web()->approvalStatus($pending->approvalId))->toBe('pending')
        ->and($this->ran['weather'])->toBe(0);

    // Its end was never recorded, so it is no parked run to the next run
    // start: a decision answers its call not run.
    G360::text('Sunny it is.');
    g391Worker()->approve($pending->approvalId);
    expect($this->ran['weather'])->toBe(0)
        ->and(runRecordOf($key)[$runId]['ended'] ?? null)->toBe('failed')
        ->and(toolResultsInThread())->toBe([['weather', AgentRuntime::FAILED_RUN_APPROVAL]]);
});

it('reaps a dead run whose approvals were all decided and never acted on: it waits on no person', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $pending = g391Worker()->send('go')->pendingApprovals()[0];
    // A worker killed after it recorded the decision and before it acted on
    // it leaves its run `running`.
    $key = g391Web()->key();
    $row = DB::table('harness_session_state')->where('key', $key.':ephemeral')->value('payload');
    $state = json_decode((string) $row, true);
    $runId = $state['run']['id'];
    $state['run'] = [...$state['run'], 'status' => 'running'];
    unset($state['run']['finished_at'], $state['run']['finish_reason']);
    DB::table('harness_session_state')->where('key', $key.':ephemeral')->update(['payload' => json_encode($state)]);
    RunIndex::add(app(SessionStoreManager::class)->durable(), $key, $runId, g391Web()->thread()->getKey());
    g391Web()->thread()->record([new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse($pending->approvalId, true)])], $runId);
    expect(g391Web()->thread()->pendingApprovalIds())->toBe([]);

    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['reaped:host_expired'])
        ->and(runRecordOf($key)[$runId]['ended'] ?? null)->toBe('failed')
        ->and($this->ran['weather'])->toBe(0);
});

it('keeps a decided approval of a reaped run exactly as it was: interrupted calls never run again', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $pending = g391Worker()->send('go')->pendingApprovals()[0];
    $reaped = null;
    $ran = &$this->ran;
    // The approved call is running when its worker's lease lapses and its host dies.
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, &$reaped): string {
                $ran['weather']++;
                g391ExpireLease(g391Web()->key());
                $reaped = g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep());

                return 'Sunny';
            }),
    ]);
    G360::text('Never asked for.');

    expect(fn () => g391Worker()->approve($pending->approvalId))->toThrow(SessionLockLost::class);
    expect($reaped)->toBe(['reaped:host_expired'])
        ->and($this->ran['weather'])->toBe(1);
    $status = g391Web()->approvalStatus($pending->approvalId);
    // Approved and started, never a fresh pending approval: it may have run,
    // so nothing runs it again.
    expect($status)->not->toBe('pending');

    G360::text('Later turn.');
    g391Worker()->send('');
    expect($this->ran['weather'])->toBe(1);
});

/** The session's durable run record, by run id. */
function runRecordOf(string $sessionKey): array
{
    $stored = app(SessionStoreManager::class)->durable()->get($sessionKey.':run-trees');

    return is_array($stored['runs'] ?? null) ? $stored['runs'] : [];
}

/** Every tool result in the thread, as [tool name, result], oldest first. */
function toolResultsInThread(): array
{
    $results = [];
    foreach (g391Web()->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $results[] = [$result->toolName, $result->result];
            }
        }
    }

    return $results;
}

it('ends the approvals of a stream-continued run it reaps: a later continue runs none of the rest', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'search']);
    G360::calls([['weather', ['city' => 'Detroit']], ['search', ['query' => 'tigers']], ['search', ['query' => 'lions']]]);
    $parked = g391Worker()->send('go');
    $askedRunId = g391Web()->run()['id'];
    $reaped = null;
    $ran = &$this->ran;
    // The first approved call is running when its worker's lease lapses and its host dies.
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, &$reaped): string {
                $ran['weather']++;
                g391ExpireLease(g391Web()->key());
                $reaped = g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep());

                return 'Sunny';
            }),
    ]);
    G360::text('Never asked for.');
    $decisions = array_map(fn ($request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $parked->pendingApprovals());
    expect($decisions)->toHaveCount(3);

    // Streamed: the run that asked the approvals is the run that resolves them.
    expect(fn () => iterator_to_array(g391Worker()->streamDecision($decisions), false))->toThrow(SessionLockLost::class);
    $run = g391Web()->run();
    expect($reaped)->toBe(['reaped:host_expired'])
        ->and([$run['id'], $run['status'], $run['failure']])->toBe([$askedRunId, 'failed', 'reaped'])
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1]);

    // A later turn takes the run slot, and continues.
    G360::text('Later turn.');
    g391Worker()->send('');

    $searches = array_values(array_filter(toolResultsInThread(), fn (array $result): bool => $result[0] === 'search'));
    expect(g391Web()->run()['id'])->not->toBe($askedRunId)
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1])
        ->and($searches)->toBe([
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
        ]);
});

it('keeps a run it reaped failed in the durable run record once a later run takes the slot', function (): void {
    $earlier = g391Web();
    $earlier->beginRun('run_earlier', 'chat', 'openai', 'gpt-4o');
    $earlier->completeRun('run_earlier', 'stop');
    $runId = g391Crashed();
    $before = runRecordOf(g391Web()->key());

    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['reaped:host_expired']);
    $after = runRecordOf(g391Web()->key());
    // Only the reaped run's entry changes, and only by its failed mark.
    expect($after)->toBe([...$before, $runId => [...$before[$runId], 'ended' => 'failed']]);

    g391Web()->beginRun('run_later', 'chat', 'openai', 'gpt-4o');
    expect(g391Web()->runEndedFailed($runId))->toBeTrue()
        ->and(g391Web()->approvalsEndedFailed($runId))->toBeTrue()
        ->and(g391Web()->approvalsEndedFailed('run_earlier'))->toBeFalse()
        ->and(g391Web()->approvalsEndedFailed('run_later'))->toBeFalse();
});

it('marks no run failed that it did not end failed: a held run, or one it ended cancelled', function (): void {
    $runId = g391Crashed();
    $release = g391Web()->holdFencedLock(300, 0);
    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['held:host_expired'])
        ->and(runRecordOf(g391Web()->key())[$runId])->not->toHaveKey('ended');
    $release();

    $cancelled = g391Crashed('Bob');
    expect(g391Web('Bob')->cancel($cancelled))->toBe(CancelOutcome::Ok)
        ->and(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['reaped:host_expired', 'reaped:host_expired'])
        ->and(g391Web('Bob')->run()['status'])->toBe('cancelled')
        ->and(runRecordOf(g391Web('Bob')->key())[$cancelled])->not->toHaveKey('ended')
        ->and(g391Web('Bob')->runEndedFailed($cancelled))->toBeFalse();
});

/** A durable store whose next `$throws` writes of a session's run record fail. */
final class MarkFailsStore extends DatabaseSessionStore
{
    public int $throws = 0;

    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        if ($this->throws > 0 && str_ends_with($key, ':run-trees')) {
            $this->throws--;
            throw new RuntimeException('durable write failed');
        }
        parent::put($key, $payload, $ttlSeconds);
    }
}

function markFailsStore(int $throws = 1): MarkFailsStore
{
    $store = new MarkFailsStore(DB::connection());
    $store->throws = $throws;

    return $store;
}

it('writes the failed mark before it ends a run: a mark that cannot be written leaves the run running and indexed', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'search']);
    G360::calls([['weather', ['city' => 'Detroit']], ['search', ['query' => 'tigers']], ['search', ['query' => 'lions']]]);
    $parked = g391Worker()->send('go');
    $askedRunId = g391Web()->run()['id'];
    $key = g391Web()->key();
    $reaped = null;
    $ran = &$this->ran;
    // The reaper's mark write fails once, while the first approved call runs.
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, &$reaped, $key): string {
                $ran['weather']++;
                g391ExpireLease($key);
                $reaper = new RunReaper(new DatabaseSessionStore(DB::connection()), markFailsStore(), new G391Clock(G391_LATE),
                    g391Probe([]), g391Registry('expired'), 'inst-a', 'host-b', 30, 86400);
                $reaped = g391Verdicts($reaper->sweep());

                return 'Sunny';
            }),
    ]);
    G360::text('Never asked for.');
    $decisions = array_map(fn ($request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $parked->pendingApprovals());
    expect($decisions)->toHaveCount(3);

    try {
        iterator_to_array(g391Worker()->streamDecision($decisions), false);
    } catch (SessionLockLost) {
        // The reaper took the run's lease before its mark write failed.
    }
    $run = g391Web()->run();
    $indexed = RunIndex::all(app(SessionStoreManager::class)->durable());
    // The reaper ended nothing: the slot still says running, the run is
    // still indexed. The worker lost the lease, so it wrote nothing: no
    // mark and no end (fail-closed), and it announced no end either.
    expect($reaped)->toBe([])
        ->and([$run['id'], $run['status']])->toBe([$askedRunId, 'running'])
        ->and($indexed[$key]['run'] ?? null)->toBe($askedRunId)
        ->and(runRecordOf($key)[$askedRunId] ?? [])->not->toHaveKey('ended')
        ->and(g391Names($this->events))->not->toContain('RunFailed')
        ->and(g391Names($this->events))->not->toContain('RunReaped')
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1]);

    // The next sweep ends it, marked; a later turn runs none of the rest.
    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['reaped:host_expired'])
        ->and(runRecordOf($key)[$askedRunId]['ended'] ?? null)->toBe('failed');
    G360::text('Later turn.');
    g391Worker()->send('');

    $searches = array_values(array_filter(toolResultsInThread(), fn (array $result): bool => $result[0] === 'search'));
    expect(g391Web()->run()['id'])->not->toBe($askedRunId)
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1])
        ->and($searches)->toBe([
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
        ]);
});

it('writes a failing run’s mark before its end: the slot never says failed while the record lacks the mark', function (): void {
    $participant = Participant::query()->firstOrCreate(['name' => 'Ada']);
    $durable = markFailsStore(0);
    $seen = [];
    $ephemeral = new class(DB::connection()) extends DatabaseSessionStore
    {
        public ?Closure $onPut = null;

        public function put(string $key, array $payload, ?int $ttlSeconds = null): void
        {
            if ($this->onPut !== null) {
                ($this->onPut)($key, $payload);
            }
            parent::put($key, $payload, $ttlSeconds);
        }
    };
    $session = new Session($participant, 'chat', $ephemeral, $durable, runtime: app(AgentRuntime::class));
    $session->beginRun('run_fails', 'chat', 'openai', 'gpt-4o');
    $key = $session->key();
    $durable->throws = 1;
    $ephemeral->onPut = function (string $stored, array $payload) use (&$seen, $key): void {
        $run = is_array($payload['run'] ?? null) ? $payload['run'] : [];
        if ($stored === $key.':ephemeral' && ($run['status'] ?? null) === 'failed') {
            $seen[] = (runRecordOf($key)[$run['id']]['ended'] ?? null) === 'failed';
        }
    };

    // The mark cannot be written: nothing ends, the slot still says running.
    expect(fn () => $session->failRun('run_fails', 'boom'))->toThrow(RuntimeException::class, 'durable write failed');
    expect(g391Web()->run()['status'])->toBe('running')
        ->and(runRecordOf($key)['run_fails'])->not->toHaveKey('ended')
        ->and($seen)->toBe([]);

    // Once it can be, the mark is there before the write that ends the run.
    $session->failRun('run_fails', 'boom');
    expect(g391Web()->run()['status'])->toBe('failed')
        ->and(runRecordOf($key)['run_fails']['ended'] ?? null)->toBe('failed')
        ->and($seen)->toBe([true]);

    // A run the slot does not hold is never marked.
    $session->beginRun('run_held', 'chat', 'openai', 'gpt-4o');
    expect(fn () => $session->failRun('run_other', 'boom'))->toThrow(LogicException::class)
        ->and(runRecordOf($key))->not->toHaveKey('run_other')
        ->and(runRecordOf($key)['run_held'])->not->toHaveKey('ended');
});

it('writes nothing to the run record from a worker that lost its run lease', function (): void {
    $worker = g391Worker();
    $worker->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $worker->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    $key = $worker->key();
    // Another owner holds the run lease now, and its run's entry is stored.
    RunLeases::take($key, 'another-owner', RunLeases::nowMs() + 300_000);
    $durable = app(SessionStoreManager::class)->durable();
    $durable->put($key.':run-trees', ['seq' => 7, 'runs' => ['run_next' => ['tree' => 'tree_next', 'depth' => 1, 'seq' => 7]]]);
    $before = json_encode($durable->get($key.':run-trees'));

    try {
        $worker->failRun($runId, 'boom');
    } catch (Throwable) {
        // The end itself is refused for the lost lease; the reaper ends it.
    }

    expect(json_encode($durable->get($key.':run-trees')))->toBe($before)
        ->and(runRecordOf($key))->not->toHaveKey($runId);
});

// The run lease's end is set on this process's clock before the session lock
// is taken, and the lock expires on the store's clock: the lease can lapse
// while the session lock is still this worker's. Its end, whichever it is, is
// then refused whole and left to the reaper; a run that cannot end as it
// meant to is marked failed first, unless a cancel ends it.
it('refuses every end of a run whose lease lapsed while its session lock is still held', function (string $end): void {
    $worker = g391Worker();
    $worker->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $worker->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    $key = $worker->key();
    DB::table('harness_run_leases')->update(['lease_until' => 1]);

    $refused = null;
    try {
        match ($end) {
            'failed' => $worker->failRun($runId, 'boom'),
            'completed' => $worker->completeRun($runId, 'stop'),
            'cancelled' => $worker->cancelRun($runId),
            'awaiting_tool' => $worker->awaitTool($runId, ['search']),
        };
    } catch (SessionLockLost $lost) {
        $refused = $lost->isWriteRejected();
    }

    $indexed = RunIndex::all(app(SessionStoreManager::class)->durable());
    expect($refused)->toBeTrue()
        ->and(g391Web()->run()['status'])->toBe('running')
        ->and($indexed[$key]['run'] ?? null)->toBe($runId)
        ->and(runRecordOf($key)[$runId]['ended'] ?? null)->toBe($end === 'cancelled' ? null : 'failed');
})->with(['failed', 'completed', 'cancelled', 'awaiting_tool']);

// A waiting run a cancel reached is closed by whoever settles its tools, in
// one section under the cancel lock that writes its end directly: that end
// is refused whole for a lapsed lease too, its one RunCancelled unclaimed.
it('refuses the close of a cancelled waiting run whose lease lapsed: nothing written, nothing claimed', function (): void {
    $worker = g391Worker();
    $worker->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $worker->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    $worker->awaitTool($runId, ['search']);
    $key = $worker->key();
    $durable = app(SessionStoreManager::class)->durable();
    $durable->put($key.':cancel', ['runs' => [$runId => now()->toIso8601String()]]);
    DB::table('harness_run_leases')->update(['lease_until' => 1]);

    expect(fn () => $worker->closeCancelledAwaiting($runId))->toThrow(SessionLockLost::class);
    expect(g391Web()->runStatus($runId))->toBe('awaiting_tool')
        ->and($durable->get($key.':cancel-announced'))->toBeNull()
        ->and(runRecordOf($key)[$runId]['ended'] ?? null)->toBeNull();
});

// A run waiting on a tool that outlasts its turn is not a dead run: the next
// run to take the slot never marks it failed, and its record keeps no mark
// that would refuse what its completion resumes.
it('never marks a run waiting on its tool failed when the next run takes the slot', function (): void {
    $worker = g391Worker();
    $release = $worker->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $worker->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    $worker->awaitTool($runId, ['search']);
    $release();
    $key = $worker->key();

    $next = g391Worker();
    $next->holdFencedLock(300, 0);
    $next->beginRun('run_'.bin2hex(random_bytes(12)), 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);

    expect(runRecordOf($key)[$runId]['ended'] ?? null)->toBeNull()
        ->and(g391Web()->approvalsEndedFailed($runId))->toBeFalse();
});

// Every write of a run's record made on its behalf is fenced by its run
// lease, as its run tree is: a worker whose lease another owner took writes
// no `resolves` mark, and no park mark, into the record.
it('fences a run record write made on a run’s behalf by its run lease', function (): void {
    $worker = g391Worker();
    $worker->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $worker->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    $key = $worker->key();
    RunLeases::take($key, 'another-owner', RunLeases::nowMs() + 300_000);

    expect(fn () => $worker->rememberResolving($runId, 'run_asked'))->toThrow(SessionLockLost::class);
    expect(runRecordOf($key)[$runId])->not->toHaveKey('resolves')
        ->and(runRecordOf($key))->not->toHaveKey('run_asked');
});

it('keeps the failure a run ended with as the cause of the lease loss that refused its end', function (string $path): void {
    // The run lease lapses while the provider request is in flight, and the request fails.
    G360::$onRequest = function (): void {
        DB::table('harness_run_leases')->update(['lease_until' => 1]);
    };
    G360::$queue[] = G360::FAIL;

    $caught = null;
    try {
        $path === 'send' ? g391Worker()->send('go') : iterator_to_array(g391Worker()->stream('go'), false);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    $causes = [];
    for ($cause = $caught; $cause !== null; $cause = $cause->getPrevious()) {
        $causes[] = $cause::class.($cause instanceof SessionLockLost ? '' : ': '.$cause->getMessage());
    }
    $key = g391Web()->key();
    expect($caught)->toBeInstanceOf(SessionLockLost::class)
        ->and(implode(' < ', $causes))->toContain('RuntimeException: provider down')
        ->and(g391Web()->run()['status'])->toBe('running')
        ->and(RunIndex::all(app(SessionStoreManager::class)->durable())[$key]['run'] ?? null)->toBe(g391Web()->run()['id'])
        ->and(runRecordOf($key)[g391Web()->run()['id']]['ended'] ?? null)->toBe('failed')
        ->and(g391Names($this->events))->not->toContain('RunFailed');
})->with(['send', 'stream']);

it('leaves a run whose lease lapsed mid-call to the reaper: marked and ended there, its approvals refused later', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'search']);
    G360::calls([['weather', ['city' => 'Detroit']], ['search', ['query' => 'tigers']], ['search', ['query' => 'lions']]]);
    $parked = g391Worker()->send('go');
    $askedRunId = g391Web()->run()['id'];
    $key = g391Web()->key();
    $ran = &$this->ran;
    // The first approved call outlives the run lease; the session lock is still the worker's.
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran['weather']++;
                DB::table('harness_run_leases')->update(['lease_until' => 1]);

                return 'Sunny';
            }),
    ]);
    G360::text('Never asked for.');
    $decisions = array_map(fn ($request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $parked->pendingApprovals());
    expect($decisions)->toHaveCount(3);

    expect(fn () => iterator_to_array(g391Worker()->streamDecision($decisions), false))->toThrow(SessionLockLost::class);
    $run = g391Web()->run();
    $indexed = RunIndex::all(app(SessionStoreManager::class)->durable());
    // Nothing ended: the slot still says running, the run is still indexed,
    // and no end was announced; the worker marked it failed.
    expect([$run['id'], $run['status']])->toBe([$askedRunId, 'running'])
        ->and($indexed[$key]['run'] ?? null)->toBe($askedRunId)
        ->and(runRecordOf($key)[$askedRunId]['ended'] ?? null)->toBe('failed')
        ->and(g391Names($this->events))->not->toContain('RunFailed')
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1]);

    // The next sweep marks it and ends it.
    g391ExpireLease($key);
    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['reaped:host_expired'])
        ->and(runRecordOf($key)[$askedRunId]['ended'] ?? null)->toBe('failed')
        ->and(g391Web()->run()['status'])->toBe('failed');

    // A later turn takes the slot and runs none of the rest.
    G360::text('Later turn.');
    g391Worker()->send('');

    $searches = array_values(array_filter(toolResultsInThread(), fn (array $result): bool => $result[0] === 'search'));
    expect(g391Web()->run()['id'])->not->toBe($askedRunId)
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1])
        ->and($searches)->toBe([
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
        ]);
});

/** The failure and every cause behind it, as "Class: message", outermost first. */
function causeChain(?Throwable $caught): string
{
    $causes = [];
    for ($cause = $caught; $cause !== null; $cause = $cause->getPrevious()) {
        $causes[] = $cause::class.($cause instanceof SessionLockLost ? '' : ': '.$cause->getMessage());
    }

    return implode(' < ', $causes);
}

it('never ends a streamed run whose lease lapsed after a step finished: no completed end, nothing announced', function (string $path): void {
    if ($path === 'capped') {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing.openai.gpt-4o', ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]);
    }
    // Step 1 calls search; the run lease lapses during request 2, which fails.
    $requests = 0;
    G360::$onRequest = function () use (&$requests): void {
        if (++$requests === 2) {
            DB::table('harness_run_leases')->update(['lease_until' => 1]);
        }
    };
    G360::calls([['search', ['query' => 'tigers']]]);
    G360::$queue[] = G360::FAIL;

    $caught = null;
    try {
        iterator_to_array(g391Worker()->stream('go'), false);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    $run = g391Web()->run();
    $key = g391Web()->key();
    expect($requests)->toBe(2)
        ->and($caught)->toBeInstanceOf(SessionLockLost::class)
        ->and(causeChain($caught?->getPrevious()))->toBe('RuntimeException: provider down')
        ->and([$run['status'], $run['finish_reason'] ?? null, $run['failure'] ?? null])->toBe(['running', null, null])
        ->and(RunIndex::all(app(SessionStoreManager::class)->durable())[$key]['run'] ?? null)->toBe($run['id'])
        ->and(g391Names($this->events))->not->toContain('RunFinished')
        ->and(g391Names($this->events))->not->toContain('RunFailed')
        ->and($this->ran)->toBe(['search' => 1, 'weather' => 0]);
})->with(['step', 'capped']);

it('refuses the approvals of a run whose lease lapsed mid-call, before any reaper ends it', function (string $registry): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'search']);
    G360::calls([['weather', ['city' => 'Detroit']], ['search', ['query' => 'tigers']], ['search', ['query' => 'lions']]]);
    $parked = g391Worker()->send('go');
    $askedRunId = g391Web()->run()['id'];
    $key = g391Web()->key();
    $ran = &$this->ran;
    // The first approved call outlives the run lease; the session lock is still the worker's.
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran): string {
                $ran['weather']++;
                DB::table('harness_run_leases')->update(['lease_until' => 1]);

                return 'Sunny';
            }),
    ]);
    G360::text('Never asked for.');
    $decisions = array_map(fn ($request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $parked->pendingApprovals());
    expect($decisions)->toHaveCount(3);

    expect(fn () => iterator_to_array(g391Worker()->streamDecision($decisions), false))->toThrow(SessionLockLost::class);
    // Marked failed, still running and indexed: its end is the reaper's.
    expect(runRecordOf($key)[$askedRunId]['ended'] ?? null)->toBe('failed')
        ->and([g391Web()->run()['id'], g391Web()->run()['status']])->toBe([$askedRunId, 'running']);

    // The worker is alive (the reaper only suspects it), or nothing sweeps.
    $sweep = $registry === 'none' ? [] : g391Verdicts(g391Reaper(G391_LATE, g391Registry($registry))->sweep());
    expect($sweep)->toBe($registry === 'none' ? [] : ['suspect:host_live']);

    // A later turn takes the slot and runs none of the rest.
    G360::text('Later turn.');
    g391Worker()->send('');

    $searches = array_values(array_filter(toolResultsInThread(), fn (array $result): bool => $result[0] === 'search'));
    expect(g391Web()->run()['id'])->not->toBe($askedRunId)
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1])
        ->and($searches)->toBe([
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
        ]);
})->with(['none', 'live']);

it('refuses the approvals of a run its worker lost the session to, when the next turn takes the slot unreaped', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'search']);
    G360::calls([['weather', ['city' => 'Detroit']], ['search', ['query' => 'tigers']], ['search', ['query' => 'lions']]]);
    $parked = g391Worker()->send('go');
    $askedRunId = g391Web()->run()['id'];
    $key = g391Web()->key();
    $ran = &$this->ran;
    // The first approved call outlives the run lease AND the session lock:
    // the worker can prove nothing is still its own, so it writes nothing.
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, $key): string {
                $ran['weather']++;
                DB::table('harness_run_leases')->update(['lease_until' => 1]);
                g391ExpireLease($key);

                return 'Sunny';
            }),
    ]);
    G360::text('Never asked for.');
    $decisions = array_map(fn ($request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $parked->pendingApprovals());

    expect(fn () => iterator_to_array(g391Worker()->streamDecision($decisions), false))->toThrow(SessionLockLost::class);
    expect(runRecordOf($key)[$askedRunId] ?? [])->not->toHaveKey('ended')
        ->and(g391Web()->run()['status'])->toBe('running');

    // No sweep: the next turn takes the session, and the slot.
    G360::text('Later turn.');
    g391Worker()->send('');

    $searches = array_values(array_filter(toolResultsInThread(), fn (array $result): bool => $result[0] === 'search'));
    expect(g391Web()->run()['id'])->not->toBe($askedRunId)
        ->and(runRecordOf($key)[$askedRunId]['ended'] ?? null)->toBe('failed')
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1])
        ->and($searches)->toBe([
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
            ['search', AgentRuntime::FAILED_RUN_APPROVAL],
        ]);
});

/**
 * A run parked on three approvals, continued by a stream that decides only
 * the first `$decide` of them, for `$test`: the first approved call (weather) outlives the
 * run lease, and with `$lock` 'lost' the session lock too.
 *
 * @return array{0: string, 1: string, 2: list<ToolApprovalResponse>} [session key, asked run id, the undecided approvals]
 */
function partlyDecidedRun(object $test, string $lock, int $decide): array
{
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather', 'search']);
    G360::calls([['weather', ['city' => 'Detroit']], ['search', ['query' => 'tigers']], ['search', ['query' => 'lions']]]);
    $parked = g391Worker()->send('go');
    $askedRunId = g391Web()->run()['id'];
    $key = g391Web()->key();
    $ran = &$test->ran;
    app(ToolRegistry::class)->registerMany([
        (new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
            ->using(function (string $city) use (&$ran, $key, $lock): string {
                $ran['weather']++;
                DB::table('harness_run_leases')->update(['lease_until' => 1]);
                if ($lock === 'lost') {
                    g391ExpireLease($key);
                }

                return 'Sunny';
            }),
    ]);
    G360::text('Never asked for.');
    $all = array_map(fn ($request): ToolApprovalResponse => new ToolApprovalResponse($request->approvalId, true), $parked->pendingApprovals());
    expect($all)->toHaveCount(3);

    expect(fn () => iterator_to_array(g391Worker()->streamDecision(array_slice($all, 0, $decide)), false))->toThrow(SessionLockLost::class);
    expect([g391Web()->run()['id'], g391Web()->run()['status']])->toBe([$askedRunId, 'running'])
        ->and($test->ran)->toBe(['search' => 0, 'weather' => 1]);

    return [$key, $askedRunId, array_slice($all, $decide)];
}

/** @return list<string> the result of every search call, oldest first */
function searchResults(): array
{
    return array_values(array_map(fn (array $result): string => $result[1],
        array_filter(toolResultsInThread(), fn (array $result): bool => $result[0] === 'search')));
}

// A run that decided ANY of its approvals began acting on a person's
// decision, so it is never read as parked on a person, however many of its
// approvals are still pending: the next turn to take its slot marks it failed,
// and nothing decided into it runs.
it('refuses the decided approvals of a run that decided some and left others pending, when the next turn takes the slot', function (string $lock): void {
    [$key, $askedRunId] = partlyDecidedRun($this, $lock, 2);
    expect(runRecordOf($key)[$askedRunId]['ended'] ?? null)->toBe($lock === 'held' ? 'failed' : null)
        ->and(g391Web()->thread()->pendingApprovalIds())->toHaveCount(1);

    // No sweep: the next turn takes the session, and the slot.
    G360::text('Later turn.');
    G360::text('Later turn 2.');
    g391Worker()->send('');

    expect(g391Web()->run()['id'])->not->toBe($askedRunId)
        ->and(runRecordOf($key)[$askedRunId]['ended'] ?? null)->toBe('failed')
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1])
        ->and(searchResults()[0] ?? null)->toBe(AgentRuntime::FAILED_RUN_APPROVAL);
})->with(['held', 'lost']);

it('refuses a later decision into a run that decided one approval and left the rest pending', function (string $lock): void {
    [$key, $askedRunId, $rest] = partlyDecidedRun($this, $lock, 1);
    expect(g391Web()->thread()->pendingApprovalIds())->toHaveCount(2);

    // The person decides another of the run's approvals on a later turn.
    G360::text('Later turn.');
    G360::text('Later turn 2.');
    try {
        iterator_to_array(g391Worker()->streamDecision([$rest[0]]), false);
    } catch (Throwable) {
        // Whether it refuses or runs on, nothing decided into the run runs.
    }

    expect(runRecordOf($key)[$askedRunId]['ended'] ?? null)->toBe('failed')
        ->and($this->ran)->toBe(['search' => 0, 'weather' => 1])
        ->and(searchResults()[0] ?? null)->toBe(AgentRuntime::FAILED_RUN_APPROVAL);
})->with(['held', 'lost']);

it('reaps a dead run that decided some of its approvals: only a run none of whose approvals was decided is parked', function (): void {
    [$key, $askedRunId] = partlyDecidedRun($this, 'lost', 2);

    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['reaped:host_expired'])
        ->and(runRecordOf($key)[$askedRunId]['ended'] ?? null)->toBe('failed')
        ->and(g391Web()->run()['status'])->toBe('failed');

    G360::text('Later turn.');
    G360::text('Later turn 2.');
    g391Worker()->send('');
    expect($this->ran)->toBe(['search' => 0, 'weather' => 1])
        ->and(searchResults()[0] ?? null)->toBe(AgentRuntime::FAILED_RUN_APPROVAL);
});

// A run whose completed end is refused for a lapsed lease is marked failed,
// as the reaper would end it, unless a cancel ends it or it is still parked
// on a person untouched. A run that took up another run's approvals
// (`resolves`) acted on a person's decision, so it is never read as parked.
it('marks a run refused its completed end failed, unless a cancel ends it or it is parked on a person untouched', function (string $case, ?string $mark): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    g391Worker()->send('go');
    $key = g391Web()->key();
    $durable = app(SessionStoreManager::class)->durable();
    // The run parked on the approval, begun again as a stream continues it;
    // or a run of its own, which no person is parked on.
    $runId = in_array($case, ['parked', 'resolves'], true) ? g391Web()->run()['id'] : 'run_'.bin2hex(random_bytes(12));
    if ($case === 'resolves') {
        $stored = $durable->get($key.':run-trees');
        $stored['runs'][$runId]['resolves'] = 'run_other';
        $durable->put($key.':run-trees', $stored);
    }
    if ($case === 'cancelled') {
        $durable->put($key.':cancel', ['runs' => [$runId => now()->toIso8601String()]]);
    }
    $worker = g391Worker();
    $worker->holdFencedLock(300, 0);
    $worker->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    DB::table('harness_run_leases')->update(['lease_until' => 1]);

    expect(fn () => $worker->completeRun($runId, 'stop'))->toThrow(SessionLockLost::class);
    expect(runRecordOf($key)[$runId]['ended'] ?? null)->toBe($mark)
        ->and(g391Web()->run()['status'])->toBe('running');
})->with([
    'a run no person is parked on' => ['unparked', 'failed'],
    'a run whose cancel was requested' => ['cancelled', null],
    'a run parked on a person, untouched' => ['parked', null],
    'a parked run that took up another run’s approvals' => ['resolves', 'failed'],
]);

/** A durable store that records whether each write of a run record was made under that record's own lock. */
final class RecordLockStore extends DatabaseSessionStore
{
    /** @var array<string, int> */
    private array $held = [];

    /** @var list<bool> */
    public array $locked = [];

    public function withLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        return parent::withLock($key, function () use ($key, $callback): mixed {
            $this->held[$key] = ($this->held[$key] ?? 0) + 1;
            try {
                return $callback();
            } finally {
                $this->held[$key]--;
            }
        }, $ttlSeconds, $waitSeconds);
    }

    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        if (str_ends_with($key, ':run-trees')) {
            $this->locked[] = ($this->held[$key] ?? 0) > 0;
        }
        parent::put($key, $payload, $ttlSeconds);
    }
}

// The session lock is the ephemeral store's, so it cannot fence a write of
// the durable run record: every write of the record is a merge under the
// record's own lock instead, so a failed mark written just after another
// worker took the session never writes over that worker's entry.
it('writes the run record only under its own lock: a run begun, its failed mark, and the reaper’s', function (): void {
    $durable = new RecordLockStore(DB::connection());
    $worker = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat',
        new DatabaseSessionStore(DB::connection()), $durable, runtime: app(AgentRuntime::class));
    $worker->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $worker->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    DB::table('harness_run_leases')->update(['lease_until' => 1]);
    expect(fn () => $worker->failRun($runId, 'boom'))->toThrow(SessionLockLost::class);
    Session::recordRunEndedFailed($durable, $worker->key(), 'run_reaped');

    $record = $durable->get($worker->key().':run-trees')['runs'] ?? [];
    expect($durable->locked)->toBe([true, true, true])
        ->and($record[$runId]['ended'] ?? null)->toBe('failed')
        ->and($record['run_reaped']['ended'] ?? null)->toBe('failed');
});

/** A durable store whose run record's lock, once armed, is contended (the 5s wait given up) or meets a store error. */
final class MarkLockFailsStore extends DatabaseSessionStore
{
    public ?string $armed = null;

    public int $refused = 0;

    public function withLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
    {
        if ($this->armed !== null && str_ends_with($key, ':run-trees')) {
            $this->refused++;

            throw $this->armed === 'contended'
                ? SessionLocked::forKey($key, $waitSeconds)
                : new RuntimeException('store down');
        }

        return parent::withLock($key, $callback, $ttlSeconds, $waitSeconds);
    }
}

// The failed mark is a courtesy to the reaper, written under the run
// record's own lock: when that lock is contended or the store errors, the
// caller still gets the rejected-write lease loss its end met, never the
// mark's failure in its place, and the run is left running and indexed.
it('gives the caller the rejected-write lease loss when the failed mark of a lapsed run cannot be written', function (string $end, string $how): void {
    $durable = new MarkLockFailsStore(DB::connection());
    $worker = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat',
        new DatabaseSessionStore(DB::connection()), $durable, runtime: app(AgentRuntime::class));
    $worker->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $worker->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    DB::table('harness_run_leases')->update(['lease_until' => 1]);
    $durable->armed = $how;

    $caught = null;
    try {
        $end === 'failed' ? $worker->failRun($runId, 'boom') : $worker->completeRun($runId, 'stop');
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    $indexed = RunIndex::all(app(SessionStoreManager::class)->durable());
    expect($caught)->toBeInstanceOf(SessionLockLost::class)
        ->and($caught instanceof SessionLockLost && $caught->isWriteRejected())->toBeTrue()
        ->and($durable->refused)->toBe(1)
        ->and(g391Web()->run()['status'])->toBe('running')
        ->and($indexed[$worker->key()]['run'] ?? null)->toBe($runId)
        ->and(runRecordOf($worker->key())[$runId]['ended'] ?? null)->toBeNull()
        ->and(g391Names($this->events))->not->toContain('RunFailed');
})->with(['failed', 'completed'])->with(['contended', 'store error']);

/** A fence that lets the run lease lapse as the run record's fenced write is about to open, once armed. */
final class LeaseLapsesAtRecordFence extends DurableFence
{
    public bool $armed = false;

    public int $lapsed = 0;

    #[Override]
    protected function beforeTransaction(array $lease, string $storeKey): void
    {
        if ($this->armed && str_ends_with($storeKey, ':run-trees')) {
            $this->armed = false;
            $this->lapsed++;
            DB::table('harness_run_leases')->update(['lease_until' => 1]);
        }
    }
}

// The lease lapses AFTER a failing run's end passed its first lapse check and
// before its fenced failed mark is written: the fence refuses the mark, and
// the end is then refused as a lapsed one. The run is still marked failed
// (the slot still holds it running, its lease is still its own), the slot is
// left running and indexed for the reaper, and the caller gets the
// rejected-write lease loss.
it('marks a failing run failed when its lease lapses between its lapse check and its fenced failed mark', function (): void {
    $participant = Participant::query()->firstOrCreate(['name' => 'Ada']);
    $worker = app(PrismHarness::class)->for($participant)->session('chat');
    $worker->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $worker->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    $key = $worker->key();
    $fence = new LeaseLapsesAtRecordFence;
    app()->instance(DurableFence::class, $fence);
    $fence->armed = true;

    $caught = null;
    try {
        $worker->failRun($runId, 'boom');
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    $durable = app(SessionStoreManager::class)->durable();
    $record = $durable->get($key.':run-trees');
    $observer = new Session($participant, 'chat', new DatabaseSessionStore(DB::connection()),
        new DatabaseSessionStore(DB::connection()), runtime: app(AgentRuntime::class));
    expect($fence->lapsed)->toBe(1)
        ->and($caught)->toBeInstanceOf(SessionLockLost::class)
        ->and($caught instanceof SessionLockLost && $caught->isWriteRejected())->toBeTrue()
        ->and($observer->run()['id'] ?? null)->toBe($runId)
        ->and($observer->run()['status'] ?? null)->toBe('running')
        ->and(RunIndex::all($durable)[$key]['run'] ?? null)->toBe($runId)
        ->and($record['runs'][$runId]['ended'] ?? null)->toBe('failed')
        ->and(array_map(fn (object $event): string => class_basename($event), $this->events))->not->toContain('RunFailed');
});

/** A durable store whose first read of a run tree's record meets a lease loss: the run lease lapsed, the write refused. */
final class TreeReadLosesLeaseStore extends DatabaseSessionStore
{
    public bool $armed = true;

    public function get(string $key): ?array
    {
        if ($this->armed && preg_match('/:run-tree:[^:]+$/', $key) === 1) {
            $this->armed = false;
            DB::table('harness_run_leases')->update(['lease_until' => 1]);

            throw SessionLockLost::afterRejectedWrite(substr($key, 0, (int) strpos($key, ':run-tree:')));
        }

        return parent::get($key);
    }
}

// A run whose write is refused for a lapsed lease, while its session lock is
// still its own, is marked failed by whichever path the refusal reached:
// here as its run tree is opened, before any step, and as its start is
// announced. Its end is left to the reaper.
it('marks a run failed when its lease lapses as its run tree is opened, before any step', function (): void {
    $durable = new TreeReadLosesLeaseStore(DB::connection());
    $worker = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat',
        new DatabaseSessionStore(DB::connection()), $durable, runtime: app(AgentRuntime::class));

    expect(fn () => $worker->send('go'))->toThrow(SessionLockLost::class);
    $runId = g391Web()->run()['id'];
    expect($durable->armed)->toBeFalse()
        ->and(g391Web()->run()['status'])->toBe('running')
        ->and(runRecordOf($worker->key())[$runId]['ended'] ?? null)->toBe('failed')
        ->and(G360::$queue)->toBe([]);
});

it('marks a run failed when its lease lapses as its start is announced on the send path', function (): void {
    Event::listen(RunStarted::class, function (RunStarted $started): void {
        DB::table('harness_run_leases')->update(['lease_until' => 1]);

        throw SessionLockLost::afterRejectedWrite($started->sessionKey);
    });

    expect(fn () => g391Worker()->send('go'))->toThrow(SessionLockLost::class);
    expect(g391Web()->run()['status'])->toBe('running')
        ->and(runRecordOf(g391Web()->key())[g391Web()->run()['id']]['ended'] ?? null)->toBe('failed')
        ->and(g391Names($this->events))->not->toContain('RunFailed');
});

it('keeps the failure a start listener threw as the cause of the lease loss that refused the run’s end', function (): void {
    Event::listen(RunStarted::class, function (): void {
        DB::table('harness_run_leases')->update(['lease_until' => 1]);

        throw new RuntimeException('listener down');
    });

    $caught = null;
    try {
        iterator_to_array(g391Worker()->stream('go'), false);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($caught)->toBeInstanceOf(SessionLockLost::class)
        ->and(causeChain($caught?->getPrevious()))->toBe('RuntimeException: listener down')
        ->and(g391Web()->run()['status'])->toBe('running')
        ->and(g391Names($this->events))->not->toContain('RunFailed');
});

it('keeps the cancel that stopped a run before its first step as the cause of the lease loss that refused its end', function (): void {
    $context = RunContext::root('host-cancel', new RunBudget(5));
    Event::listen(RunStarted::class, function () use ($context): void {
        DB::table('harness_run_leases')->update(['lease_until' => 1]);
        $context->ledger->cancel();
    });

    $caught = null;
    try {
        iterator_to_array(g391Worker()->stream('go', context: $context), false);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($caught)->toBeInstanceOf(SessionLockLost::class)
        ->and($caught?->getPrevious())->toBeInstanceOf(RunNotPermitted::class)
        ->and($caught?->getPrevious()?->getPrevious())->toBeNull()
        ->and(g391Web()->run()['status'])->toBe('running')
        ->and(g391Names($this->events))->not->toContain('RunCancelled')
        ->and(G360::$queue)->toBe([]);
});

it('keeps a plan’s refusal of a begun run as the cause of the lease loss that refused its end', function (): void {
    config()->set('prism-harness.agent.modes.chat.plans', true);
    config()->set('prism-harness.plans.enabled', true);
    config()->set('prism-harness.plans.budget', ['mode' => 'shared', 'max_steps' => 3]);
    G360::calls([['plan_draft', ['goal' => 'Plan the trip', 'steps' => G360::steps(2)]]]);
    $pending = G360::session()->send('Plan the trip')->pendingApprovals()[0];
    G360::text('Plan approved.');
    G360::session()->approve($pending->approvalId);
    // The run lease lapses as the run begins: once its run is indexed.
    $lapsed = false;
    DB::listen(function ($query) use (&$lapsed): void {
        if (! $lapsed && in_array(RunIndex::KEY, $query->bindings, true) && ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            $lapsed = true;
            DB::table('harness_run_leases')->update(['lease_until' => 1]);
        }
    });

    $caught = null;
    try {
        G360::session()->plan()->advance(RunContext::root('host', new RunBudget(100)));
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($lapsed)->toBeTrue()
        ->and($caught)->toBeInstanceOf(SessionLockLost::class)
        ->and($caught?->getPrevious())->toBeInstanceOf(PlanRefused::class)
        ->and($caught?->getPrevious()?->getPrevious())->toBeNull()
        ->and(g391Web()->run()['status'])->toBe('running')
        ->and(runRecordOf(g391Web()->key())[g391Web()->run()['id']]['ended'] ?? null)->toBe('failed');
});

it('ends a dead run whose cancel was requested as cancelled, never as failed', function (): void {
    $runId = g391Crashed();
    expect(g391Web()->cancel($runId))->toBe(CancelOutcome::Ok);
    $this->events = [];

    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['reaped:host_expired']);
    $run = g391Web()->run();
    expect($run['status'])->toBe('cancelled')
        ->and($run['failure'])->toBe('cancelled')
        ->and($run['ended_as'])->toBe('reaped')
        ->and(g391Names($this->events))->toBe(['RunCancelled']);
});

it('lists without acting on a dry run, and writes its heartbeat only when it acts', function (): void {
    g391Crashed();
    $reaper = g391Reaper(G391_LATE, g391Registry('expired'));

    expect(g391Verdicts($reaper->sweep(dryRun: true)))->toBe(['reapable:host_expired'])
        ->and(g391Web()->run()['status'])->toBe('running')
        ->and($this->events)->toBe([])
        ->and($reaper->heartbeat())->toBeNull();

    $reaper->sweep();
    expect($reaper->heartbeat())->toBe(['at' => G391_LATE]);
});

it('reaps a named agent’s run through the same fence and the same rules', function (): void {
    $session = app(PrismHarness::class)->forAgent('scout')->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
    $session->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $session->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    g391ExpireLease($session->key());

    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('live'))->sweep()))->toBe(['suspect:host_live'])
        ->and(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe(['reaped:host_expired']);
    $run = app(PrismHarness::class)->forAgent('scout')->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat')->run();
    expect([$run['status'], $run['failure']])->toBe(['failed', 'reaped'])
        ->and(g391Names($this->events))->toBe(['RunSuspect', 'RunReaped'])
        ->and($this->events[1]->harnessAgent)->toBe('scout');
});

it('reaps a run on a session built over its own stores, with a reaper over those stores, and the default reaper never drops it', function (): void {
    Schema::create('g391_other_state', function ($table): void {
        $table->string('key')->primary();
        $table->json('payload');
        $table->timestamp('expires_at')->nullable()->index();
        $table->timestamps();
    });
    $store = static fn (): DatabaseSessionStore => new DatabaseSessionStore(DB::connection(), 'g391_other_state');
    $session = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $store(), $store(), runtime: app(AgentRuntime::class));
    $session->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    $session->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);
    DB::table('g391_other_state')->where('key', 'lock:'.$session->key())->update(['expires_at' => '2000-01-01 00:00:00']);

    // The installation's default reaper does not hold this run's state: it neither ends nor forgets it.
    expect(g391Verdicts(g391Reaper(G391_LATE, g391Registry('expired'))->sweep()))->toBe([]);
    $theirs = new RunReaper($store(), $store(), new G391Clock(G391_LATE), g391Probe([]), g391Registry('expired'), 'inst-a', 'host-b', 30, 86400);
    expect(g391Verdicts($theirs->sweep()))->toBe(['reaped:host_expired'])
        ->and((new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $store(), $store()))->run()['status'])->toBe('failed');
});

it('never overflows the run index silently: a sweep announces once how many runs were dropped unreaped', function (): void {
    $durable = app(SessionStoreManager::class)->durable();
    $full = [];
    for ($i = 0; $i < RunIndex::MAX; $i++) {
        $full['filler:'.$i] = ['run' => 'run_filler_'.$i, 'thread' => null, 'agent' => null];
    }
    $durable->put(RunIndex::KEY, $full);
    // One more run crosses the cap: the oldest entry is dropped, and counted.
    $runId = g391Crashed();
    $this->events = [];

    $reaper = g391Reaper(G391_LATE, g391Registry('expired'));
    $decisions = $reaper->sweep(dryRun: true);
    expect($this->events)->toBe([]);

    $decisions = $reaper->sweep();
    $overflow = array_values(array_filter($this->events, fn (object $event): bool => $event instanceof RunIndexOverflowed));
    expect(count($overflow))->toBe(1)
        ->and($overflow[0]->toArray())->toBe(['session_key' => RunIndex::KEY, 'dropped' => 1, 'max' => RunIndex::MAX])
        ->and($overflow[0]->dropped)->toBe(1)
        ->and($overflow[0]->max)->toBe(RunIndex::MAX)
        // The newest run is the one kept, and it is still reaped.
        ->and(in_array('reaped:host_expired', g391Verdicts($decisions), true))->toBeTrue()
        ->and(g391Web()->run()['id'])->toBe($runId)
        ->and(g391Web()->run()['status'])->toBe('failed');

    // Announced once: the next sweep has nothing new to say.
    $this->events = [];
    $reaper->sweep();
    expect(array_filter($this->events, fn (object $event): bool => $event instanceof RunIndexOverflowed))->toBe([]);
});

it('logs a run it could not index under one stable key, at warning, with no error text', function (): void {
    Log::spy();
    $failing = new class(DB::connection()) extends DatabaseSessionStore
    {
        public function withLock(string $key, Closure $callback, int $ttlSeconds = 10, int $waitSeconds = 5): mixed
        {
            if ($key === RunIndex::KEY) {
                throw new RuntimeException('secret-looking detail sk-live-123');
            }

            return parent::withLock($key, $callback, $ttlSeconds, $waitSeconds);
        }
    };
    $session = new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', new DatabaseSessionStore(DB::connection()), $failing, runtime: app(AgentRuntime::class));
    $session->holdFencedLock(300, 0);
    $runId = 'run_'.bin2hex(random_bytes(12));
    // The run still begins: the index is a candidate list, never the run's state.
    $session->beginRun($runId, 'chat', 'openai', 'gpt-4o', leaseSeconds: 300);

    expect($session->run()['status'])->toBe('running');
    Log::shouldHaveReceived('warning')->once()
        ->with('prism-harness.run_index_write_failed', ['session_key' => $session->key(), 'run_id' => $runId, 'error' => RuntimeException::class]);
});

it('reads a host as expired only once the store has let its heartbeat lapse', function (): void {
    $store = app(SessionStoreManager::class)->durable();
    $registry = new StoreWorkerRegistry($store, 90);
    $owner = new RunOwner('inst-a', 'host-a', 4242, null, null, str_repeat('a', 32), G391_T0);

    expect($registry->verdict($owner))->toBe('unknown');
    $registry->beat('inst-a', 'host-a');
    expect($registry->verdict($owner))->toBe('live')
        // Another installation's beat for the same host name is not this one's.
        ->and($registry->verdict(new RunOwner('inst-b', 'host-a', 4242, null, null, str_repeat('a', 32), G391_T0)))->toBe('unknown');
    DB::table('harness_session_state')->where('key', StoreWorkerRegistry::key('inst-a', 'host-a').':live')
        ->update(['expires_at' => '2000-01-01 00:00:00']);
    expect($registry->verdict($owner))->toBe('expired');
});

it('runs from the console: refuses with no installation id, beats, and reaps', function (): void {
    g391Crashed();
    app()->instance(Clock::class, new G391Clock(G391_LATE));
    app()->instance(WorkerRegistry::class, g391Registry('expired'));

    $this->artisan('harness:runs:reap', ['--dry-run' => true])->assertSuccessful();
    expect(g391Web()->run()['status'])->toBe('running');
    $this->artisan('harness:runs:reap')->assertSuccessful();
    expect(g391Web()->run()['status'])->toBe('failed');

    app()->forgetInstance(WorkerRegistry::class);
    $this->artisan('harness:workers:beat')->assertSuccessful();
    expect(app(WorkerRegistry::class)->verdict(new RunOwner('inst-a', ProcessIdentity::hostName(), 1, null, null, str_repeat('a', 32), 0)))->toBe('live');

    config()->set('prism-harness.runs.installation_id', null);
    app()->forgetInstance(RunOwners::class);
    app()->forgetInstance(RunReaper::class);
    $this->artisan('harness:runs:reap')->assertFailed();
    $this->artisan('harness:workers:beat')->assertFailed();
});

it('decides the shared corpus rows exactly', function (array $row, array $expected): void {
    $owner = ['installation_id' => 'inst-a', 'host' => 'host-a', 'pid' => 4242, 'process_started_at' => null,
        'worker_id' => null, 'lease_id' => str_repeat('ab', 16), 'lease_until' => 1_800_000_300];
    $run = ['id' => 'run_'.str_repeat('0', 24), 'status' => $row['status'] ?? 'running', 'owner' => [...$owner, ...($row['owner'] ?? [])]];
    $probe = new class($row['probe'] ?? 'unknown') implements RunProbe
    {
        public function __construct(private string $answer) {}

        public function status(RunOwner $owner): string
        {
            return $this->answer;
        }
    };

    expect(RunReaper::decide($run, $row['indexed'] ?? $run['id'], array_key_exists('installation', $row) ? $row['installation'] : 'inst-a',
        $row['host'] ?? 'host-b', $row['now'] ?? 1_800_000_331, 30, $row['parked'] ?? false, $probe,
        g391Registry($row['registry'] ?? 'unknown')))->toBe($expected);
})->with([
    'R1' => [['registry' => 'expired'], ['dead', 'host_expired']],
    'R2' => [['registry' => 'gone'], ['dead', 'worker_gone']],
    'R3' => [['registry' => 'live'], ['suspect', 'host_live']],
    'R4' => [['registry' => 'unknown'], ['suspect', 'host_unknown']],
    'R5' => [['host' => 'host-a', 'probe' => 'gone'], ['dead', 'process_gone']],
    'R6' => [['host' => 'host-a', 'probe' => 'alive'], ['suspect', 'process_alive']],
    'R7' => [['host' => 'host-a', 'probe' => 'unknown'], ['suspect', 'process_unknown']],
    'R8' => [['now' => 1_800_000_330, 'registry' => 'expired'], ['live', null]],
    'R9' => [['now' => 1_799_996_400, 'registry' => 'expired'], ['live', null]],
    'R10' => [['owner' => ['installation_id' => 'inst-other'], 'registry' => 'expired'], ['not_ours', null]],
    'R11' => [['installation' => null, 'registry' => 'expired'], ['not_ours', null]],
    'R12' => [['owner' => ['pid' => '4242'], 'registry' => 'expired'], ['not_ours', null]],
    'R13' => [['parked' => true, 'registry' => 'expired'], ['parked', null]],
    'R14' => [['status' => 'completed', 'registry' => 'expired'], ['gone', null]],
    'R15' => [['indexed' => 'run_'.str_repeat('1', 24), 'registry' => 'expired'], ['gone', null]],
]);

it('keeps a run that renews its lease live to the reaper, past the lease it began with', function (): void {
    config()->set('prism-harness.agent.lock_ttl', 60);
    Carbon::setTestNow(Carbon::createFromTimestamp(G391_T0));
    $worker = $this->workerClock;
    $verdicts = [];
    // Each search takes 50 seconds: under lock_ttl alone, 100 in all, past
    // the first lease (60) and its skew margin (30).
    $this->during['search'] = function () use ($worker, &$verdicts): void {
        $worker->at += 50;
        Carbon::setTestNow(Carbon::now()->addSeconds(50));
        $verdicts[] = g391Verdicts(g391Reaper($worker->at, g391Registry('expired'))->sweep());
    };
    G360::calls([['search', ['query' => 'one']]]);
    G360::calls([['search', ['query' => 'two']]]);
    G360::text('Done.');

    try {
        g391Worker()->send('Go');
    } finally {
        Carbon::setTestNow();
    }

    expect($verdicts)->toBe([['live'], ['live']])
        ->and($this->ran['search'])->toBe(2)
        ->and(g391Web()->run()['status'])->toBe('completed');
});

/**
 * A store whose writes recording a run's end can be made to fail, for the
 * run start tests below. `$mode`: 'recorded' writes everything; 'throws'
 * throws on the failed end and its durable mark; 'unkept' reports both as
 * written and keeps neither; 'slot only' keeps the slot's failed end and
 * not the durable mark. The first completed end write throws in every mode.
 */
final class RunEndStore extends DatabaseSessionStore
{
    public string $mode = 'recorded';

    public bool $completedThrown = false;

    /** @param  array<string, mixed>  $payload */
    private function keepsSlot(array $payload): bool
    {
        $status = is_array($payload['run'] ?? null) ? ($payload['run']['status'] ?? null) : null;
        if ($status === 'completed' && ! $this->completedThrown) {
            $this->completedThrown = true;
            throw new RuntimeException('store unavailable');
        }
        if ($status === 'failed' && $this->mode === 'throws') {
            throw new RuntimeException('store unavailable');
        }

        return ! ($status === 'failed' && $this->mode === 'unkept');
    }

    /** @param  array<string, mixed>  $payload */
    private function keepsRecord(string $key, array $payload): bool
    {
        if (! str_ends_with($key, ':run-trees') || $this->mode === 'recorded') {
            return true;
        }
        foreach (is_array($payload['runs'] ?? null) ? $payload['runs'] : [] as $entry) {
            if (is_array($entry) && ($entry['ended'] ?? null) === 'failed') {
                if ($this->mode === 'throws') {
                    throw new RuntimeException('store unavailable');
                }

                return false;
            }
        }

        return true;
    }

    #[Override]
    public function put(string $key, array $payload, ?int $ttlSeconds = null): void
    {
        if (str_ends_with($key, ':ephemeral') ? $this->keepsSlot($payload) : $this->keepsRecord($key, $payload)) {
            parent::put($key, $payload, $ttlSeconds);
        }
    }

    #[Override]
    public function putIfOwned(string $sessionKey, string $token, array $payload, ?int $ttlSeconds = null): bool
    {
        if (! $this->keepsSlot($payload)) {
            return true;
        }

        return parent::putIfOwned($sessionKey, $token, $payload, $ttlSeconds);
    }
}

/** A session of Ada's on `$store` for both halves, as another process sees it. */
function runEndSession(DatabaseSessionStore $store): Session
{
    return new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat', $store, $store,
        runtime: app(AgentRuntime::class));
}

/**
 * A run parked on one gated call (weather) that then failed, on a store in
 * `$mode`. Returns [the store, the parked run id, the pending approval id].
 *
 * @return array{0: RunEndStore, 1: string, 2: string}
 */
function parkedRunThatFailed(string $mode): array
{
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $store = new RunEndStore(DB::connection());
    $store->mode = $mode;
    try {
        runEndSession($store)->send('go');
    } catch (RuntimeException|LogicException) {
        // The run ended failed, or its end could not be confirmed.
    }
    $runId = g391Web()->run()['id'];
    $pending = g391Web()->thread()->pendingApprovalIds();

    return [$store, $runId, $pending[0]];
}

/**
 * A fence that runs `$hook` once, just before the transaction of the next
 * fenced write of a run record.
 */
final class RunRecordBarrierFence extends DurableFence
{
    public ?Closure $hook = null;

    #[Override]
    protected function beforeTransaction(array $lease, string $storeKey): void
    {
        if ($this->hook !== null && str_ends_with($storeKey, ':run-trees')) {
            $hook = $this->hook;
            $this->hook = null;
            $hook();
        }
    }
}

/**
 * A store that runs `$hook` once, when armed, before its next owned write of
 * the session state, or just after it when `$afterWrite`.
 */
final class SlotWriteBarrierStore extends DatabaseSessionStore
{
    public bool $armed = false;

    public bool $afterWrite = false;

    public ?Closure $hook = null;

    #[Override]
    public function mergeIfOwned(string $sessionKey, string $token, Closure $change, ?int $ttlSeconds = null): ?array
    {
        $hook = $this->armed ? $this->hook : null;
        if ($hook !== null) {
            $this->armed = false;
            $this->hook = null;
        }
        if ($hook !== null && ! $this->afterWrite) {
            $hook();
        }
        $state = parent::mergeIfOwned($sessionKey, $token, $change, $ttlSeconds);
        if ($hook !== null && $this->afterWrite) {
            $hook();
        }

        return $state;
    }
}

/**
 * Ada's session, deciding through a store that runs `$between` between the
 * run start's read of the slot and its write of it, or, `$afterWrite`,
 * between its write of the slot and the decision's: armed when the start
 * writes its run record, run at its next owned write of the state.
 */
function sessionWithSlotBarrier(Closure $between, bool $afterWrite = false): Session
{
    $ephemeral = new SlotWriteBarrierStore(DB::connection());
    $ephemeral->hook = $between;
    $ephemeral->afterWrite = $afterWrite;
    $fence = new RunRecordBarrierFence;
    $fence->hook = function () use ($ephemeral): void {
        $ephemeral->armed = true;
    };
    app()->instance(DurableFence::class, $fence);

    return new Session(Participant::query()->firstOrCreate(['name' => 'Ada']), 'chat',
        $ephemeral, new DatabaseSessionStore(DB::connection()), runtime: app(AgentRuntime::class));
}

/** A store, holding no session lock, that keeps a run's failed end in the slot and not its durable mark. */
function slotOnlyStore(): RunEndStore
{
    $store = new RunEndStore(DB::connection());
    $store->mode = 'slot only';
    $store->completedThrown = true;

    return $store;
}

/** The approvals decided in the thread. */
function decidedApprovals(): array
{
    return g391Web()->thread()->approvalDecisions();
}

dataset('run end writes', [
    'recorded' => ['recorded'],
    'end not stored' => ['throws'],
    'end reported but not kept' => ['unkept'],
    'end in slot only' => ['slot only'],
]);

it('answers a failed run\'s parked call not run, whichever session decides it', function (string $mode): void {
    [, $runId, $approvalId] = parkedRunThatFailed($mode);

    G360::text('Later turn.');
    g391Worker()->decide([new ToolApprovalResponse($approvalId, true)]);

    expect($this->ran['weather'])->toBe(0)
        ->and(runRecordOf(g391Web()->key())[$runId]['ended'] ?? null)->toBe('failed')
        ->and(toolResultsInThread())->toBe([['weather', AgentRuntime::FAILED_RUN_APPROVAL]]);
})->with('run end writes');

it('a run start refuses to replace a run that has not ended', function (string $mode): void {
    [$store, $runId, $approvalId] = parkedRunThatFailed($mode);
    $before = g391Web()->run();

    G360::text('Later turn.');
    $refused = null;
    try {
        runEndSession($store)->decide([new ToolApprovalResponse($approvalId, true)]);
    } catch (RunNotPermitted $caught) {
        $refused = $caught;
    }

    if ($mode === 'recorded') {
        expect($refused)->toBeNull()
            ->and($this->ran['weather'])->toBe(0)
            ->and(toolResultsInThread())->toBe([['weather', AgentRuntime::FAILED_RUN_APPROVAL]]);

        return;
    }
    // Refused before anything is recorded or any provider is called.
    expect($this->ran['weather'])->toBe(0)
        ->and($refused?->code())->toBe('prior_run_unconfirmed')
        ->and($refused?->getMessage())->toBe(RunNotPermitted::PRIOR_RUN_UNCONFIRMED)
        ->and(g391Web()->run())->toBe($before)
        ->and(g391Web()->approvalStatus($approvalId))->toBe('pending')
        ->and(decidedApprovals())->toBe([])
        ->and(toolResultsInThread())->toBe([]);

    // A new message is refused the same way.
    expect(fn () => runEndSession($store)->send('again'))->toThrow(RunNotPermitted::class, RunNotPermitted::PRIOR_RUN_UNCONFIRMED);
    expect($this->ran['weather'])->toBe(0)
        ->and(g391Web()->run()['id'])->toBe($runId);
})->with('run end writes');

it('runs the approved call of a parked run whose end is recorded exactly once', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $approvalId = g391Worker()->send('go')->pendingApprovals()[0]->approvalId;
    expect(g391Web()->run()['status'])->toBe('completed');

    G360::text('Sunny it is.');
    g391Worker()->decide([new ToolApprovalResponse($approvalId, true)]);

    expect($this->ran['weather'])->toBe(1)
        ->and(g391Web()->approvalStatus($approvalId))->toBe('approved')
        ->and(toolResultsInThread())->toBe([['weather', 'Sunny']]);
});

it('a run start refuses to replace a slot that no longer holds the run it read, and records no decision', function (string $writer): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $approvalId = g391Worker()->send('go')->pendingApprovals()[0]->approvalId;
    $runId = g391Web()->run()['id'];
    // A writer holding no session lock ends a run failed meanwhile.
    $between = match ($writer) {
        'host failRun' => function () use ($runId): void {
            runEndSession(slotOnlyStore())->failRun($runId, 'stopped');
        },
        'turn beside the run' => function (): void {
            $beside = runEndSession(slotOnlyStore());
            $beside->beginRun('run_beside', 'chat', 'openai', 'gpt-4o');
            $beside->failRun('run_beside', 'stopped');
        },
    };
    $changed = g391Web()->run();

    G360::text('Never asked for.');
    $refused = null;
    try {
        sessionWithSlotBarrier($between)->decide([new ToolApprovalResponse($approvalId, true)]);
    } catch (RunNotPermitted $caught) {
        $refused = $caught;
    }
    app()->forgetInstance(DurableFence::class);

    $slot = g391Web()->run();
    expect($this->ran['weather'])->toBe(0)
        ->and($refused?->code())->toBe('prior_run_unconfirmed')
        ->and($slot['id'])->toBe($writer === 'host failRun' ? $runId : 'run_beside')
        ->and($slot['status'])->toBe('failed')
        ->and($slot)->not->toBe($changed)
        ->and(g391Web()->approvalStatus($approvalId))->toBe('pending')
        ->and(decidedApprovals())->toBe([])
        ->and(toolResultsInThread())->toBe([]);

    // Nothing was decided, so the next turn has no approval to run.
    G360::text('Later turn.');
    g391Worker()->send('');

    expect($this->ran['weather'])->toBe(0)
        ->and(decidedApprovals())->toBe([]);
})->with(['host failRun', 'turn beside the run']);

it('records no decision when the slot a run start wrote is replaced before the decision is written', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $approvalId = g391Worker()->send('go')->pendingApprovals()[0]->approvalId;

    G360::text('Never asked for.');
    expect(fn () => sessionWithSlotBarrier(function (): void {
        $beside = runEndSession(slotOnlyStore());
        $beside->beginRun('run_beside', 'chat', 'openai', 'gpt-4o');
        $beside->failRun('run_beside', 'stopped');
    }, afterWrite: true)->decide([new ToolApprovalResponse($approvalId, true)]))
        ->toThrow(RunNotPermitted::class, RunNotPermitted::PRIOR_RUN_UNCONFIRMED);
    app()->forgetInstance(DurableFence::class);

    // The slot is left as the other writer left it.
    expect($this->ran['weather'])->toBe(0)
        ->and(g391Web()->run()['id'])->toBe('run_beside')
        ->and(g391Web()->approvalStatus($approvalId))->toBe('pending')
        ->and(decidedApprovals())->toBe([])
        ->and(toolResultsInThread())->toBe([]);
});

it('puts the slot back when the decision a run start resumes cannot be written', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $approvalId = g391Worker()->send('go')->pendingApprovals()[0]->approvalId;
    $before = g391Web()->run();

    G360::text('Never asked for.');
    $session = null;
    $session = sessionWithSlotBarrier(function () use (&$session): void {
        $lease = $session->runLease();
        RunLeases::release($lease['key'], $lease['token']);
    }, afterWrite: true);
    expect(fn () => $session->decide([new ToolApprovalResponse($approvalId, true)]))->toThrow(SessionLockLost::class);
    app()->forgetInstance(DurableFence::class);

    expect($this->ran['weather'])->toBe(0)
        ->and(g391Web()->run())->toBe($before)
        ->and(g391Web()->approvalStatus($approvalId))->toBe('pending')
        ->and(decidedApprovals())->toBe([]);

    // The person's decision can be sent again, and runs the call once.
    G360::text('Sunny it is.');
    g391Worker()->decide([new ToolApprovalResponse($approvalId, true)]);

    expect($this->ran['weather'])->toBe(1)
        ->and(g391Web()->approvalStatus($approvalId))->toBe('approved');
});

it('refuses a decision while another holder has the session: nothing is recorded and nothing runs', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $approvalId = g391Worker()->send('go')->pendingApprovals()[0]->approvalId;
    $release = g391Web()->holdFencedLock(300, 0);

    try {
        expect(fn () => g391Worker()->decide([new ToolApprovalResponse($approvalId, true)]))->toThrow(SessionLocked::class);
    } finally {
        $release();
    }
    expect($this->ran['weather'])->toBe(0)
        ->and(g391Web()->approvalStatus($approvalId))->toBe('pending')
        ->and(decidedApprovals())->toBe([]);
});

it('reports a failed end as written only once the slot is read back holding it', function (): void {
    $store = new RunEndStore(DB::connection());
    $store->mode = 'unkept';
    $store->completedThrown = true;
    $session = runEndSession($store);
    $session->beginRun('run_unkept', 'chat', 'openai', 'gpt-4o');

    expect(fn () => $session->failRun('run_unkept', 'stopped'))->toThrow(LogicException::class);
    expect(g391Web()->run()['status'])->toBe('running');

    // Held to what it read back, and no further: a writer holding no
    // session lock confirms the slot as read, and its durable mark, written
    // first, outlasts a later replace of the slot.
    $healthy = runEndSession(new DatabaseSessionStore(DB::connection()));
    $healthy->beginRun('run_ends', 'chat', 'openai', 'gpt-4o');
    $healthy->failRun('run_ends', 'stopped');
    expect(g391Web()->run()['status'])->toBe('failed');
    $healthy->beginRun('run_next', 'chat', 'openai', 'gpt-4o');
    expect(g391Web()->run()['id'])->toBe('run_next')
        ->and(runRecordOf(g391Web()->key())['run_ends']['ended'] ?? null)->toBe('failed');
});

it('records no decision on a streamed decision when the run start finds the slot it read replaced, or the slot it wrote', function (bool $afterWrite): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $approvalId = g391Worker()->send('go')->pendingApprovals()[0]->approvalId;

    G360::text('Never asked for.');
    // A writer holding no session lock begins and fails a run meanwhile.
    $session = sessionWithSlotBarrier(function (): void {
        $beside = runEndSession(slotOnlyStore());
        $beside->beginRun('run_beside', 'chat', 'openai', 'gpt-4o');
        $beside->failRun('run_beside', 'stopped');
    }, afterWrite: $afterWrite);
    $steps = [];
    $refused = null;
    try {
        foreach ($session->streamDecision([new ToolApprovalResponse($approvalId, true)]) as $step) {
            $steps[] = $step->type;
        }
    } catch (RunNotPermitted $caught) {
        $refused = $caught;
    }
    app()->forgetInstance(DurableFence::class);

    // Refused, and the stream announced no decision it did not record.
    expect($refused?->code())->toBe('prior_run_unconfirmed')
        ->and($steps)->not->toContain('decision_recorded')
        ->and($this->ran['weather'])->toBe(0)
        ->and(g391Web()->run()['id'])->toBe('run_beside')
        ->and(g391Web()->approvalStatus($approvalId))->toBe('pending')
        ->and(decidedApprovals())->toBe([])
        ->and(toolResultsInThread())->toBe([]);

    // Nothing was decided, so the next turn has no approval to run.
    G360::text('Later turn.');
    g391Worker()->send('');

    expect($this->ran['weather'])->toBe(0)
        ->and(decidedApprovals())->toBe([]);
})->with(['slot replaced before the start writes it' => [false], 'slot replaced after the start writes it' => [true]]);

it('keeps the failure a run ended with as the cause when its failed end cannot be read back', function (): void {
    config()->set('prism-harness.agent.modes.chat.tools', ['search', 'weather', 'boom']);
    app(ToolRegistry::class)->register((new Tool)->as('boom')->for('Boom.')->withStringParameter('q', 'Q')
        ->using(fn (string $q): string => throw new DomainException('the tool broke'))->withoutErrorHandling());
    G360::calls([['boom', ['q' => 'x']]]);
    $store = new RunEndStore(DB::connection());
    $store->mode = 'unkept';

    $caught = null;
    try {
        runEndSession($store)->send('go');
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->toBeInstanceOf(LogicException::class)
        ->and($caught?->getPrevious())->toBeInstanceOf(DomainException::class)
        ->and($caught?->getPrevious()?->getMessage())->toBe('the tool broke');
});

it('keeps no durable record of a run whose start was put back because its decision could not be written', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $approvalId = g391Worker()->send('go')->pendingApprovals()[0]->approvalId;
    $record = runRecordOf(g391Web()->key());

    G360::text('Never asked for.');
    $session = null;
    $session = sessionWithSlotBarrier(function () use (&$session): void {
        $lease = $session->runLease();
        RunLeases::release($lease['key'], $lease['token']);
    }, afterWrite: true);
    expect(fn () => $session->decide([new ToolApprovalResponse($approvalId, true)]))->toThrow(SessionLockLost::class);
    app()->forgetInstance(DurableFence::class);

    // The run that never started is in no record: the record is as it was.
    expect(array_keys(runRecordOf(g391Web()->key())))->toBe(array_keys($record))
        ->and(runRecordOf(g391Web()->key()))->toBe($record);
});

it('never puts back the slot of a run whose decision was written when announcing it throws: that run ends failed, and the decision stands', function (): void {
    config()->set('prism-harness.agent.modes.chat.requires_approval', ['weather']);
    G360::calls([['weather', ['city' => 'Detroit']]]);
    $approvalId = g391Worker()->send('go')->pendingApprovals()[0]->approvalId;
    $before = g391Web()->run();
    Event::listen(Prism\Harness\Events\ToolApproved::class, function (): void {
        throw new DomainException('a listener broke');
    });

    G360::text('Never asked for.');
    expect(fn () => g391Worker()->decide([new ToolApprovalResponse($approvalId, true)]))
        ->toThrow(DomainException::class, 'a listener broke');
    Event::forget(Prism\Harness\Events\ToolApproved::class);

    // The decision is durable, so the slot is not put back: the run that
    // wrote it ends failed, having run nothing.
    $slot = g391Web()->run();
    expect($this->ran['weather'])->toBe(0)
        ->and(decidedApprovals())->toBe([$approvalId => true])
        ->and($slot['id'])->not->toBe($before['id'])
        ->and($slot['status'])->toBe('failed');

    // The person's decision stands, and a later turn acts on it once.
    G360::text('Sunny it is.');
    g391Worker()->send('');

    expect($this->ran['weather'])->toBe(1)
        ->and(decidedApprovals())->toBe([$approvalId => true]);
});
