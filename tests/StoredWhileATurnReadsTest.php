<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Context\CompactionOutcome;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Events\RunResumed;
use Prism\Harness\Events\RunStarted;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Steps\RunStep;
use Prism\Harness\Steps\RunStepTagger;
use Prism\Harness\Tools\ToolAuthorizer;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Events\Telemetry\ToolInvoked;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Tests\Fixtures\Participant;

require_once __DIR__.'/Support/AskedPayments.php';

// A turn goes on with an approved call while others store rows of the same
// conversation: right before the turn reads it, or right after. Whichever it
// is, a call that was denied, that another worker started, or that a message
// followed does not start. Asked of decide(), send(), stream(), streamSteps()
// and streamDecision(), without and with a limit on the cost.

const WHILE_READING_PASSED = 'Tool call was not run because a message followed its approval';

beforeEach(function (): void {
    paySetUp($this);
    $this->names = ['ALICE'];
    $this->told = [];
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event): void {
        $this->told[] = [$event->approvalId, $event->toolCallId, $event->result];
    });
    // Asked by every turn before it reads the conversation, for its offer.
    config()->set('prism-harness.agent.authorize_tools', true);
    app()->forgetInstance(ToolAuthorizer::class);
    app()->forgetInstance(AgentRuntime::class);
    $this->offered = null;
    Gate::define(ToolAuthorizer::ABILITY, function (?Participant $user): bool {
        [$do, $this->offered] = [$this->offered, null];
        $do === null ?: $do();

        return true;
    });
});

/** Let `$do` happen once in the next turn, before or after it reads the conversation. */
function whileReading(object $test, string $moment, Closure $do): void
{
    if ($moment === 'before the turn reads') {
        $test->offered = $do;

        return;
    }
    if ($moment === 'right after the turn looked for a reply') {
        $begun = false;
        Event::listen([RunStarted::class, RunResumed::class], function () use (&$begun): void {
            $begun = true;
        });
        // The first time a turn that began reads all the rows.
        DB::listen(function ($query) use (&$begun, &$do): void {
            if ($begun && $do !== null && str_starts_with($query->sql, 'select * from "harness_thread_messages"')) {
                [$now, $do] = [$do, null];
                $now();
            }
        });

        return;
    }
    app()->instance(CompactionStrategy::class, new class(paySession()->key(), $do) implements CompactionStrategy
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

/** Approve the call and go on in the way the row names. */
function whileReadingApprove(string $way, string $approval): void
{
    if ($way === 'streamDecision()' || $way === 'decide()') {
        expect(payAnswer($way, [[$approval, true]]))->toBeNull();

        return;
    }
    // Stored while another request holds the session, and carried out by the next turn.
    payWhileHeld(fn () => payAnswer('decide()', [[$approval, true]]));
    match ($way) {
        'send()' => paySession()->send(''),
        'stream()' => iterator_to_array(paySession()->stream(''), false),
        'streamSteps()' => iterator_to_array(paySession()->streamSteps(''), false),
    };
}

/** Give every turn from now on a limit on its cost. */
function whileReadingCapped(bool $capped): void
{
    if (! $capped) {
        return;
    }
    config()->set('prism-harness.agent.max_cost_usd', 5.0);
    config()->set('prism-harness.agent.max_output_tokens_per_call', 1000);
    config()->set('prism-harness.pricing', ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
    app()->forgetInstance(AgentRuntime::class);
}

/** @return array{starts: list<string>, results: list<string>} what is stored for the call */
function whileReadingStored(): array
{
    $payloads = DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->map(static fn (string $payload): array => json_decode($payload, true));

    return [
        'starts' => $payloads->map(static fn (array $payload): ?string => $payload['harness_started']['tool_call_id'] ?? null)->filter()->values()->all(),
        'results' => $payloads->flatMap(static fn (array $payload): array => array_column($payload['tool_results'] ?? [], 'result'))->all(),
    ];
}

it('does not start an approved call when a message is stored behind it, alone, with a denial or with the start of another worker', function (string $way, string $moment, string $stored, bool $capped): void {
    whileReadingCapped($capped);
    [$alice] = payAsk();
    $step = paySession()->thread()->pausedStepPosition();
    $happened = 0;
    whileReading($this, $moment, function () use ($alice, $step, $stored, &$happened): void {
        $happened++;
        match ($stored) {
            'a message' => null,
            'a denial and a message' => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => false, 'reason' => 'Stop.']]]),
            'the start of another worker and a message' => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => ['tool_call_id' => 'fc_1', 'tool_name' => 'pay', 'approval_id' => $alice], 'harness_answers_step' => ['position' => $step]], 'run_other'),
        };
        payStore('user', ['content' => 'Wait.', 'additional_content' => []]);
    });

    whileReadingApprove($way, $alice);
    $own = payTold($this)['call_1'];
    paySession()->send('last');

    $elsewhere = $stored === 'the start of another worker and a message';
    $text = match ($stored) {
        'a message' => WHILE_READING_PASSED,
        'a denial and a message' => 'Stop.',
        'the start of another worker and a message' => 'it may have run',
    };
    expect($happened)->toBe(1)
        ->and($this->paid)->toBe([])
        ->and(whileReadingStored())->toBe(['starts' => $elsewhere ? ['fc_1'] : [], 'results' => $elsewhere ? [] : [$text]])
        ->and($this->told)->toBe($stored === 'a message' ? [[$alice, 'fc_1', WHILE_READING_PASSED]] : [])
        ->and($own)->toContain($text)
        ->and(payTold($this)['call_1'])->toContain($text);
})->with(['stream()', 'streamSteps()', 'send()', 'decide()', 'streamDecision()'])
    ->with(['before the turn reads', 'after the turn read'])
    ->with(['a message', 'a denial and a message', 'the start of another worker and a message'])
    ->with(['no limit' => [false], 'a limit on the cost' => [true]]);

