<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Events\StepMarkedUnreplayable;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;

require_once __DIR__.'/Support/AskedPayments.php';

// A stored step that cannot be sent again is marked and left out, and its
// calls end. The application is told once of each of them that a person had
// approved and that had no result. The rows are stored as they lie in the
// table, by this version (which marks them) or by an earlier one.

const MARKED_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';
const MARKED_REPEATED = 'Tool call was not run because another call in this step has the same id';
const MARKED_REUSED = 'Tool call was not run because its step reuses an id of an earlier step\'s call';
const MARKED_REPLACED = 'Tool call was not run because a later step replaced it';
const MARKED_RECOVERED = 'Tool call was not run because its step cannot be replayed: two of its calls shared an id';
const MARKED_RECOVERED_REUSED = 'Tool call was not run because its step cannot be replayed: it reuses an id of an earlier step\'s call';

beforeEach(function (): void {
    paySetUp($this);
    $this->names = [];
    $this->told = [];
    $this->runs = [];
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event): void {
        $this->told[] = [$event->sessionKey, $event->approvalId, $event->toolCallId, $event->result];
        $this->runs[] = $event->runId;
    });
});

/** @param list<string> $ids the item id of each call, all with the call id `$callId` @param list<string> $approvals */
function markedStep(string $callId, array $ids, array $approvals, bool $records): void
{
    $names = ['ALICE', 'BOB'];
    payStore('assistant', [
        'content' => '',
        'tool_calls' => array_map(static fn (string $id, int $i): array => ['id' => $id, 'name' => 'pay', 'arguments' => json_encode(['to' => $names[$i]]), 'result_id' => $callId, 'reasoning_id' => null, 'reasoning_summary' => null], $ids, array_keys($ids)),
        'additional_content' => [],
        'tool_approval_requests' => array_map(static fn (string $approval, string $id): array => ['approval_id' => $approval, 'tool_call_id' => $id], $approvals, array_slice($ids, 0, count($approvals))),
        ...($records ? ['harness_records_starts' => true] : []),
    ]);
}

function markedResult(string $id, string $callId, string $to, string $result): void
{
    payStore('tool_result', ['tool_results' => [['tool_call_id' => $id, 'tool_name' => 'pay', 'args' => ['to' => $to], 'result' => $result, 'tool_call_result_id' => $callId, 'artifacts' => []]], 'tool_approval_responses' => []]);
}

/** @param array<string, bool> $answers */
function markedAnswers(array $answers, bool $records): void
{
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => array_map(static fn (string $id, bool $yes): array => ['approval_id' => $id, 'approved' => $yes, 'reason' => null], array_keys($answers), $answers),
        ...($records ? ['harness_records_starts' => true] : [])]);
}

/** A step whose two calls share their ids, or one whose call takes the id of an earlier step's call. @return list<string> its approvals */
function markedStored(string $form, bool $records): array
{
    payStore('user', ['content' => 'go', 'additional_content' => []]);
    if ($form === 'two calls share an id') {
        markedStep('call_1', ['fc_1', 'fc_1'], ['apr_1', 'apr_2'], $records);

        return ['apr_1', 'apr_2'];
    }
    markedStep('call_1', ['fc_1'], [], $records);
    markedResult('fc_1', 'call_1', 'ALICE', 'PAID BEFORE');
    markedStep('call_1', ['fc_1'], ['apr_1'], $records);

    return ['apr_1'];
}

function markedTurn(string $way, string $prompt): void
{
    match ($way) {
        'send()' => paySession()->send($prompt),
        'stream()' => iterator_to_array(paySession()->stream($prompt), false),
        'recoverRepeatedIdSteps()' => app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread()),
    };
}

dataset('marked forms', ['two calls share an id', 'a call takes an earlier id']);
dataset('marked ways', ['send()', 'stream()', 'recoverRepeatedIdSteps()']);

it('tells the application once of each approved call of a step it marks', function (string $form, string $way, bool $records): void {
    $approvals = markedStored($form, $records);
    markedAnswers(array_fill_keys($approvals, true), $records);
    $shared = $form === 'two calls share an id';
    $text = match (true) {
        ! $records => MARKED_MAY_HAVE_RUN,
        $way === 'recoverRepeatedIdSteps()' => $shared ? MARKED_RECOVERED : MARKED_RECOVERED_REUSED,
        default => $shared ? MARKED_REPEATED : MARKED_REUSED,
    };
    $key = paySession()->key();
    $once = array_map(static fn (string $approval): array => [$key, $approval, 'fc_1', $text], $approvals);
    // What is stored when the application is told.
    $stored = [];
    Event::listen(ApprovalNotCarriedOut::class, function () use (&$stored): void {
        $stored[] = DB::table('harness_thread_messages')->where('type', 'tool_result')->pluck('payload')
            ->flatMap(static fn (string $payload): array => array_column(json_decode($payload, true)['tool_results'], 'result'))->all();
    });

    markedTurn($way, 'next');

    expect($this->told)->toBe($once)
        ->and(array_filter($stored, static fn (array $results): bool => ! in_array($text, $results, true)))->toBe([])
        ->and(array_filter($this->runs, is_string(...)))->toHaveCount($way === 'recoverRepeatedIdSteps()' ? 0 : count($once))
        ->and($this->paid)->toBe([]);

    // Neither a later turn nor another recovery tells it again.
    markedTurn($way, 'Go on.');
    paySession()->send('And now?');
    markedTurn('recoverRepeatedIdSteps()', '');

    expect($this->told)->toBe($once)
        ->and($this->paid)->toBe([]);
})->with('marked forms')->with('marked ways')->with(['stored by this version' => [true], 'stored by an earlier version' => [false]]);

