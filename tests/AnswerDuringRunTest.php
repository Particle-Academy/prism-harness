<?php

declare(strict_types=1);

use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Context\CompactionOutcome;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;

require_once __DIR__.'/Support/AskedPayments.php';

// A run answers each call nobody decided before it reads the conversation. An
// answer another request gives is in time until then, and counts; after it the
// person who gave it is told. None is stored and then forgotten.

const DURING_NO_ANSWER = 'No approval response provided';

beforeEach(fn () => paySetUp($this));

/** Answer as another process would: the locks this process holds are not its own. */
function duringAnswer(string $by, string $id, bool $approved): ?Throwable
{
    $held = new ReflectionProperty(Session::class, 'held');
    $mine = $held->getValue();
    $held->setValue(null, []);
    try {
        match ($by) {
            'approve()' => paySession()->approve($id, $approved, $approved ? null : 'Not this one.'),
            'decide()' => paySession()->decide([new ToolApprovalResponse($id, $approved, $approved ? null : 'Not this one.')]),
            'streamDecision()' => iterator_to_array(paySession()->streamDecision([new ToolApprovalResponse($id, $approved)]), false),
        };
    } catch (Throwable $told) {
        return $told;
    } finally {
        $held->setValue(null, $mine);
    }

    return null;
}

/** Approve the first call only and continue. */
function duringApprove(string $way, string $id): void
{
    if ($way !== 'stream()') {
        payAnswer($way, [[$id, true]]);

        return;
    }
    // Stored while another request holds the session, and run by the next one.
    payWhileHeld(fn () => payAnswer('decide()', [[$id, true]]));
    iterator_to_array(paySession()->stream(''), false);
}

/** Run `$do` once, after the run settled the waiting step and while it reads the conversation. */
function duringRead(Closure $do): void
{
    $key = paySession()->key();
    app()->instance(CompactionStrategy::class, new class($key, $do) implements CompactionStrategy
    {
        private bool $done = false;

        public function __construct(private readonly string $key, private readonly Closure $do) {}

        public function compact(array $messages): CompactionOutcome
        {
            if (! $this->done && Session::readUpTo($this->key) !== null) {
                $this->done = true;
                ($this->do)();
            }

            return CompactionOutcome::untouched($messages);
        }
    });
}

dataset('during ways', ['decide()', 'streamDecision()', 'stream()']);

it('tells the person whose approval comes while an approved call before it runs, and stores none that does nothing', function (string $way, string $by): void {
    [$alice, $bob] = payAsk();
    $told = 'not asked';
    $this->during = function () use ($by, $bob, &$told): void {
        $told = duringAnswer($by, $bob, true);
    };

    duringApprove($way, $alice);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toEqual([$bob => 'call_answered'])
        ->and(payStored())->toBe([[$alice, true]])
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toEqual(['call_1' => 'PAID ALICE', 'call_2' => DURING_NO_ANSWER]);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE']);
})->with('during ways')->with(['approve()', 'decide()']);

it('stores no approval of a stream while an approved call before it runs', function (string $way): void {
    [$alice, $bob] = payAsk();
    $told = 'not asked';
    $this->during = function () use ($bob, &$told): void {
        $told = duringAnswer('streamDecision()', $bob, true);
    };

    duringApprove($way, $alice);

    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and(payStored())->toBe([[$alice, true]])
        ->and($this->paid)->toBe(['ALICE']);
})->with('during ways');

it('tells the person whose denial comes while an approved call before it runs', function (string $way): void {
    [$alice, $bob] = payAsk();
    $told = 'not asked';
    $this->during = function () use ($bob, &$told): void {
        $told = duringAnswer('decide()', $bob, false);
    };

    duringApprove($way, $alice);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toEqual([$bob => 'call_answered'])
        ->and(payStored())->toBe([[$alice, true]])
        ->and($this->paid)->toBe(['ALICE']);
})->with('during ways');

it('tells the person whose approval comes while a turn with a new message reads the conversation', function (string $turn): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    $told = 'not asked';
    duringRead(function () use ($alice, &$told): void {
        $told = duringAnswer('decide()', $alice, true);
    });

    $turn === 'send()' ? paySession()->send('next') : iterator_to_array(paySession()->stream('next'), false);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toEqual([$alice => 'call_answered'])
        ->and(payStored())->toBe([])
        ->and($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => DURING_NO_ANSWER]);

    paySession()->send('last');

    expect($this->paid)->toBe([]);
})->with(['send()', 'stream()']);