it('starts an approved call once, and stores its start and its result once, when only a system message is stored behind it', function (string $way, string $moment, bool $capped): void {
    whileReadingCapped($capped);
    [$alice] = payAsk();
    $happened = 0;
    whileReading($this, $moment, function () use (&$happened): void {
        $happened++;
        paySession()->thread()->record([new SystemMessage('A note.')]);
    });

    whileReadingApprove($way, $alice);
    $own = payTold($this);
    paySession()->send('last');

    expect($happened)->toBe(1)
        ->and($this->paid)->toBe(['ALICE'])
        ->and(whileReadingStored())->toBe(['starts' => ['fc_1'], 'results' => ['PAID ALICE']])
        ->and($this->told)->toBe([])
        ->and($own)->toBe(['call_1' => 'PAID ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);
})->with(['stream()', 'streamSteps()', 'send()', 'decide()', 'streamDecision()'])
    ->with(['before the turn reads', 'after the turn read'])
    ->with(['no limit' => [false], 'a limit on the cost' => [true]]);

it('stores no new message, and starts no call, when a question was asked and approved while its turn began', function (): void {
    $this->names = [];
    paySession()->send('hello');
    $happened = 0;
    whileReading($this, 'before the turn reads', function () use (&$happened): void {
        $happened++;
        $thread = paySession()->thread();
        $thread->recordForRun([new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1')], [],
            [new ToolApprovalRequest('apr_1', 'fc_1', ToolApprovalRequest::ARGUMENTS_AS_SENT)])], 'run_other', ['pay']);
        $thread->recordDecisions(new ToolResultMessage([], [new ToolApprovalResponse('apr_1', true)]));
    });

    $ended = null;
    try {
        iterator_to_array(paySession()->stream('next', additionalContent: [Image::fromBase64('UE5HQllURVM=', 'image/png')]), false);
    } catch (HasErrorCode $failure) {
        $ended = $failure->code();
    }

    $messages = DB::table('harness_thread_messages')->where('type', 'user')->orderBy('position')->pluck('payload')
        ->map(static fn (string $payload): array => json_decode($payload, true))
        ->map(static fn (array $payload): array => [$payload['content'], count($payload['additional_content'])])->all();
    expect($happened)->toBe(1)
        ->and($ended)->toBe('parked_elsewhere')
        ->and($this->paid)->toBe([])
        ->and(whileReadingStored()['starts'])->toBe([])
        ->and($messages)->toBe([['hello', 0]])
        ->and(payStored())->toBe([['apr_1', true]]);

    // The approval is kept: the next turn runs the call, and no later one does.
    paySession()->send('next');
    expect($this->paid)->toBe(['ALICE']);

    paySession()->send('last');
    expect($this->paid)->toBe(['ALICE'])
        ->and(whileReadingStored())->toBe(['starts' => ['fc_1'], 'results' => ['PAID ALICE']]);
});

it('pays each of two calls at most once, and stores one result for each that has one, when a system message is stored behind them', function (string $way, string $ends): void {
    $this->names = ['ALICE', 'BOB'];
    if ($ends === 'the second payment fails') {
        app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->withoutErrorHandling()->using(function (string $to): string {
            $this->paid[] = $to;

            return $to === 'BOB' ? throw new LogicException('The bank is away.') : "PAID {$to}";
        }));
    }
    [$alice, $bob] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true], [$bob, $ends !== 'the second call is denied']]));
    whileReading($this, 'after the turn read', fn () => paySession()->thread()->record([new SystemMessage('A note.')]));

    $failed = null;
    try {
        foreach ($way === 'stream()' ? paySession()->stream('') : paySession()->streamSteps('') as $event) {
            if ($ends === 'the stream is left at its first result'
                && ($event instanceof ToolResultEvent || ($event instanceof RunStep && $event->type === RunStep::TOOL_RESULT))) {
                break;
            }
        }
    } catch (LogicException $failure) {
        $failed = $failure->getMessage();
    }
    paySession()->send('last');

    $second = match ($ends) {
        'the stream is left at its first result' => 'PAID BOB',
        'the second payment fails' => null,
        'the second call is denied' => 'User denied tool execution',
    };
    $denied = $ends === 'the second call is denied';
    expect($failed)->toBe($second === null ? 'The bank is away.' : null)
        ->and($this->paid)->toBe($denied ? ['ALICE'] : ['ALICE', 'BOB'])
        ->and(whileReadingStored())->toBe(['starts' => $denied ? ['fc_1'] : ['fc_1', 'fc_2'], 'results' => $second === null ? ['PAID ALICE'] : ['PAID ALICE', $second]])
        ->and(payTold($this))->toEqual(['call_1' => 'PAID ALICE', 'call_2' => $second ?? 'Tool call has no stored result, it may have run']);
})->with(['stream()', 'streamSteps()'])
    ->with(['the stream is left at its first result', 'the second payment fails', 'the second call is denied']);