it('does not tell of a denied call, or of one nobody answered', function (array $answers, array $expected, string $way): void {
    markedStored('two calls share an id', true);
    $answers === [] ?: markedAnswers($answers, true);

    markedTurn($way, 'next');

    expect(array_column($this->told, 1))->toBe($expected)
        ->and($this->paid)->toBe([]);
})->with([
    'the first denied, the second approved' => [['apr_1' => false, 'apr_2' => true], ['apr_2']],
    'both denied' => [['apr_1' => false, 'apr_2' => false], []],
    'the first approved, the second denied' => [['apr_1' => true, 'apr_2' => false], ['apr_1']],
    'nobody answered' => [[], []],
])->with('marked ways');

it('does not tell of an approved call that has a result', function (string $form, string $way): void {
    $approvals = markedStored($form, true);
    markedAnswers(array_fill_keys($approvals, true), true);
    markedResult('fc_1', 'call_1', 'ALICE', 'PAID ALICE');

    markedTurn($way, 'next');

    // Of two calls that share an id the second one has none.
    expect(array_column($this->told, 1))->toBe($form === 'two calls share an id' ? ['apr_2'] : [])
        ->and($this->paid)->toBe([]);
})->with('marked forms')->with('marked ways');

it('tells of the approved call of an earlier step that ends with the marked one', function (string $way): void {
    payStore('user', ['content' => 'go', 'additional_content' => []]);
    markedStep('call_1', ['fc_1'], ['apr_1'], true);
    markedAnswers(['apr_1' => true], true);
    markedStep('call_2', ['fc_2', 'fc_2'], [], true);

    markedTurn($way, 'next');
    markedTurn($way, 'Go on.');

    expect($this->told)->toBe([[paySession()->key(), 'apr_1', 'fc_1', MARKED_REPLACED]])
        ->and($this->paid)->toBe([]);
})->with('marked ways');

it('tells nothing in a dry run', function (): void {
    markedAnswers(array_fill_keys(markedStored('two calls share an id', true), true), true);

    app(PrismHarness::class)->recoverRepeatedIdSteps(paySession()->thread(), dryRun: true);

    expect($this->told)->toBe([]);
});

it('tells again of an approval an earlier turn told of only in a recovery', function (string $way, int $times): void {
    markedStored('a call takes an earlier id', false);
    markedAnswers(['apr_1' => true], false);
    // On this format both steps can be sent. The turn is refused at its start.
    config()->set('prism-harness.agent.provider', 'gemini');
    $run = RunContext::root('refused', new RunBudget(5));
    $run->ledger->cancel();
    expect(static fn () => paySession()->send('', context: $run))->toThrow(RunNotPermitted::class);
    $once = [[paySession()->key(), 'apr_1', 'fc_1', MARKED_MAY_HAVE_RUN]];
    expect($this->told)->toBe($once);

    config()->set('prism-harness.agent.provider', 'openai');
    $marked = 0;
    Event::listen(StepMarkedUnreplayable::class, function () use (&$marked): void {
        $marked++;
    });
    markedTurn($way, 'next');

    expect($marked)->toBe(1)
        ->and($this->told)->toBe(array_merge(...array_fill(0, $times, $once)))
        ->and($this->paid)->toBe([]);
})->with(['a later turn' => ['send()', 1], 'a recovery' => ['recoverRepeatedIdSteps()', 2]]);

it('ends the turn with the error of a listener, whatever the application is told of', function (string $form): void {
    if ($form === 'an approval to give again') {
        payStore('user', ['content' => 'go', 'additional_content' => []]);
        markedStep('call_1', ['fc_1'], ['apr_1'], false);
    } else {
        markedStored('a call takes an earlier id', true);
    }
    markedAnswers(['apr_1' => true], $form === 'a marked step');
    $throws = true;
    Event::listen(ApprovalNotCarriedOut::class, function () use (&$throws): void {
        if ($throws) {
            throw new RuntimeException('The listener failed.');
        }
    });

    expect(static fn () => paySession()->send('next'))->toThrow(RuntimeException::class, 'The listener failed.')
        ->and($this->told)->toHaveCount(1)
        ->and($this->requests)->toBe([])
        ->and($this->paid)->toBe([])
        ->and(paySession()->run()['status'] ?? null)->toBe('failed');

    $throws = false;
    paySession()->send('next');

    expect($this->requests)->toHaveCount(1)
        ->and($this->paid)->toBe([]);
})->with(['a marked step', 'an approval to give again']);
