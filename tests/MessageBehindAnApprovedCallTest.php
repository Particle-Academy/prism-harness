<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Context\CompactionOutcome;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Sessions\Session;
use Prism\Prism\Contracts\Message;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/AskedPayments.php';

// Approved calls run one after the other. A message stored behind their step
// ends those that have not started, and leaves the one that has.

const BEHIND_PASSED = 'Tool call was not run because a message followed its approval';
const BEHIND_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

beforeEach(function (): void {
    paySetUp($this);
    $this->told = [];
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event): void {
        $this->told[] = [$event->approvalId, $event->toolCallId, $event->result];
    });
});

/** Approve the calls and continue. @param list<string> $ids @return ?Throwable what the app is told, or null */
function behindApprove(string $way, array $ids): ?Throwable
{
    $yes = array_map(static fn (string $id): array => [$id, true], $ids);
    if ($way !== 'stream()') {
        return payAnswer($way, $yes);
    }
    // Stored while another request holds the session, and run by the next one.
    payWhileHeld(fn () => payAnswer('decide()', $yes));
    iterator_to_array(paySession()->stream(''), false);

    return null;
}

/** `$do` as another process would do it: the locks this process holds are not its own. */
function behindElsewhere(Closure $do): ?Throwable
{
    $held = new ReflectionProperty(Session::class, 'held');
    $mine = $held->getValue();
    $held->setValue(null, []);
    try {
        $do();
    } catch (Throwable $told) {
        return $told;
    } finally {
        $held->setValue(null, $mine);
    }

    return null;
}

/** @return list<string> every result stored for the call */
function behindStored(string $callId): array
{
    $results = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] ?? [] as $result) {
            if ($result['tool_call_id'] === $callId) {
                $results[] = $result['result'];
            }
        }
    }

    return $results;
}

/** @return list<Message> */
function behindMessage(string $kind): array
{
    return match ($kind) {
        'a user message' => [new UserMessage('Stop, not the second one.')],
        'a text reply' => [new AssistantMessage('We stop here.')],
        'a system message' => [new SystemMessage('A note.')],
        'nothing' => [],
    };
}

dataset('behind ways', ['decide()', 'streamDecision()', 'stream()']);
dataset('behind messages', ['a user message', 'a text reply']);

it('does not start the second call when a message was stored inside the run while the first ran', function (string $way, string $kind): void {
    $ids = payAsk();
    $this->during = fn () => paySession()->thread()->record(behindMessage($kind));

    behindApprove($way, $ids);

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => BEHIND_PASSED])
        ->and(behindStored('fc_1'))->toBe(['PAID ALICE'])
        ->and(behindStored('fc_2'))->toBe([BEHIND_PASSED])
        ->and($this->told)->toBe([[$ids[1], 'fc_2', BEHIND_PASSED]]);

    paySession()->send('Go on.');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toEqual(['call_1' => 'PAID ALICE', 'call_2' => BEHIND_PASSED])
        ->and(count(array_filter(end($this->requests)['input'], static fn (array $item): bool => ($item['type'] ?? null) === 'function_call_output')))->toBe(2)
        ->and($this->told)->toHaveCount(1);
})->with('behind ways')->with('behind messages');

it('runs both calls when nothing that goes on with the conversation is stored meanwhile', function (string $way, string $kind): void {
    $ids = payAsk();
    $this->during = fn () => $kind === 'nothing' ? null : paySession()->thread()->record(behindMessage($kind));

    behindApprove($way, $ids);

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'PAID BOB'])
        ->and($this->told)->toBe([]);
})->with('behind ways')->with(['nothing', 'a system message']);

