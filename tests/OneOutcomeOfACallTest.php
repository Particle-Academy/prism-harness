<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';

// A stored step can carry an earlier step's call again: the same id, tool and
// arguments, under the same approval or with no question at all. That is one
// call, and it has one outcome. When it may have run, nothing says that it
// was not run.

const ONE_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';
const ONE_REPLACED = 'Tool call was not run because a later step replaced it';
const ONE_REUSED = 'Tool call was not run because its step reuses an id of an earlier step\'s call';

beforeEach(function (): void {
    paySetUp($this);
    $this->names = [];
    $this->told = [];
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event): void {
        $this->told[] = [$event->approvalId, $event->toolCallId, $event->result];
    });
});

/** A step with the call to pay ALICE, asked for under `$approval` or not asked for. */
function oneStep(?string $approval, string|array $arguments = '{"to":"ALICE"}'): void
{
    payStore('assistant', ['content' => '', 'additional_content' => [], 'harness_records_starts' => true,
        'tool_calls' => [['id' => 'fc_1', 'name' => 'pay', 'arguments' => $arguments, 'result_id' => 'call_1', 'reasoning_id' => null, 'reasoning_summary' => null]],
        'tool_approval_requests' => $approval === null ? [] : [['approval_id' => $approval, 'tool_call_id' => 'fc_1']]]);
}

function oneResult(string $text): void
{
    payStore('tool_result', ['tool_results' => [['tool_call_id' => 'fc_1', 'tool_name' => 'pay', 'args' => ['to' => 'ALICE'], 'result' => $text, 'tool_call_result_id' => 'call_1', 'artifacts' => []]], 'tool_approval_responses' => []]);
}

/** A step that asked under apr_1, and the yes a person gave. */
function oneApproved(): void
{
    payStore('user', ['content' => 'go', 'additional_content' => []]);
    oneStep('apr_1');
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => 'apr_1', 'approved' => true, 'reason' => null]], 'harness_records_starts' => true]);
}

/** @return list<string> every stored outcome of the call, in order */
function oneStored(): array
{
    return DB::table('harness_thread_messages')->where('type', 'tool_result')->orderBy('position')->pluck('payload')
        ->flatMap(static fn (string $payload): array => array_column(json_decode($payload, true)['tool_results'], 'result'))->all();
}

function oneTurn(string $way, string $prompt): void
{
    match ($way) {
        'send()' => paySession()->send($prompt),
        'stream()' => iterator_to_array(paySession()->stream($prompt), false),
        'recoverRepeatedIdSteps()' => app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread()),
    };
}

dataset('one outcome ways', ['send()', 'stream()', 'recoverRepeatedIdSteps()']);

it('stores one outcome for a call a later step carries again, and runs it no more', function (array $copies, string $text, string $way): void {
    oneApproved();
    foreach ($copies as $approval) {
        oneStep($approval, ['to' => 'ALICE']);
    }

    oneTurn($way, 'next');

    expect($this->paid)->toBe([])
        ->and(oneStored())->toBe([$text])
        ->and($this->told)->toBe([['apr_1', 'fc_1', $text]]);

    // Later turns add no outcome, run nothing and tell the model the same.
    oneTurn($way, 'Go on.');
    paySession()->send('And now?');

    expect($this->paid)->toBe([])
        ->and(oneStored())->toBe([$text])
        ->and($this->told)->toBe([['apr_1', 'fc_1', $text]])
        ->and(payTold($this))->toBe(['call_1' => $text]);
})->with([
    'under the same approval' => [['apr_1'], ONE_REPLACED],
    'with no question' => [[null], ONE_MAY_HAVE_RUN],
    'twice, the second time with no question' => [['apr_1', null], ONE_MAY_HAVE_RUN],
])->with('one outcome ways');

it('stores no second outcome for a call that has a result when a later step carries it again under its approval', function (string $way): void {
    oneApproved();
    oneResult('PAID ALICE');
    oneStep('apr_1');

    oneTurn($way, 'next');
    paySession()->send('Go on.');

    expect($this->paid)->toBe([])
        ->and(oneStored())->toBe(['PAID ALICE'])
        ->and($this->told)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);
})->with('one outcome ways');

it('never says that a call was not run when it is stored that the call may have run', function (string $way): void {
    oneApproved();
    oneStep(null);
    oneResult(ONE_MAY_HAVE_RUN);

    oneTurn($way, 'next');
    paySession()->send('Go on.');

    expect($this->paid)->toBe([])
        ->and(array_values(array_unique(oneStored())))->toBe([ONE_MAY_HAVE_RUN])
        ->and(payTold($this))->toBe(['call_1' => ONE_MAY_HAVE_RUN]);
})->with('one outcome ways');

it('keeps the outcome of a later call that was asked about for itself', function (): void {
    oneApproved();
    oneStep('apr_2');

    paySession()->send('next');
    paySession()->send('Go on.');

    expect($this->paid)->toBe([])
        ->and(oneStored())->toBe([ONE_REUSED, ONE_REPLACED])
        ->and(payTold($this))->toBe(['call_1' => ONE_REPLACED]);
});

it('keeps two equal results of two calls', function (): void {
    oneApproved();
    oneResult('PAID ALICE');
    oneStep('apr_2');
    oneResult('PAID ALICE');

    paySession()->send('next');

    expect($this->paid)->toBe([])
        ->and(oneStored())->toBe(['PAID ALICE', 'PAID ALICE']);
});

it('stores once that a person denied a call of the application\'s step whose tool takes no approval', function (bool $beside, string $way): void {
    $looked = 0;
    app(ToolRegistry::class)->register((new Tool)->as('look')->for('Look.')->withStringParameter('at', 'What')->using(function (string $at) use (&$looked): string {
        $looked++;

        return "SAW {$at}";
    }));
    config()->set('prism-harness.agent.modes.chat.tools', ['pay', 'look']);
    app()->forgetInstance(ModeRegistry::class);
    paySession()->thread()->record([
        new UserMessage('go'),
        new AssistantMessage('', [new ToolCall('fc_1', 'look', ['at' => 'x'], 'call_1'), ...($beside ? [new ToolCall('fc_2', 'pay', ['to' => 'ALICE'], 'call_2')] : [])], [],
            [new ToolApprovalRequest('apr_1', 'fc_1'), ...($beside ? [new ToolApprovalRequest('apr_2', 'fc_2')] : [])]),
    ]);

    $told = payAnswer($way, [['apr_1', false], ...($beside ? [['apr_2', true]] : [])]);
    $first = payTold($this);
    paySession()->send('Go on.');

    $outcomes = ['call_1' => 'User denied tool execution', ...($beside ? ['call_2' => 'PAID ALICE'] : [])];
    expect($told)->toBeNull()
        ->and($looked)->toBe(0)
        ->and($this->paid)->toBe($beside ? ['ALICE'] : [])
        ->and(oneStored())->toBe(array_values($outcomes))
        ->and($first)->toBe($outcomes)
        ->and(payTold($this))->toBe($outcomes);
})->with(['alone' => [false], 'beside an approved call' => [true]])->with(['decide()', 'streamDecision()']);