it('keeps what a call returned when the stream is left at its result and another step was stored while it ran', function (): void {
    [$alice] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
    $this->during = fn () => paySession()->thread()->record([
        new AssistantMessage('Looking it up.', [new ToolCall('fc_9', 'look', [], 'call_9')]),
        new ToolResultMessage([new ToolResult('fc_9', 'look', [], 'found', 'call_9')]),
    ]);

    foreach (paySession()->stream('') as $event) {
        if ($event instanceof ToolResultEvent) {
            break;
        }
    }
    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE'])
        ->and(whileReadingStored())->toBe(['starts' => ['fc_1'], 'results' => ['found', 'PAID ALICE']])
        ->and(payTold($this))->toEqual(['call_1' => 'PAID ALICE', 'call_9' => 'found']);
});

it('reports a call as not done that a message stored while the call before it ran keeps from starting', function (): void {
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true], [$bob, true]]));
    $this->during = fn () => paySession()->thread()->record([new UserMessage('Wait.')]);

    $results = array_values(array_filter(iterator_to_array(paySession()->streamSteps(''), false), static fn (RunStep $step): bool => $step->type === RunStep::TOOL_RESULT));

    expect($this->paid)->toBe(['ALICE'])
        ->and(array_map(static fn (RunStep $step): array => [$step->data['toolCallId'], $step->data['ok'], $step->data['result'] ?? $step->data['error']['message']], $results))
        ->toBe([['fc_1', true, 'PAID ALICE'], ['fc_2', false, WHILE_READING_PASSED]])
        ->and(whileReadingStored()['starts'])->toBe(['fc_1'])
        ->and(whileReadingStored()['results'])->toEqualCanonicalizing(['PAID ALICE', WHILE_READING_PASSED])
        ->and(payTold($this))->toEqual(['call_1' => 'PAID ALICE', 'call_2' => WHILE_READING_PASSED])
        ->and($this->told)->toBe([[$bob, 'fc_2', WHILE_READING_PASSED]]);
});