it('does not start a call when a message was stored while the run read the conversation', function (string $way, string $kind): void {
    $this->names = ['ALICE'];
    $ids = payAsk();
    $key = paySession()->key();
    app()->instance(CompactionStrategy::class, new class($key, fn () => paySession()->thread()->record(behindMessage($kind))) implements CompactionStrategy
    {
        private bool $done = false;

        public function __construct(private readonly string $key, private readonly Closure $store) {}

        public function compact(array $messages): CompactionOutcome
        {
            if (! $this->done && Session::readUpTo($this->key) !== null) {
                $this->done = true;
                ($this->store)();
            }

            return CompactionOutcome::untouched($messages);
        }
    });

    behindApprove($way, $ids);

    expect(DB::table('harness_thread_messages')->where('payload', 'like', '%harness_replaced%')->count())->toBe(1)
        ->and($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => BEHIND_PASSED])
        ->and(behindStored('fc_1'))->toBe([BEHIND_PASSED])
        ->and($this->told)->toBe([[$ids[0], 'fc_1', BEHIND_PASSED]]);
})->with('behind ways')->with('behind messages');

it('says that a call of a step the application recorded may have run', function (string $way): void {
    paySession()->thread()->record([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1'), new ToolCall('fc_2', 'pay', ['to' => 'BOB'], 'call_2')], [],
            [new ToolApprovalRequest('apr_1', 'fc_1'), new ToolApprovalRequest('apr_2', 'fc_2')]),
    ]);
    $this->names = [];
    $this->during = fn () => paySession()->thread()->record(behindMessage('a user message'));

    behindApprove($way, ['apr_1', 'apr_2']);

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => BEHIND_MAY_HAVE_RUN])
        ->and(behindStored('fc_2'))->toBe([BEHIND_MAY_HAVE_RUN])
        ->and($this->told)->toBe([['apr_2', 'fc_2', BEHIND_MAY_HAVE_RUN]]);
})->with('behind ways');

it('does not start the second call in a later run when the run that was told to stop died', function (string $way): void {
    $ids = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$ids[0], true], [$ids[1], true]]));
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [],
        'harness_started' => ['tool_call_id' => 'fc_1', 'tool_name' => 'pay', 'approval_id' => $ids[0]],
        'harness_answers_step' => ['position' => paySession()->thread()->pausedStepPosition()]], 'run_dead');
    payStore('user', ['content' => 'Stop.', 'additional_content' => [], 'harness_replaced' => ['approval_ids' => $ids]]);

    $way === 'send()' ? paySession()->send('') : iterator_to_array(paySession()->stream(''), false);

    expect($this->paid)->toBe([])
        ->and(payTold($this))->toEqual(['call_1' => BEHIND_MAY_HAVE_RUN, 'call_2' => BEHIND_PASSED])
        ->and(behindStored('fc_2'))->toBe([BEHIND_PASSED])
        ->and($this->told)->toBe([[$ids[1], 'fc_2', BEHIND_PASSED]]);
})->with(['send()', 'stream()']);

it('refuses a message of another process while the run holds the session, stores nothing and runs the second call', function (string $way, string $kind): void {
    $ids = payAsk();
    $refused = null;
    $rows = [];
    $this->during = function () use ($kind, &$refused, &$rows): void {
        $rows[] = DB::table('harness_thread_messages')->count();
        $refused = behindElsewhere(fn () => paySession()->thread()->record(behindMessage($kind)));
        $rows[] = DB::table('harness_thread_messages')->count();
    };

    behindApprove($way, $ids);

    expect($refused)->toBeInstanceOf(SessionLocked::class)
        ->and($rows[1])->toBe($rows[0])
        ->and($this->paid)->toBe(['ALICE', 'BOB'])
        ->and($this->told)->toBe([]);
})->with('behind ways')->with('behind messages');

// The row of the application ends the second call. The message of another
// process waits for the run all the same.
it('refuses a message of another process while the run holds the session and a row of the application is stored behind the step', function (string $way, string $kind, string $row): void {
    $ids = payAsk();
    $refused = null;
    $rows = [];
    $this->during = function () use ($kind, $row, &$refused, &$rows): void {
        paySession()->thread()->record([$row === 'a text reply' ? new AssistantMessage('Noted.')
            : new AssistantMessage('Later.', [new ToolCall('fc_9', 'pay', ['to' => 'CAROL'], 'call_9')], [], [new ToolApprovalRequest('apr_9', 'fc_9')])]);
        $rows[] = DB::table('harness_thread_messages')->count();
        $refused = behindElsewhere(fn () => paySession()->thread()->record(behindMessage($kind)));
        $rows[] = DB::table('harness_thread_messages')->count();
    };

    if ($row === 'a step with a question') {
        // The new question waits for a person, so the run asks the provider nothing more.
        $ended = null;
        try {
            $ended = behindApprove($way, $ids);
        } catch (HasErrorCode $ended) {
        }
        expect($ended)->toBeInstanceOf(HasErrorCode::class)
            ->and($ended?->code())->toBe('parked_elsewhere');
    } else {
        behindApprove($way, $ids);
    }

    expect($refused)->toBeInstanceOf(SessionLocked::class)
        ->and($rows[1])->toBe($rows[0])
        ->and($this->paid)->toBe(['ALICE']);
})->with('behind ways')->with('behind messages')->with(['a text reply', 'a step with a question']);