it('counts an answer given before the run read the conversation', function (string $turn, string $answer): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    $told = [];
    $first = true;
    Event::listen(RunStarted::class, function () use ($alice, $answer, &$told, &$first): void {
        if ($first) {
            $first = false;
            foreach (explode(' and ', $answer) as $one) {
                $told[] = duringAnswer('decide()', $alice, $one === 'a yes');
            }
        }
    });

    $turn === 'send()' ? paySession()->send('next') : iterator_to_array(paySession()->stream('next'), false);

    $paid = $answer === 'a yes' ? ['ALICE'] : [];
    expect($told[0])->toBeInstanceOf(SessionLocked::class)
        ->and($this->paid)->toBe($paid)
        ->and(payTold($this))->toBe(['call_1' => $answer === 'a yes' ? 'PAID ALICE' : 'Not this one.']);

    paySession()->send('last');

    expect($this->paid)->toBe($paid);
})->with(['send()', 'stream()'])->with(['a yes', 'a no', 'a yes and a no', 'a no and a yes']);

it('still reports the call nobody decided once in a stream', function (): void {
    $this->names = ['ALICE'];
    payAsk();

    $results = array_values(array_filter(iterator_to_array(paySession()->stream('next'), false), static fn (object $event): bool => $event instanceof ToolResultEvent));

    expect($results)->toHaveCount(1)
        ->and($results[0]->success)->toBeFalse()
        ->and($results[0]->error)->toBe(DURING_NO_ANSWER)
        ->and($results[0]->toolResult->toolCallId)->toBe('fc_1');
});

it('still reports the call nobody decided once as a step', function (): void {
    $this->names = ['ALICE'];
    payAsk();

    $results = array_values(array_filter(iterator_to_array(paySession()->streamSteps('next'), false), static fn (RunStep $step): bool => $step->type === RunStep::TOOL_RESULT));

    expect($results)->toHaveCount(1)
        ->and($results[0]->data['toolCallId'])->toBe('fc_1')
        ->and($results[0]->data['ok'])->toBeFalse()
        ->and($results[0]->data['refused'])->toBeTrue()
        ->and($results[0]->data['error']['code'])->toBe('approval_denied');
});

it('stores one result for a call nobody decided', function (string $turn): void {
    $this->names = ['ALICE'];
    payAsk();

    $turn === 'send()' ? paySession()->send('next') : iterator_to_array(paySession()->stream('next'), false);
    paySession()->send('last');

    $results = [];
    foreach (DB::table('harness_thread_messages')->orderBy('position')->pluck('payload') as $payload) {
        foreach (json_decode((string) $payload, true)['tool_results'] ?? [] as $result) {
            $results[] = [$result['tool_call_id'], $result['result']];
        }
    }

    expect($results)->toBe([['fc_1', DURING_NO_ANSWER]])
        ->and($this->paid)->toBe([]);
})->with(['send()', 'stream()']);

/** Run `$do` once, while the provider answers the next request. */
function duringRequest(Closure $do): void
{
    $done = false;
    Event::listen(RequestSending::class, function () use ($do, &$done): void {
        if (! $done) {
            $done = true;
            $do();
        }
    });
}

/** One turn with a message, in each of the forms that build a request of their own. */
function duringTurn(string $form, string $prompt): void
{
    if (str_ends_with($form, 'with a cap')) {
        config()->set('prism-harness.agent.max_cost_usd', 5.0);
        config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
        config()->set('prism-harness.pricing', ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
        app()->forgetInstance(AgentRuntime::class);
    }
    if ($form === 'sendStructured()') {
        try {
            paySession()->sendStructured($prompt, new ObjectSchema('doc', 'Doc', [new StringSchema('title', 'Title')], ['title']));
        } catch (PrismStructuredDecodingException) {
            // The provider here answers with a plain text.
        }

        return;
    }
    str_starts_with($form, 'send()') ? paySession()->send($prompt)
        : iterator_to_array(paySession()->stream($prompt, context: $form === 'stream() of a run' ? RunContext::root('during', new RunBudget(6)) : null), false);
}

/** The output limit each request of such a turn holds: with a cap the configured one, otherwise none. */
function duringLimit(string $form): ?int
{
    return str_ends_with($form, 'with a cap') ? 1000 : null;
}

dataset('during forms', ['send()', 'send() with a cap', 'sendStructured()', 'stream()', 'stream() of a run', 'stream() with a cap']);

it('tells the person whose approval comes while the provider answers a new message', function (string $form): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    $told = 'not asked';
    duringRequest(function () use ($alice, &$told): void {
        $told = duringAnswer('decide()', $alice, true);
    });

    duringTurn($form, 'next');

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toEqual([$alice => 'call_answered'])
        ->and(payStored())->toBe([])
        ->and($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => DURING_NO_ANSWER])
        ->and($this->requests[1]['max_output_tokens'] ?? null)->toBe(duringLimit($form));
})->with('during forms');