it('does not start an approved call when a message, a reply or a denial is stored right after the turn looked for a reply', function (string $way, string $stored): void {
    [$alice] = payAsk();
    $happened = 0;
    whileReading($this, 'right after the turn looked for a reply', function () use ($alice, $stored, &$happened): void {
        $happened++;
        match ($stored) {
            'a message' => payStore('user', ['content' => 'Wait.', 'additional_content' => []]),
            'a reply' => payStore('assistant', ['content' => 'We wait.', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []], 'run_other'),
            'a denial' => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => false, 'reason' => 'Stop.']]]),
        };
    });

    whileReadingApprove($way, $alice);
    $own = payTold($this)['call_1'];
    paySession()->send('last');

    $text = $stored === 'a denial' ? 'Stop.' : WHILE_READING_PASSED;
    expect($happened)->toBe(1)
        ->and($this->paid)->toBe([])
        ->and(whileReadingStored())->toBe(['starts' => [], 'results' => [$text]])
        ->and($this->told)->toBe($stored === 'a denial' ? [] : [[$alice, 'fc_1', WHILE_READING_PASSED]])
        // A turn that finds the reply says what core says. The next one stores what became of the call.
        ->and($own)->toBe($stored === 'a reply' ? 'Tool call has no stored result, it may have run' : $text)
        ->and(payTold($this)['call_1'])->toBe($text);
})->with(['stream()', 'streamSteps()', 'send()', 'decide()', 'streamDecision()'])
    ->with(['a message', 'a reply', 'a denial']);

it('gives a call that may have run a code of its own in the steps, and no other call', function (string $way, string $what): void {
    whileReadingCapped($way === 'streamSteps() with a limit on the cost');
    if ($way === 'streamSteps() with a limit on the time') {
        config()->set('prism-harness.agent.max_seconds', 60);
        app()->forgetInstance(AgentRuntime::class);
    }
    $mayHaveRun = 'Tool call has no stored result, it may have run';
    if ($what === 'its tool fails with that text' || $what === 'its tool returns that text') {
        app(ToolRegistry::class)->register((new Tool)->as('pay')->for('Pay.')->withStringParameter('to', 'Who')->failed(static fn (): string => $mayHaveRun)->using(function (string $to) use ($what, $mayHaveRun): string {
            $this->paid[] = $to;

            return $what === 'its tool fails with that text' ? throw new LogicException('The bank is away.') : $mayHaveRun;
        }));
    }
    if ($what === 'a policy refuses it') {
        Gate::define(ToolAuthorizer::CALL_ABILITY, static fn (?Participant $user): bool => false);
    }
    [$alice] = payAsk();
    $step = paySession()->thread()->pausedStepPosition();
    whileReading($this, 'after the turn read', function () use ($alice, $step, $what): void {
        match ($what) {
            'another worker started it' => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => ['tool_call_id' => 'fc_1', 'tool_name' => 'pay', 'approval_id' => $alice], 'harness_answers_step' => ['position' => $step]], 'run_other'),
            'a message followed' => payStore('user', ['content' => 'Wait.', 'additional_content' => []]),
            'a person denied it' => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => false, 'reason' => 'Stop.']]]),
            default => null,
        };
    });

    if ($way !== 'streamDecision()') {
        payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
    }
    $steps = iterator_to_array($way === 'streamDecision()' ? paySession()->streamDecision([new ToolApprovalResponse($alice, true)]) : paySession()->streamSteps(''), false);
    $told = array_values(array_map(static fn (RunStep $one): array => [$one->data['ok'], $one->data['refused'], $one->data['error']['code'] ?? null],
        array_filter($steps, static fn (RunStep $one): bool => $one->type === RunStep::TOOL_RESULT)));

    expect($told)->toBe([match ($what) {
        'another worker started it' => [false, false, 'tool_outcome_unknown'],
        'a message followed', 'its tool fails with that text' => [false, false, 'tool_failed'],
        'a person denied it' => [false, true, 'approval_denied'],
        'a policy refuses it' => [false, true, 'tool_call_refused'],
        'its tool returns that text' => [true, false, null],
    }])->and($this->paid)->toBe(str_starts_with($what, 'its tool') ? ['ALICE'] : []);
})->with(['streamSteps()', 'streamSteps() with a limit on the cost', 'streamSteps() with a limit on the time', 'streamDecision()'])
    ->with(['another worker started it', 'a message followed', 'a person denied it', 'a policy refuses it', 'its tool fails with that text', 'its tool returns that text']);