// A step without a question asks for nothing, so a message behind it ends
// nothing and is stored at once. The run goes on, and holds the session.
it('stores a message of another process at once behind a step of the application without a question, and still refuses its turn', function (string $way, string $kind): void {
    $ids = payAsk();
    $refused = [];
    $rows = [];
    $this->during = function () use ($kind, &$refused, &$rows): void {
        paySession()->thread()->record([new AssistantMessage('Later.', [new ToolCall('fc_9', 'pay', ['to' => 'CAROL'], 'call_9')])]);
        $rows[] = DB::table('harness_thread_messages')->count();
        $refused[] = behindElsewhere(fn () => paySession()->thread()->record(behindMessage($kind)));
        $rows[] = DB::table('harness_thread_messages')->count();
        $refused[] = behindElsewhere(fn () => paySession()->send('Now.'));
        $rows[] = DB::table('harness_thread_messages')->count();
    };

    behindApprove($way, $ids);

    expect($refused[0])->toBeNull()
        ->and($refused[1])->toBeInstanceOf(SessionLocked::class)
        ->and($rows)->toBe([$rows[0], $rows[0] + 1, $rows[0] + 1])
        ->and($this->paid)->toBe(['ALICE'])
        ->and(behindStored('fc_1'))->toBe(['PAID ALICE']);
    paySession()->send('Go on.');

    expect($this->paid)->toBe(['ALICE']);
})->with('behind ways')->with('behind messages');

it('does not start the second call when another process stored a message after the lock ran out', function (string $way, string $kind): void {
    $ids = payAsk();
    $key = paySession()->key();
    $refused = null;
    $this->during = function () use ($key, $kind, &$refused): void {
        DB::table('harness_session_state')->where('key', 'lock:'.$key)->update(['expires_at' => '2000-01-01 00:00:00']);
        $refused = behindElsewhere(fn () => paySession()->thread()->record(behindMessage($kind)));
    };

    try {
        behindApprove($way, $ids);
    } catch (Throwable) {
        // The run's own notes are refused once its lock ran out.
    }
    paySession()->send('Go on.');

    expect($refused)->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toEqual(['call_1' => 'PAID ALICE', 'call_2' => BEHIND_PASSED])
        ->and(behindStored('fc_2'))->toBe([BEHIND_PASSED])
        ->and($this->told)->toBe([[$ids[1], 'fc_2', BEHIND_PASSED]]);
})->with('behind ways')->with('behind messages');

it('does not start the second call when it is denied while the first runs', function (string $way, string $denial): void {
    $ids = payAsk();
    $told = 'not asked';
    $this->during = function () use ($ids, $denial, &$told): void {
        $no = new ToolApprovalResponse($ids[1], false, 'Not this one.');
        $record = fn () => paySession()->thread()->record([new ToolResultMessage(toolApprovalResponses: [$no])]);
        $told = match ($denial) {
            'deny()' => behindElsewhere(fn () => paySession()->deny($ids[1], 'Not this one.')),
            'approve() with false' => behindElsewhere(fn () => paySession()->approve($ids[1], false, 'Not this one.')),
            'decide()' => behindElsewhere(fn () => paySession()->decide([$no])),
            'streamDecision()' => behindElsewhere(fn () => iterator_to_array(paySession()->streamDecision([$no]), false)),
            'record()' => behindElsewhere($record),
            'record() inside the run' => $record() === null ? 'nothing' : null,
        };
    };

    behindApprove($way, $ids);

    str_starts_with($denial, 'record()') ? expect($told)->toBeNull() : expect($told)->toBeInstanceOf(SessionLocked::class);
    expect(payStored())->toContain([$ids[1], false])
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'Not this one.'])
        ->and($this->told)->toBe([]);

    paySession()->send('Go on.');

    expect($this->paid)->toBe(['ALICE']);
})->with('behind ways')->with(['deny()', 'approve() with false', 'decide()', 'streamDecision()', 'record()', 'record() inside the run']);

