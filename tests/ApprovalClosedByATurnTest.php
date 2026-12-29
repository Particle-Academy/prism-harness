<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';

// The turn that starts closes a waiting call, and a decision after it is
// refused. A turn refused at its start closes none.

const CLOSED_MAY_HAVE_RUN = 'Tool call has no stored result, it may have run';

beforeEach(function (): void {
    paySetUp($this);
    $this->told = [];
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event): void {
        $this->told[] = [$event->approvalId, $event->toolCallId, $event->result];
    });
});

/**
 * Two questions and a yes to each, as `$by` leaves them. @return list<string> the approval ids
 */
function closedStored(object $test, string $by): array
{
    if ($by === 'an application with record()') {
        $test->names = [];
        paySession()->thread()->record([
            new UserMessage('go'),
            new AssistantMessage('', [new ToolCall('fc_1', 'pay', ['to' => 'ALICE'], 'call_1'), new ToolCall('fc_2', 'pay', ['to' => 'BOB'], 'call_2')], [],
                [new ToolApprovalRequest('apr_1', 'fc_1'), new ToolApprovalRequest('apr_2', 'fc_2')]),
            new ToolResultMessage(toolApprovalResponses: [new ToolApprovalResponse('apr_1', true), new ToolApprovalResponse('apr_2', true)]),
        ]);

        return ['apr_1', 'apr_2'];
    }
    $ids = payAsk();
    foreach (DB::table('harness_thread_messages')->get(['id', 'payload']) as $row) {
        $payload = json_decode((string) $row->payload, true);
        unset($payload['harness_records_starts']);
        DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload)]);
    }
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => array_map(static fn (string $id): array => ['approval_id' => $id, 'approved' => true, 'reason' => null], $ids)]);

    return $ids;
}

dataset('closed by', ['an earlier version', 'an application with record()']);

it('closes the other call when only one of two approvals is given again', function (string $by, string $way): void {
    [$alice, $bob] = closedStored($this, $by);

    expect(payAnswer($way, [[$alice, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE'])
        ->and($this->told)->toBe([[$bob, 'fc_2', CLOSED_MAY_HAVE_RUN]])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => CLOSED_MAY_HAVE_RUN]);

    $late = payAnswer($way, [[$bob, true]]);

    expect($late)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($late->notRecorded)->toEqual([$bob => 'call_answered']);

    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE'])
        ->and($this->told)->toHaveCount(1);
})->with('closed by')->with(['decide()', 'streamDecision()']);

it('closes the other question when one of two is answered', function (string $way, bool $approved): void {
    [$alice, $bob] = payAsk();
    if ($way === 'approve()') {
        paySession()->approve($alice, $approved);
    } else {
        expect(payAnswer($way, [[$alice, $approved]]))->toBeNull();
    }
    $paid = $approved ? ['ALICE'] : [];

    expect($this->paid)->toBe($paid)
        ->and($this->requests)->toHaveCount(2)
        ->and(payTold($this)['call_2'])->toBe('No approval response provided');

    $late = payAnswer('decide()', [[$bob, true]]);

    expect($late)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($late->notRecorded)->toEqual([$bob => 'call_answered'])
        ->and(payStored())->toBe([[$alice, $approved]]);

    paySession()->send('last');

    expect($this->paid)->toBe($paid)
        ->and(payTold($this)['call_2'])->toBe('No approval response provided');
})->with(['approve()', 'decide()', 'streamDecision()'])->with(['an approval' => [true], 'a denial' => [false]]);

it('leaves such a call open when the turn is refused at its start, and an approval given again then runs it once', function (string $by, string $form): void {
    $ids = closedStored($this, $by);
    $rows = DB::table('harness_thread_messages')->count();
    $requests = count($this->requests);
    $run = RunContext::root('refused', new RunBudget(maxSteps: 6, maxCostUsd: $form === 'with a cap' ? 5.0 : null, maxOutputTokensPerCall: 1000),
        ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
    $run->ledger->cancel('stopped');
    $once = [[$ids[0], 'fc_1', CLOSED_MAY_HAVE_RUN], [$ids[1], 'fc_2', CLOSED_MAY_HAVE_RUN]];

    expect(fn () => paySession()->send('next', context: $run))->toThrow(RunNotPermitted::class)
        ->and($this->told)->toBe($once)
        ->and(DB::table('harness_thread_messages')->count())->toBe($rows)
        ->and($this->requests)->toHaveCount($requests)
        ->and($this->paid)->toBe([]);

    expect(payAnswer('decide()', [[$ids[0], true], [$ids[1], true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE', 'BOB']);

    paySession()->send('last');

    expect($this->paid)->toBe(['ALICE', 'BOB'])
        ->and($this->told)->toBe($once);
})->with('closed by')->with(['with a cap', 'without a cap']);

it('refuses an approval after a turn whose cap could not be checked', function (string $form, string $lacks): void {
    config()->set('prism-harness.pricing', []);
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    $run = RunContext::root('refused', new RunBudget(maxSteps: 6, maxCostUsd: 5.0, maxOutputTokensPerCall: $lacks === 'an output limit' ? null : 1000),
        $lacks === 'a price' ? [] : ['openai' => ['gpt-4o' => ['inputPerMTok' => 2.5, 'outputPerMTok' => 10.0, 'toolOverheadTokens' => 300]]]);
    $refused = null;
    try {
        match ($form) {
            'send()' => paySession()->send('next', context: $run),
            'sendStructured()' => paySession()->sendStructured('next', new ObjectSchema('doc', 'Doc', [new StringSchema('title', 'Title')], ['title']), context: $run),
            'stream()' => iterator_to_array(paySession()->stream('next', context: $run), false),
        };
    } catch (RunNotPermitted $thrown) {
        $refused = $thrown;
    }

    expect($refused?->code())->toBe($lacks === 'a price' ? 'budget_unpriced' : 'budget_unbounded_output');

    $late = payAnswer('decide()', [[$alice, true]]);

    expect($late)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($late->notRecorded)->toEqual([$alice => 'call_answered'])
        ->and(payStored())->toBe([])
        ->and($this->requests)->toHaveCount(1);

    paySession()->send('last');

    expect(payTold($this))->toBe(['call_1' => 'No approval response provided'])
        ->and($this->paid)->toBe([]);
})->with(['send()', 'sendStructured()', 'stream()'])->with(['a price', 'an output limit']);