it('closes the question when the turn fails at the provider, and the turn goes through when it is sent again', function (string $form): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    $provider = Http::getFacadeRoot();
    Http::swap((new Factory(app('events')))->preventStrayRequests());
    Http::fake(['*' => Http::response(['error' => ['message' => 'Overloaded.', 'type' => 'server_error']], 529)]);

    $failed = null;
    try {
        duringTurn($form, 'next');
    } catch (Throwable $failure) {
        $failed = $failure;
    }
    Http::assertSentCount(1);
    $refused = Http::recorded()->first()[0]->data();
    Http::swap($provider);

    $told = payAnswer('decide()', [[$alice, true]]);

    expect($failed)->toBeInstanceOf(PrismException::class)
        ->and($refused['max_output_tokens'] ?? null)->toBe(duringLimit($form))
        ->and($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toEqual([$alice => 'call_answered'])
        ->and(payStored())->toBe([])
        ->and($this->paid)->toBe([]);

    duringTurn($form, 'next');

    expect(payTold($this))->toBe(['call_1' => DURING_NO_ANSWER])
        ->and($this->requests)->toHaveCount(2)
        ->and($this->requests[1]['max_output_tokens'] ?? null)->toBe(duringLimit($form))
        ->and($this->paid)->toBe([]);
})->with('during forms');

it('keeps the approval given in time when the run stops before the call starts', function (): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
    $run = RunContext::root('stopped', new RunBudget(6));
    duringRead(fn () => $run->ledger->cancel('stopped'));

    expect(fn () => paySession()->send('', context: $run))->toThrow(RunNotPermitted::class)
        ->and($this->paid)->toBe([])
        ->and(payStored())->toBe([[$alice, true]]);

    paySession()->send('');
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE']);
    Http::assertSentCount(3);
});

it('runs no approved call whose tool the mode no longer has, also when the mode has it again', function (string $form): void {
    config()->set('prism-harness.agent.modes.reader', ['system_prompt' => 'Reads.', 'tools' => [], 'skills' => [], 'max_steps' => 6]);
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
    paySession()->usingMode('reader');

    duringTurn($form, 'next');

    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => 'Tool call was not run because its tool is not offered']);

    paySession()->usingMode('chat');
    duringTurn($form, 'last');

    expect($this->paid)->toBe([]);
})->with(['send()', 'stream()']);

it('reads a denial with an empty reason as one without a reason', function (string $way): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();

    match ($way) {
        'deny()' => paySession()->deny($alice, ''),
        'streamDecision()' => iterator_to_array(paySession()->streamDecision([new ToolApprovalResponse($alice, false, '')]), false),
        'a stored row' => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => false, 'reason' => '']]]),
    };
    if ($way === 'a stored row') {
        paySession()->send('');
    }

    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => 'User denied tool execution']);
})->with(['deny()', 'streamDecision()', 'a stored row']);

/**
 * A step with a question, stored as an earlier version stored it, whose call
 * id is one of another call, or empty.
 */
function duringStoredStep(object $test, string $id): string
{
    if ($id === 'of an earlier step') {
        $test->names = ['ALICE'];
        payAnswer('decide()', [[payAsk()[0], true]]);
    } else {
        $test->names = [];
        paySession()->send('go');
    }
    $calls = match ($id) {
        'of an earlier step' => [new ToolCall('fc_1', 'pay', ['to' => 'CAROL'], 'call_1')],
        'of another call in its step' => [new ToolCall('fc_9', 'pay', ['to' => 'CAROL'], 'call_9'), new ToolCall('fc_9', 'pay', ['to' => 'DAVE'], 'call_9')],
        'empty' => [new ToolCall('', 'pay', ['to' => 'CAROL'], '')],
    };
    $questions = array_map(static fn (int $at, ToolCall $call): ToolApprovalRequest => new ToolApprovalRequest('apr_'.$at, $call->id), array_keys($calls), $calls);
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', $calls, [], $questions)), 'run_earlier');

    return 'apr_0';
}