it('does not stop a call that has started', function (string $way, string $kind, bool $elsewhere): void {
    $this->names = ['ALICE'];
    $ids = payAsk();
    $refused = null;
    $this->during = function () use ($kind, $elsewhere, &$refused): void {
        $store = fn () => paySession()->thread()->record(behindMessage($kind));
        $elsewhere ? $refused = behindElsewhere($store) : $store();
    };

    behindApprove($way, $ids);

    expect($refused)->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE'])
        ->and($this->told)->toBe([]);
})->with('behind ways')->with('behind messages')->with(['inside the run' => [false], 'another process' => [true]]);

/** Store the person's yes for the one call while no run is going on, and leave it for the next turn. */
function behindStoredYes(object $test): void
{
    $test->names = ['ALICE'];
    [$id] = payAsk();
    paySession()->thread()->recordDecisions(new ToolResultMessage([], [new ToolApprovalResponse($id, true)]));
    expect(payStored())->toBe([[$id, true]])->and($test->paid)->toBe([]);
}

it('stores what became of an approved call that ends without a run, and dispatches no event for it', function (Closure $end, string $text, bool $atOnce): void {
    behindStoredYes($this);
    [[$approval]] = payStored();

    $end();
    expect(behindStored('fc_1'))->toBe($atOnce ? [$text] : []);
    if ($atOnce) {
        expect(paySession()->approvalStatus($approval))->toBe('superseded');
    }

    paySession()->send('Go on.');
    expect(behindStored('fc_1'))->toBe([$text])
        ->and(payTold($this)['call_1'])->toBe($text);

    paySession()->send('And on.');
    expect($this->paid)->toBe([])
        ->and(behindStored('fc_1'))->toBe([$text])
        ->and(payTold($this)['call_1'])->toBe($text)
        ->and($this->told)->toBe([]);
    if ($atOnce) {
        expect(paySession()->approvalStatus($approval))->toBe('superseded');
    }
})->with([
    'the mode no longer asks about its tool' => [function (): void {
        config()->set('prism-harness.agent.modes.chat.requires_approval', []);
        app()->forgetInstance(ModeRegistry::class);
        app()->forgetInstance(AgentRuntime::class);
    }, 'Tool call was not run because its tool does not take approval requests', false],
    'the application stores a user message' => [function (): void {
        paySession()->thread()->record([new UserMessage('Never mind.')]);
    }, 'Tool call was not run because a later step replaced it', true],
    'the application stores a reply' => [function (): void {
        paySession()->thread()->record([new AssistantMessage('It is done.')]);
    }, 'Tool call was not run because a later step replaced it', true],
    'the application stores a step' => [function (): void {
        paySession()->thread()->record([
            new AssistantMessage('Looking it up.', [new ToolCall('fc_9', 'look', [], 'call_9')]),
            new ToolResultMessage([new ToolResult('fc_9', 'look', [], 'found', 'call_9')]),
        ]);
    }, 'Tool call was not run because a later step replaced it', true],
]);

it('runs an approved call behind which the application stored only a system message', function (): void {
    behindStoredYes($this);

    paySession()->thread()->record([new SystemMessage('A note.')]);
    expect(behindStored('fc_1'))->toBe([]);

    paySession()->send('Go on.');
    paySession()->send('And on.');

    expect($this->paid)->toBe(['ALICE'])
        ->and(behindStored('fc_1'))->toBe(['PAID ALICE'])
        ->and(payTold($this)['call_1'])->toBe('PAID ALICE')
        ->and($this->told)->toBe([]);
});
