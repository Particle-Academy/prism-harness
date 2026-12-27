<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Context\CompactionOutcome;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\ApprovedTools;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';

// Right before an approved call runs, the harness records that it starts. A
// call whose start is refused, for whatever reason, does not run, and no
// start is stored for it. Every row goes in where an application does, and
// reads what was paid, what is stored and what the next request holds.

const START_PASSED = 'Tool call was not run because a message followed its approval';

beforeEach(function (): void {
    paySetUp($this);
    $this->names = ['ALICE'];
    $this->told = [];
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event): void {
        $this->told[] = [$event->approvalId, $event->toolCallId, $event->result];
    });
});

/** Let `$do` happen once, after a run read the conversation and before it starts a call. */
function startMeanwhile(Closure $do): void
{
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

/** Approve the call and let a run come to it. */
function startApproved(string $way, string $approval): void
{
    if ($way === 'decide()' || $way === 'streamDecision()') {
        payAnswer($way, [[$approval, true]]);

        return;
    }
    // Stored while another request holds the session, and carried out by the next one.
    payWhileHeld(fn () => payAnswer('decide()', [[$approval, true]]));
    match ($way) {
        'send()' => paySession()->send(''),
        'stream()' => iterator_to_array(paySession()->stream(''), false),
        'streamSteps()' => iterator_to_array(paySession()->streamSteps(''), false),
    };
}

/** @return array{starts: list<string>, results: list<string>} what is stored for the call */
function startStored(): array
{
    $payloads = DB::table('harness_thread_messages')->orderBy('position')->pluck('payload')->map(static fn (string $payload): array => json_decode($payload, true));

    return [
        'starts' => $payloads->map(static fn (array $payload): ?string => $payload['harness_started']['tool_call_id'] ?? null)->filter()->values()->all(),
        'results' => $payloads->flatMap(static fn (array $payload): array => array_column($payload['tool_results'] ?? [], 'result'))->all(),
    ];
}

dataset('start ways', ['send()', 'stream()', 'decide()', 'streamSteps()', 'streamDecision()']);

it('does not start a call when a message was stored before its start', function (string $way): void {
    [$alice] = payAsk();
    startMeanwhile(fn () => paySession()->thread()->record([new UserMessage('Stop.')]));

    startApproved($way, $alice);

    expect($this->paid)->toBe([])
        ->and(startStored())->toBe(['starts' => [], 'results' => [START_PASSED]])
        ->and($this->told)->toBe([[$alice, 'fc_1', START_PASSED]]);

    paySession()->send('last');

    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => START_PASSED])
        ->and(startStored())->toBe(['starts' => [], 'results' => [START_PASSED]])
        ->and($this->told)->toHaveCount(1);
})->with('start ways');

it('starts the call once when nothing was stored before its start, stores its result once and sends it with the next request', function (string $way): void {
    [$alice] = payAsk();
    startMeanwhile(fn () => null);

    startApproved($way, $alice);

    expect($this->paid)->toBe(['ALICE'])
        ->and(startStored())->toBe(['starts' => ['fc_1'], 'results' => ['PAID ALICE']])
        ->and($this->told)->toBe([]);

    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE'])
        ->and(startStored())->toBe(['starts' => ['fc_1'], 'results' => ['PAID ALICE']]);
})->with('start ways');

it('does not start a call that was denied, or that another worker started, before its start', function (string $way, string $meanwhile): void {
    [$alice] = payAsk();
    $step = paySession()->thread()->pausedStepPosition();
    startMeanwhile(fn () => $meanwhile === 'a denial'
        ? payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => false, 'reason' => 'Stop.']]])
        : payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [], 'harness_started' => ['tool_call_id' => 'fc_1', 'tool_name' => 'pay', 'approval_id' => $alice], 'harness_answers_step' => ['position' => $step]], 'run_other'));

    startApproved($way, $alice);
    paySession()->send('last');

    expect($this->paid)->toBe([])
        ->and(startStored()['starts'])->toBe($meanwhile === 'a denial' ? [] : ['fc_1'])
        ->and($this->told)->toBe([]);
})->with('start ways')->with(['a denial', 'another worker']);

it('does not start a call when the step the run answers is not known', function (): void {
    payAsk();
    // No run holds the session here, so none answers a step.
    $start = (new ReflectionMethod(AgentRuntime::class, 'starter'))->invoke(app(AgentRuntime::class), paySession(), 'run_1', null);

    expect($start(new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1')))->toBe(ApprovedTools::NOT_OPEN)
        ->and(startStored()['starts'])->toBe([])
        ->and($this->paid)->toBe([]);
});