/** What a later message ends with: `done`, or the code the conversation is refused with until it is recovered. */
function duringNext(): string
{
    try {
        return paySession()->send('next')->text();
    } catch (HasErrorCode $refused) {
        return $refused->code();
    }
}

dataset('during ids', ['of an earlier step', 'of another call in its step', 'empty']);

it('refuses an approval of a call whose id does not name it alone, and stores nothing', function (string $id, string $by): void {
    $asked = duringStoredStep($this, $id);
    $paid = $this->paid;
    $rows = DB::table('harness_thread_messages')->orderBy('position')->pluck('payload', 'position')->all();

    $told = null;
    try {
        match ($by) {
            'approve()' => paySession()->approve($asked),
            'decide()' => paySession()->decide([new ToolApprovalResponse($asked, true)]),
            'streamDecision()' => iterator_to_array(paySession()->streamDecision([new ToolApprovalResponse($asked, true)]), false),
        };
    } catch (Throwable $refused) {
        $told = $refused;
    }

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->code())->toBe('approval_not_pending')
        ->and($told->notRecorded)->toBe([$asked => 'not_waiting'])
        ->and(DB::table('harness_thread_messages')->orderBy('position')->pluck('payload', 'position')->all())->toBe($rows)
        ->and($this->paid)->toBe($paid);
})->with('during ids')->with(['approve()', 'decide()', 'streamDecision()']);

it('goes on with the next message after a refused approval, and never runs the call', function (string $id): void {
    $asked = duringStoredStep($this, $id);
    $paid = $this->paid;
    payAnswer('decide()', [[$asked, true]]);

    if ($id === 'empty') {
        // The session is refused "with `invalid_tool_call_id` when an id is
        // empty, until it is recovered".
        expect(duringNext())->toBe('invalid_tool_call_id');
        app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread());
    }

    expect(duringNext())->toBe('done')
        ->and(duringNext())->toBe('done')
        ->and($this->paid)->toBe($paid)
        ->and(payAnswer('decide()', [[$asked, true]]))->toBeInstanceOf(ApprovalNotPending::class)
        ->and($this->paid)->toBe($paid);
})->with('during ids');

it('goes on after a denial with a reason of such a call, and never runs it', function (string $id): void {
    $asked = duringStoredStep($this, $id);
    $paid = $this->paid;

    $denied = null;
    try {
        $denied = paySession()->deny($asked, 'Not this one.')->text();
    } catch (HasErrorCode $refused) {
        $denied = $refused->code();
    }
    if ($id === 'empty') {
        expect($denied)->toBe('invalid_tool_call_id')
            ->and(duringNext())->toBe('invalid_tool_call_id');
        app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread());
    } else {
        expect($denied)->toBe('done');
    }

    expect(duringNext())->toBe('done')
        ->and(payStored())->toContain([$asked, false])
        ->and($this->paid)->toBe($paid);
})->with('during ids');

