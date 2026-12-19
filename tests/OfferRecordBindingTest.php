<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Events\ToolApproved;
use Prism\Harness\Events\ToolDenied;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

/*
|--------------------------------------------------------------------------
| The offer record a step was parked with is bound to the parking run
|--------------------------------------------------------------------------
|
| A step the runtime parks stores which of its calls no source supplied
| (harness_unsupplied) and the tools its run offered (harness_tool_names).
| The parking run's durable record keeps a digest of both beside the park
| mark. A resume whose step row no longer matches that digest, or a step
| with no offer the harness recorded at all, refuses to run anything
| (offer_probe_required). The resuming runtime's own offer never decides.
|
| Setup: mode `top` lists alpha and later, both approval-gated. Only alpha is
| registered when the model asks for both, so the park records `later` as
| unsupplied and asks a person about alpha only. `later` is registered
| before the resume.
|
*/

/** @param list<string> $names */
function offerBindCalls(array $names): array
{
    $response = json_decode((string) file_get_contents(__DIR__.'/Fixtures/openai/tool-calls.json'), true, flags: JSON_THROW_ON_ERROR);
    $response['output'] = array_map(fn (string $name): array => [
        'type' => 'function_call', 'id' => 'fc_'.$name, 'call_id' => 'call_'.$name, 'name' => $name, 'arguments' => '{}', 'status' => 'completed',
    ], $names);

    return $response;
}

/** The paused step's stored row. */
function offerBindRow(Session $session): ThreadMessage
{
    foreach ($session->thread()->storedMessages()->get()->sortByDesc('position') as $row) {
        if (is_array($row->payload) && ($row->payload['tool_approval_requests'] ?? []) !== []) {
            return $row;
        }
    }
    throw new LogicException('No parked step row.');
}

/** The paused step's payload, run id and harness flag. */
function offerBindStep(Session $session): array
{
    $row = offerBindRow($session);

    return ['payload' => $row->payload, 'run_id' => $row->run_id, 'harness' => (bool) $row->harness_written];
}

/** Edit the paused step row's payload in place. */
function offerBindEdit(Closure $edit, Session $session): void
{
    $row = offerBindRow($session);
    DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($edit($row->payload))]);
}

/** The last result each tool's call reads. */
function offerBindResults(Session $session): array
{
    $results = [];
    foreach ($session->thread()->messages() as $message) {
        if ($message instanceof ToolResultMessage) {
            foreach ($message->toolResults as $result) {
                $results[$result->toolName] = $result->result;
            }
        }
    }

    return $results;
}

function offerBindSession(): Session
{
    return app(PrismHarness::class)->for(Participant::firstOrCreate(['name' => 'Ada']))->session('top')->usingMode('top');
}

/** Park on [alpha, later], `later` unsupplied; then register `later`. With `$both`, `later` is registered first, so the park asks a person about both. */
function offerBindPark(bool $both = false): void
{
    config()->set('prism.providers.openai.api_key', 'synthetic-offline');
    config()->set('prism-harness.agent.provider', 'openai');
    config()->set('prism-harness.agent.model', 'gpt-4o');
    config()->set('prism-harness.agent.modes.top', ['tools' => ['alpha', 'later'], 'requires_approval' => ['alpha', 'later'], 'max_steps' => 30]);
    $GLOBALS['offerBind'] = ['requests' => 0, 'ran' => []];
    app(ToolRegistry::class)->register((new Tool)->as('alpha')->for('An inert probe.')->using(function (): string {
        $GLOBALS['offerBind']['ran'][] = 'alpha';

        return 'ran:alpha';
    }));
    $later = static fn () => app(ToolRegistry::class)->register((new Tool)->as('later')->for('An inert probe.')->using(function (): string {
        $GLOBALS['offerBind']['ran'][] = 'later';

        return 'ran:later';
    }));
    if ($both) {
        $later();
    }
    Http::fake(function () {
        $n = ++$GLOBALS['offerBind']['requests'];

        return Http::response($n === 1 ? offerBindCalls(['alpha', 'later']) : (string) file_get_contents(__DIR__.'/Fixtures/openai/text-reply.json'));
    });
    offerBindSession()->send('go');
    expect(offerBindSession()->thread()->pendingApprovalIds())->toHaveCount($both ? 2 : 1);
    if (! $both) {
        $later();
    }
}