it('knows each text that says a call may have run, also where a person denied the call', function (string $text, array $expected): void {
    $tagger = new RunStepTagger(null, buffered: true);
    $tagger->history(static fn (): array => [
        new AssistantMessage('', [new ToolCall('fc_1', 'pay', [], 'call_1')], [], [new ToolApprovalRequest('apr_1', 'fc_1')]),
        new ToolResultMessage([], [new ToolApprovalResponse('apr_1', false, 'Not today.')]),
    ]);
    $tagger->observe(new ToolResultEvent('evt_1', time(), new ToolResult('fc_1', 'pay', [], $text, 'call_1'), 'msg_1', false, $text));
    $data = $tagger->drain()[0]->data;

    expect([$data['ok'], $data['refused'], $data['error']['code'], $data['error']['message']])->toBe([...$expected, $text]);
})->with([
    'no result is stored' => ['Tool call has no stored result, it may have run', [false, false, 'tool_outcome_unknown']],
    'with the reason of the denial' => ['Tool call has no stored result, it may have run. Not today.', [false, false, 'tool_outcome_unknown']],
    'as earlier versions wrote it' => ['Tool call was interrupted, it may have run', [false, false, 'tool_outcome_unknown']],
    'the reason alone' => ['Not today.', [false, true, 'approval_denied']],
]);

/** @return list<array{0: string, 1: bool, 2: ?string, 3: mixed}> of each result: its call, whether it was refused, its code and its text */
function whileReadingSteps(iterable $steps): array
{
    $told = [];
    foreach ($steps as $step) {
        if ($step->type === RunStep::TOOL_RESULT) {
            $told[] = [$step->data['toolCallId'], $step->data['refused'], $step->data['error']['code'] ?? null, $step->data['error']['message'] ?? $step->data['result']];
        }
    }

    return $told;
}

it('tells a listener and the stream that a call held right before its start failed', function (string $way, string $what): void {
    config()->set('prism.telemetry.enabled', true);
    [$alice] = payAsk();
    $step = paySession()->thread()->pausedStepPosition();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
    whileReading($this, 'after the turn read', fn () => match ($what) {
        'a message followed' => payStore('user', ['content' => 'Wait.', 'additional_content' => []]),
        'a person denied it' => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => false, 'reason' => 'Stop.']]]),
        'another worker started it' => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => ['tool_call_id' => 'fc_1', 'tool_name' => 'pay', 'approval_id' => $alice], 'harness_answers_step' => ['position' => $step]], 'run_other'),
    });
    $invoked = [];
    Event::listen(ToolInvoked::class, function (ToolInvoked $event) use (&$invoked): void {
        $invoked[] = [$event->toolCallId, $event->failed];
    });

    $results = [];
    if ($way === 'send()') {
        paySession()->send('');
    } else {
        foreach (paySession()->stream('') as $event) {
            if ($event instanceof ToolResultEvent) {
                $results[] = [$event->toolResult->toolCallId, $event->success, $event->error];
            }
        }
    }

    $text = match ($what) {
        'a message followed' => WHILE_READING_PASSED,
        'a person denied it' => 'Stop.',
        'another worker started it' => 'Tool call has no stored result, it may have run',
    };
    // When a message followed, the harness ends the call itself, before a
    // generation begins: ApprovalNotCarriedOut tells it, not ToolInvoked.
    expect($this->paid)->toBe([])
        ->and($invoked)->toBe($what === 'a message followed' ? [] : [['fc_1', true]])
        ->and($this->told)->toBe($what === 'a message followed' ? [[$alice, 'fc_1', WHILE_READING_PASSED]] : [])
        ->and($results)->toBe($way === 'send()' ? [] : [['fc_1', false, $text]]);
})->with(['send()', 'stream()'])->with(['a message followed', 'a person denied it', 'another worker started it']);