/** What the run is given that is refused before it does anything, or null for a turn of its own. */
function duringRefusedRun(string $form, string $reason): ?RunContext
{
    if ($form === 'a plain send()' || $form === 'a plain stream()' || $form === 'a plain sendStructured()') {
        return null;
    }
    $run = RunContext::root('refused', new RunBudget(
        maxSteps: $reason === 'no step left' ? 0 : 6,
        maxCostUsd: str_ends_with($form, 'with a cap') ? ($reason === 'its first request is above the cap' ? 0.000001 : 5.0) : null,
        maxSeconds: $reason === 'no time left' ? 0 : null,
        maxOutputTokensPerCall: 1000,
    ), ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
    if ($reason === 'cancelled') {
        $run->ledger->cancel('stopped');
    }
    if ($reason === 'its cost is unknown') {
        $run->ledger->recordCost(null);
    }

    return $run;
}

/** One turn that is refused; what it threw. */
function duringRefusedTurn(string $form, string $reason): ?Throwable
{
    $run = duringRefusedRun($form, $reason);
    // A turn of its own goes on with the paused step, whose steps count.
    $prompt = $run === null ? '' : 'next';
    if ($run === null) {
        paySession()->usingMode('short');
    }
    try {
        match (true) {
            str_contains($form, 'sendStructured()') => paySession()->sendStructured($prompt, new ObjectSchema('doc', 'Doc', [new StringSchema('title', 'Title')], ['title']), context: $run),
            str_contains($form, 'send()') => paySession()->send($prompt, context: $run),
            default => iterator_to_array(paySession()->stream($prompt, context: $run), false),
        };
    } catch (Throwable $refused) {
        return $refused;
    } finally {
        if ($run === null) {
            paySession()->usingMode('chat');
        }
    }

    return null;
}

function duringShortMode(): void
{
    config()->set('prism-harness.agent.modes.short', ['system_prompt' => 'Short.', 'tools' => ['pay'], 'requires_approval' => ['pay'], 'skills' => [], 'max_steps' => 1]);
}

dataset('during refused', function (): Generator {
    foreach (['send() of a run', 'sendStructured() of a run', 'stream() of a run', 'send() with a cap', 'sendStructured() with a cap', 'stream() with a cap'] as $form) {
        foreach (['cancelled', 'no time left', 'no step left', ...(str_ends_with($form, 'with a cap') ? ['its cost is unknown'] : [])] as $reason) {
            yield "{$form}: {$reason}" => [$form, $reason];
        }
    }
    foreach (['a plain send()', 'a plain sendStructured()', 'a plain stream()'] as $form) {
        yield "{$form}: no step left" => [$form, 'no step left'];
    }
});

dataset('during refused with a message', function (): Generator {
    foreach (['send() of a run', 'sendStructured() of a run', 'stream() of a run', 'send() with a cap', 'sendStructured() with a cap', 'stream() with a cap'] as $form) {
        foreach (['cancelled', 'no time left', 'no step left', ...(str_ends_with($form, 'with a cap') ? ['its cost is unknown'] : [])] as $reason) {
            yield "{$form}: {$reason}" => [$form, $reason];
        }
    }
});

it('leaves the question open when the turn is refused at its start, and the approval given then runs the call once', function (string $form, string $reason): void {
    duringShortMode();
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    $rows = DB::table('harness_thread_messages')->orderBy('position')->pluck('payload', 'position')->all();

    $refused = duringRefusedTurn($form, $reason);

    expect($refused)->toBeInstanceOf(RunNotPermitted::class)
        ->and(DB::table('harness_thread_messages')->orderBy('position')->pluck('payload', 'position')->all())->toBe($rows)
        ->and($this->requests)->toHaveCount(1)
        ->and($this->paid)->toBe([]);

    expect(payAnswer('decide()', [[$alice, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payStored())->toBe([[$alice, true]])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE'])
        ->and($this->requests)->toHaveCount(2);

    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE']);
})->with('during refused');

it('keeps an approval stored before the turn that is refused at its start, and the next turn runs the call once', function (string $form, string $reason): void {
    duringShortMode();
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));

    $refused = duringRefusedTurn($form, $reason);

    expect($refused)->toBeInstanceOf(RunNotPermitted::class)
        ->and(payStored())->toBe([[$alice, true]])
        ->and($this->requests)->toHaveCount(1)
        ->and($this->paid)->toBe([]);

    paySession()->send('');
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE'])
        ->and($this->requests)->toHaveCount(3);
})->with('during refused with a message');

/** How many results are stored. */
function duringResults(): int
{
    return DB::table('harness_thread_messages')->where('type', 'tool_result')->pluck('payload')
        ->sum(static fn (string $payload): int => count(json_decode($payload, true)['tool_results'] ?? []));
}

it('carries out an approval stored before an empty turn with no step left, stores the result, stops, and never runs the call again', function (string $form): void {
    duringShortMode();
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));

    $refused = duringRefusedTurn($form, 'no step left');

    expect($refused)->toBeInstanceOf(RunNotPermitted::class)
        ->and(payStored())->toBe([[$alice, true]])
        ->and($this->requests)->toHaveCount(1)
        ->and($this->paid)->toBe(['ALICE'])
        ->and(duringResults())->toBe(1);

    foreach (['', 'last'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe(['ALICE'])
            ->and(duringResults())->toBe(1)
            ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);
    }
    expect($this->requests)->toHaveCount(3);
})->with(['a plain send()', 'a plain sendStructured()', 'a plain stream()']);