/** Approve the pending request and resume; what it threw, if anything. */
function offerBindResume(): ?Throwable
{
    $id = offerBindSession()->thread()->pendingApprovalIds()[0];
    try {
        offerBindSession()->decide([new ToolApprovalResponse($id, true)]);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** The parking run's durable record. */
function offerBindRecord(Session $session, string $runId): array
{
    $row = DB::table('harness_session_state')->where('key', $session->key().':run-trees')->first();

    return $row === null ? [] : (json_decode((string) $row->payload, true)['runs'][$runId] ?? []);
}

it('V0: resumes an untouched park, runs the approved call and never the unsupplied one', function (): void {
    offerBindPark();
    $step = offerBindStep(offerBindSession());
    $record = offerBindRecord(offerBindSession(), (string) $step['run_id']);

    expect($record['park_mark'] ?? null)->toBe($step['payload'][Thread::PARK_MARK])
        ->and($record['park_offer'] ?? null)->toBe(Thread::offerDigest($step['payload']));

    expect(offerBindResume())->toBeNull()
        ->and($GLOBALS['offerBind']['ran'])->toBe(['alpha'])
        ->and($GLOBALS['offerBind']['requests'])->toBe(2)
        ->and(offerBindResults(offerBindSession())['later'] ?? null)->toBeString()->not->toBe('ran:later');
});

/** Edits that change the paused step's offer record after it parked. */
function offerBindChanges(): array
{
    return [
        'V1: unsupplied emptied' => [function (array $p): array {
            $p[Thread::UNSUPPLIED_AT_PARK] = [];

            return $p;
        }],
        'V1: unsupplied emptied, names widened' => [function (array $p): array {
            $p[Thread::UNSUPPLIED_AT_PARK] = [];
            $p['harness_tool_names'] = ['alpha', 'later'];

            return $p;
        }],
        'V2: unsupplied removed' => [function (array $p): array {
            unset($p[Thread::UNSUPPLIED_AT_PARK]);

            return $p;
        }],
        'names widened' => [function (array $p): array {
            $p['harness_tool_names'] = ['alpha', 'later'];

            return $p;
        }],
        'names removed' => [function (array $p): array {
            unset($p['harness_tool_names']);

            return $p;
        }],
    ];
}

it('refuses a resume whose offer record no longer matches the one the run parked with (V1, V2)', function (Closure $edit): void {
    offerBindPark();
    offerBindEdit($edit, offerBindSession());

    $threw = offerBindResume();

    expect($threw)->toBeInstanceOf(RunNotPermitted::class)
        ->and($threw?->code())->toBe('offer_probe_required')
        ->and($threw?->getMessage())->toBe(RunNotPermitted::OFFER_PROBE_REQUIRED)
        ->and($GLOBALS['offerBind']['ran'])->toBe([])
        ->and($GLOBALS['offerBind']['requests'])->toBe(1);
})->with(offerBindChanges());

/** Widen the paused step's recorded offer by one name, whatever it recorded. */
function offerBindWiden(Session $session): void
{
    offerBindEdit(fn (array $p): array => [...$p, 'harness_tool_names' => [...($p['harness_tool_names'] ?? []), 'extra']], $session);
}

/** What a refused decision may not leave behind: stored rows, pending approvals and provider requests. */
function offerBindSnapshot(): array
{
    $thread = offerBindSession()->thread();

    return [$thread->storedMessages()->count(), $thread->pendingApprovalIds(), $GLOBALS['offerBind']['requests']];
}

it('records a denial of a step whose offer changed since it parked, and runs none of its calls', function (Closure $edit): void {
    offerBindPark();
    offerBindEdit($edit, offerBindSession());
    $id = offerBindSession()->thread()->pendingApprovalIds()[0];
    Event::fake([ToolApproved::class, ToolDenied::class]);

    offerBindSession()->deny($id, 'Not now.');

    $results = offerBindResults(offerBindSession());
    expect($GLOBALS['offerBind']['ran'])->toBe([])
        ->and($results['alpha'] ?? null)->toBeString()->not->toBe('ran:alpha')
        ->and($results['later'] ?? null)->toBeString()->not->toBe('ran:later')
        ->and(offerBindSession()->thread()->pendingApprovalIds())->toBe([])
        ->and($GLOBALS['offerBind']['requests'])->toBe(2);
    Event::assertNotDispatched(ToolApproved::class);
    Event::assertDispatched(ToolDenied::class, fn (ToolDenied $event): bool => $event->tool === 'alpha' && $event->decidedBy === 'person' && $event->reason === null);
    // The continuation is offered no tool the changed record added.
    $tools = array_column(json_decode((string) Http::recorded()[1][0]->body(), true)['tools'] ?? [], 'name');
    expect(array_diff($tools, ['alpha']))->toBe([]);

    // The step is closed: a later resume runs nothing.
    offerBindSession()->send('');
    expect($GLOBALS['offerBind']['ran'])->toBe([]);
})->with(offerBindChanges());

it('refuses an approval of a step whose offer changed since it parked, storing nothing and leaving it pending', function (string $how): void {
    offerBindPark(both: $how === 'mixed');
    offerBindWiden(offerBindSession());
    $before = offerBindSnapshot();
    [$alpha] = $before[1];
    $act = match ($how) {
        'approve' => fn () => offerBindSession()->approve($alpha),
        'decide' => fn () => offerBindSession()->decide([new ToolApprovalResponse($alpha, true)]),
        'streamed' => fn () => iterator_to_array(offerBindSession()->streamDecision([new ToolApprovalResponse($alpha, true)]), false),
        'mixed' => fn () => offerBindSession()->decide([new ToolApprovalResponse($alpha, true), new ToolApprovalResponse($before[1][1], false)]),
    };
    Event::fake([ToolApproved::class, ToolDenied::class]);

    expect(fn () => $act())->toThrow(RunNotPermitted::class, RunNotPermitted::OFFER_PROBE_REQUIRED);

    expect(offerBindSnapshot())->toBe($before)
        ->and($GLOBALS['offerBind']['ran'])->toBe([]);
    Event::assertNotDispatched(ToolApproved::class);
    Event::assertNotDispatched(ToolDenied::class);
})->with([
    'approve()' => 'approve',
    'decide()' => 'decide',
    'streamDecision()' => 'streamed',
    'an approval beside a denial' => 'mixed',
]);

it('refuses at resume a step whose offer changed after an approval was recorded, or with nothing decided', function (bool $approved): void {
    offerBindPark();
    $id = offerBindSession()->thread()->pendingApprovalIds()[0];
    if ($approved) {
        // Recorded while the offer was unchanged, with no resume.
        (fn () => $this->recordDecisions([new ToolApprovalResponse($id, true)]))->call(offerBindSession());
    }
    offerBindWiden(offerBindSession());
    $before = offerBindSnapshot();

    expect(fn () => offerBindSession()->send(''))->toThrow(RunNotPermitted::class, RunNotPermitted::OFFER_PROBE_REQUIRED);

    expect(offerBindSnapshot())->toBe($before)
        ->and($GLOBALS['offerBind']['ran'])->toBe([]);
})->with(['an approval recorded before the change' => true, 'nothing decided' => false]);

it('closes the whole step when a denial follows an approval recorded before the offer changed', function (): void {
    offerBindPark(both: true);
    [$alpha, $later] = offerBindSession()->thread()->pendingApprovalIds();
    (fn () => $this->recordDecisions([new ToolApprovalResponse($alpha, true)]))->call(offerBindSession());
    offerBindWiden(offerBindSession());
    Event::fake([ToolApproved::class, ToolDenied::class]);

    offerBindSession()->deny($later);

    expect($GLOBALS['offerBind']['ran'])->toBe([])
        ->and(offerBindResults(offerBindSession()))->toBe(['alpha' => Session::UNVERIFIABLE_OFFER_REASON, 'later' => 'User denied tool execution'])
        ->and(offerBindSession()->thread()->pendingApprovalIds())->toBe([]);
    Event::assertDispatched(ToolDenied::class, fn (ToolDenied $event): bool => $event->tool === 'alpha' && $event->decidedBy === 'policy' && $event->reason === Session::UNVERIFIABLE_OFFER_REASON);
});

it('V3: resumes a step stripped of its mark and offer flags within its own recorded names', function (): void {
    offerBindPark();
    offerBindEdit(function (array $p): array {
        unset($p[Thread::PARK_MARK], $p[Thread::UNSUPPLIED_AT_PARK]);

        return $p;
    }, offerBindSession());

    expect(offerBindResume())->toBeNull()
        ->and($GLOBALS['offerBind']['ran'])->toBe(['alpha']);
});

it('V4: refuses a step with no recorded offer at all, whatever the resuming runtime offers', function (): void {
    offerBindPark();
    offerBindEdit(function (array $p): array {
        unset($p[Thread::PARK_MARK], $p[Thread::UNSUPPLIED_AT_PARK], $p['harness_tool_names']);

        return $p;
    }, offerBindSession());

    $threw = offerBindResume();

    expect($threw)->toBeInstanceOf(RunNotPermitted::class)
        ->and($threw?->code())->toBe('offer_probe_required')
        ->and($GLOBALS['offerBind']['ran'])->toBe([])
        ->and($GLOBALS['offerBind']['requests'])->toBe(1);
});

it('S7: keeps the mark the parking write made, never the one read back from the row', function (): void {
    // Something rewrites the step row's mark inside the parking write.
    ThreadMessage::saved(function (ThreadMessage $row): void {
        if (is_array($row->payload) && array_key_exists(Thread::PARK_MARK, $row->payload)) {
            DB::table('harness_thread_messages')->where('id', $row->id)
                ->update(['payload' => json_encode([...$row->payload, Thread::PARK_MARK => str_repeat('e', 32)])]);
        }
    });
    offerBindPark();
    $step = offerBindStep(offerBindSession());
    expect($step['payload'][Thread::PARK_MARK])->toBe(str_repeat('e', 32))
        ->and(offerBindRecord(offerBindSession(), (string) $step['run_id'])['park_mark'] ?? null)->not->toBe(str_repeat('e', 32));

    offerBindResume();

    expect($GLOBALS['offerBind']['ran'])->toBe([])
        ->and(offerBindResults(offerBindSession())['alpha'] ?? null)->toBe(AgentRuntime::UNACCOUNTED_APPROVAL);
});

it('digests the offer record canonically: key order does not matter, content does', function (): void {
    $a = [Thread::UNSUPPLIED_AT_PARK => [['tool_call_id' => 'c1', 'approval_id' => null]], 'harness_tool_names' => ['alpha']];
    $b = ['harness_tool_names' => ['alpha'], Thread::UNSUPPLIED_AT_PARK => [['approval_id' => null, 'tool_call_id' => 'c1']]];

    expect(Thread::offerDigest($a))->toBe(Thread::offerDigest($b))
        ->and(Thread::offerDigest($a))->toBe(hash('sha256', '[[{"approval_id":null,"tool_call_id":"c1"}],["alpha"]]'))
        ->and(Thread::offerDigest([]))->toBe(hash('sha256', '[null,null]'))
        ->and(Thread::offerDigest([...$a, Thread::UNSUPPLIED_AT_PARK => []]))->not->toBe(Thread::offerDigest($a))
        ->and(Thread::offerDigest([...$a, 'harness_tool_names' => ['alpha', 'later']]))->not->toBe(Thread::offerDigest($a));
});

/*
| No public method writes a park record from values a caller passes: the
| mark and the offer digest come only from the write that parked.
*/

it('D9: never lets a caller rewrite the offer digest of a run it continues', function (): void {
    offerBindPark();
    $step = offerBindStep(offerBindSession());
    $run = (string) $step['run_id'];
    $edited = [...$step['payload'], Thread::UNSUPPLIED_AT_PARK => []];
    offerBindEdit(fn (array $p): array => $edited, offerBindSession());

    $session = offerBindSession();
    $session->beginRun($run, 'top', 'openai', 'gpt-4o');
    // A caller's values reach nothing: the method takes none.
    $session->rememberParkMark($run, $step['payload'][Thread::PARK_MARK], Thread::offerDigest($edited));
    $session->completeRun($run, 'tool-calls');

    $threw = offerBindResume();

    expect($threw)->toBeInstanceOf(RunNotPermitted::class)
        ->and($threw?->code())->toBe('offer_probe_required')
        ->and($GLOBALS['offerBind']['ran'])->toBe([])
        ->and(offerBindRecord(offerBindSession(), $run)['park_offer'] ?? null)->not->toBe(Thread::offerDigest($edited));
});

it('S7: never lets a caller restore a lost park record with the row\'s own mark and digest', function (): void {
    offerBindPark();
    $step = offerBindStep(offerBindSession());
    $run = (string) $step['run_id'];
    $key = offerBindSession()->key().':run-trees';
    $stored = json_decode((string) DB::table('harness_session_state')->where('key', $key)->value('payload'), true);
    unset($stored['runs'][$run]);
    DB::table('harness_session_state')->where('key', $key)->update(['payload' => json_encode($stored)]);

    $session = offerBindSession();
    $session->beginRun($run, 'top', 'openai', 'gpt-4o');
    // A caller's values reach nothing: the method takes none.
    $session->rememberParkMark($run, $step['payload'][Thread::PARK_MARK], Thread::offerDigest($step['payload']));
    $session->completeRun($run, 'tool-calls');

    offerBindResume();

    expect($GLOBALS['offerBind']['ran'])->toBe([])
        ->and(offerBindRecord(offerBindSession(), $run)['park_mark'] ?? null)->toBeNull();
});

it('never lets a host-driven begin of a parked run change its park record, so an edited offer still refuses', function (): void {
    offerBindPark();
    $step = offerBindStep(offerBindSession());
    $run = (string) $step['run_id'];
    $before = offerBindRecord(offerBindSession(), $run);
    offerBindEdit(fn (array $p): array => [...$p, Thread::UNSUPPLIED_AT_PARK => []], offerBindSession());

    // A host begins the parking run again under its own id and ends it.
    $session = offerBindSession();
    $session->beginRun($run, 'top', 'openai', 'gpt-4o');
    $session->completeRun($run, 'tool-calls');
    $after = offerBindRecord(offerBindSession(), $run);

    $threw = offerBindResume();

    expect([$after['park_mark'] ?? null, $after['park_offer'] ?? null])->toBe([$before['park_mark'], $before['park_offer']])
        ->and($threw)->toBeInstanceOf(RunNotPermitted::class)
        ->and($threw?->code())->toBe('offer_probe_required')
        ->and($GLOBALS['offerBind']['ran'])->toBe([]);
});

/*
| A run's write that parks and then fails leaves nothing behind for a later
| write of the same run: the run's record carries only the mark of a park
| that was written, never one rolled back with its write.
*/

/** Record as the runtime records a run's own rows (bound into the class: no host can). */
function offerBindAsRuntime(Session $session, string $runId, Closure $record): mixed
{
    return Closure::bind(static fn (): mixed => AgentRuntime::recordInRun($session, $runId, $record), null, AgentRuntime::class)();
}

/** A step that asks a person about one alpha call. */
function offerBindAsking(string $callId): AssistantMessage
{
    return new AssistantMessage('', [new ToolCall($callId, 'alpha', [])], [], [new ToolApprovalRequest('apr_'.$callId, $callId)]);
}

it('never carries the mark of a park whose write failed into the record of a later write in the same run', function (string $later): void {
    offerBindPark();
    // The first park is resolved, so the run below writes on a quiet thread.
    offerBindResume();
    $GLOBALS['offerBind']['ran'] = [];
    $run = 'run_m3_'.$later;
    $session = offerBindSession();
    $session->beginRun($run, 'top', 'openai', 'gpt-4o');
    $thread = $session->thread();

    // The park write fails inside its transaction, after it made its mark.
    $fail = true;
    ThreadMessage::saving(function (ThreadMessage $row) use (&$fail): void {
        if ($fail && ($row->payload['tool_approval_requests'] ?? []) !== []) {
            throw new RuntimeException('write failed');
        }
    });
    $threw = null;
    try {
        offerBindAsRuntime($session, $run, static fn () => $thread->record([offerBindAsking('call_failed')], $run));
    } catch (RuntimeException $e) {
        $threw = $e;
    }
    $fail = false;

    // A later write of the same run.
    offerBindAsRuntime($session, $run, $later === 'parks nothing'
        ? static fn () => $thread->record([new AssistantMessage('Thinking.')], $run)
        : static fn () => $thread->record([offerBindAsking('call_later')], $run));
    $record = offerBindRecord(offerBindSession(), $run);
    $marks = [];
    foreach (offerBindSession()->thread()->storedMessages()->where('run_id', $run)->get() as $row) {
        if (is_string($row->payload[Thread::PARK_MARK] ?? null)) {
            $marks[] = $row->payload[Thread::PARK_MARK];
        }
    }
    $session->completeRun($run, 'tool-calls');

    expect($threw?->getMessage())->toBe('write failed')
        ->and($marks)->toHaveCount($later === 'parks nothing' ? 0 : 1)
        ->and($record['park_mark'] ?? null)->toBe($marks[0] ?? null);

    // Nothing that was not approved runs, whatever is resumed next.
    $pending = offerBindSession()->thread()->pendingApprovalIds();
    expect($pending)->toBe($later === 'parks nothing' ? [] : ['apr_call_later']);
    if ($pending !== []) {
        // Denied, or refused outright: either way it never runs.
        try {
            offerBindSession()->decide([new ToolApprovalResponse($pending[0], false)]);
        } catch (RunNotPermitted) {
        }
    }
    offerBindSession()->send('And now?');

    expect($GLOBALS['offerBind']['ran'])->toBe([]);
})->with(['parks nothing', 'parks a step']);