it('says in the steps that a call may have run when a reply is stored right after the turn looked for one, and stores in the next turn that it was not run', function (string $way): void {
    [$alice] = payAsk();
    whileReading($this, 'right after the turn looked for a reply', fn () => payStore('assistant', ['content' => 'We wait.', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []], 'run_other'));
    if ($way === 'streamSteps()') {
        payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
    }

    $told = whileReadingSteps($way === 'streamSteps()' ? paySession()->streamSteps('') : paySession()->streamDecision([new ToolApprovalResponse($alice, true)]));
    $after = whileReadingStored();
    paySession()->send('last');

    expect($told)->toBe([['fc_1', false, 'tool_outcome_unknown', 'Tool call has no stored result, it may have run']])
        ->and($after)->toBe(['starts' => [], 'results' => []])
        ->and(whileReadingStored())->toBe(['starts' => [], 'results' => [WHILE_READING_PASSED]])
        ->and($this->paid)->toBe([]);
})->with(['streamSteps()', 'streamDecision()']);

it('says in the steps that a call may have run, with the reason, when a person denies it after an earlier version stored a yes', function (): void {
    [$alice] = payAsk();
    foreach (DB::table('harness_thread_messages')->get(['id', 'payload']) as $row) {
        $payload = json_decode((string) $row->payload, true);
        unset($payload['harness_records_starts']);
        DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
    }
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => true, 'reason' => null]]]);

    $told = whileReadingSteps(paySession()->streamDecision([new ToolApprovalResponse($alice, false, 'Not today.')]));

    expect($told)->toBe([['fc_1', false, 'tool_outcome_unknown', 'Tool call has no stored result, it may have run. Not today.']])
        ->and($this->paid)->toBe([]);
});

it('says that a person denied a call when the denial is stored after the call before it failed', function (): void {
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true], [$bob, true]]));
    $this->during = fn () => throw new LogicException('The bank is away.');

    $told = [];
    foreach (paySession()->streamSteps('') as $step) {
        if ($step->type === RunStep::TOOL_RESULT && $told === []) {
            payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $bob, 'approved' => false, 'reason' => 'Stop.']]]);
        }
        $told = [...$told, ...array_map(static fn (array $one): array => array_slice($one, 0, 3), whileReadingSteps([$step]))];
    }

    expect($told)->toBe([['fc_1', false, 'tool_failed'], ['fc_2', true, 'approval_denied']])
        ->and($this->paid)->toBe(['ALICE']);
});

it('says that a call failed, not that it was refused, when a person denies it while its tool runs and the tool then fails', function (): void {
    [$alice] = payAsk();
    payWhileHeld(fn () => payAnswer('decide()', [[$alice, true]]));
    $this->during = function () use ($alice): void {
        payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => false, 'reason' => 'Stop.']]]);
        throw new LogicException('The bank is away.');
    };

    $told = array_map(static fn (array $one): array => array_slice($one, 0, 3), whileReadingSteps(paySession()->streamSteps('')));

    expect($told)->toBe([['fc_1', false, 'tool_failed']])
        ->and($this->paid)->toBe(['ALICE']);
});