it('closes the question when the turn started and is refused at its first request', function (string $form): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();

    $refused = duringRefusedTurn($form, 'its first request is above the cap');
    $told = payAnswer('decide()', [[$alice, true]]);

    expect($refused)->toBeInstanceOf(RunNotPermitted::class)
        ->and($refused->code())->toBe('call_budget_exceeded')
        ->and($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toEqual([$alice => 'call_answered'])
        ->and(payStored())->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and($this->paid)->toBe([]);

    paySession()->send('last');

    expect(payTold($this))->toBe(['call_1' => DURING_NO_ANSWER])
        ->and($this->paid)->toBe([]);
})->with(['send() with a cap', 'sendStructured() with a cap', 'stream() with a cap']);

const DURING_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

/** The waiting step and the approvals of `$ids` as an earlier version stored them: nothing says whether a call started. */
function duringEarlierApproval(array $ids): void
{
    foreach (DB::table('harness_thread_messages')->get(['id', 'payload']) as $row) {
        $payload = json_decode((string) $row->payload, true);
        unset($payload['harness_records_starts']);
        DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
    }
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => array_map(static fn (string $id): array => ['approval_id' => $id, 'approved' => true, 'reason' => null], $ids)]);
}

it('stores no new approval when one id asks for two calls and one of them started', function (string $started, string $by): void {
    [$id, $second] = payAsk();
    $step = DB::table('harness_thread_messages')->where('type', 'assistant')->orderByDesc('position')->first(['id', 'position', 'payload']);
    $payload = json_decode((string) $step->payload, true);
    $payload['tool_approval_requests'][1]['approval_id'] = $id;
    DB::table('harness_thread_messages')->where('id', $step->id)->update(['payload' => json_encode($payload)]);
    duringEarlierApproval([$id]);
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [],
        'harness_started' => ['tool_call_id' => $started === 'the first' ? 'fc_1' : 'fc_2', 'tool_name' => 'pay', 'approval_id' => $id],
        'harness_answers_step' => ['position' => (int) $step->position]], 'run_earlier');

    $told = duringAnswer($by, $id, true);

    $yes = static fn (): array => array_values(array_filter(payStored(), static fn (array $answer): bool => $answer[1] === true));
    // "A denial already recorded, and an approval sent again after its call
    // ran, are not refused." A call of this id is stored as started, so the
    // approval sent again is not refused, stores nothing and starts nothing.
    expect($second)->not->toBe($id)
        ->and($told)->toBeNull()
        ->and($yes())->toBe([[$id, true]])
        ->and($this->paid)->toBe([]);

    paySession()->send('next');
    paySession()->send('last');

    expect($yes())->toBe([[$id, true]])
        ->and($this->paid)->toBe([]);
})->with(['the first', 'the second'])->with(['approve()', 'decide()', 'streamDecision()']);

it('tells the person who gives an approval again while a new message is answered, and stores none that does nothing', function (string $form, string $when): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    duringEarlierApproval([$alice]);
    $told = 'not asked';
    $answer = function () use ($alice, &$told): void {
        $told = duringAnswer('decide()', $alice, true);
    };
    $when === 'while it reads' ? duringRead($answer) : duringRequest($answer);

    duringTurn($form, 'next');

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toEqual([$alice => 'call_answered'])
        ->and(payStored())->toBe([[$alice, true]])
        ->and($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => DURING_MAY_HAVE_RUN])
        ->and($this->requests[1]['max_output_tokens'] ?? null)->toBe(duringLimit($form));

    paySession()->send('last');

    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => DURING_MAY_HAVE_RUN]);
})->with('during forms')->with(['while it reads', 'while the provider answers']);

it('counts an approval given again before the run read the conversation', function (string $form): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    duringEarlierApproval([$alice]);
    $first = true;
    Event::listen(RunStarted::class, function () use ($alice, &$first): void {
        if ($first) {
            $first = false;
            duringAnswer('decide()', $alice, true);
        }
    });

    duringTurn($form, 'next');
    paySession()->send('last');

    expect($first)->toBeFalse()
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE'])
        ->and($this->requests[1]['max_output_tokens'] ?? null)->toBe(duringLimit($form));
})->with('during forms');

it('takes the result the application records for a call whose approval had to be given again', function (): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    duringEarlierApproval([$alice]);
    paySession()->send('next');

    paySession()->thread()->record([new ToolResultMessage([new ToolResult('fc_1', 'pay', ['to' => 'ALICE'], 'PAID BY HAND', 'call_1')])]);
    paySession()->send('last');

    expect(payTold($this))->toBe(['call_1' => 'PAID BY HAND'])
        ->and($this->paid)->toBe([]);
});
