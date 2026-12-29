<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Context\Budget\AskOnly;
use Prism\Harness\Context\KeepRecentTurns;
use Prism\Harness\Context\SummarisingCompaction;
use Prism\Harness\Contracts\CompactionStrategy;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Models\Thread;
use Prism\Harness\Sessions\Session;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Support\ReplyAfterApproval;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

require_once __DIR__.'/Support/AskedPayments.php';

// An answer names a question by its approval id. When a question in a row
// without calls holds the id of a call's own question, nobody can tell which
// one was answered: an approval starts nothing, and a denial stops every call
// it could mean. Every row is written into the table as it stands, and every
// assertion reads what was paid.

const EARLIER_QUESTION = 'May I pay the first invoice?';

beforeEach(fn () => paySetUp($this));

/** A row without calls that asks `$approval` for `$call`. */
function sharedAsk(string $approval, string $call, string $content = '', array $additional = []): void
{
    payStore('assistant', ['content' => $content, 'tool_calls' => [], 'additional_content' => $additional, 'tool_approval_requests' => [['approval_id' => $approval, 'tool_call_id' => $call, 'arguments_format' => 1]]]);
}

/** Store answers as they lie in the table. @param list<array{0: string, 1: bool}> $answers */
function sharedStored(array $answers): void
{
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => array_map(static fn (array $answer): array => ['approval_id' => $answer[0], 'approved' => $answer[1], 'reason' => null], $answers)]);
}

/**
 * The conversation with the question asked before the step, and the history
 * shortened so that a request no longer holds it.
 *
 * @param  list<string>  $names
 * @return list<string> the approval ids of the step
 */
function sharedShortened(object $test, string $strategy, array $names = ['ALICE'], bool $shared = true): array
{
    $test->names = $names;
    sharedAsk('apr_early', 'fc_old', EARLIER_QUESTION);
    $ids = payAsk();
    if ($shared) {
        $row = DB::table('harness_thread_messages')->where('type', 'assistant')->orderBy('position')->first();
        $payload = json_decode((string) $row->payload, true);
        $payload['tool_approval_requests'][0]['approval_id'] = $ids[0];
        DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
    }
    app()->instance(CompactionStrategy::class, $strategy === 'KeepRecentTurns' ? new KeepRecentTurns(2)
        : new SummarisingCompaction(model: 'gpt-4o', keep: 2, provider: Provider::OpenAI, budget: new AskOnly));

    return $ids;
}

/** The last request was made from a shortened history. */
function sharedExpectShortened(object $test, string $strategy, string $turn = ''): void
{
    if ($turn === 'structured' && ! isset(end($test->requests)['text'])) {
        // It was refused before it made its request.
        return;
    }
    $sent = json_encode(end($test->requests)['input'], JSON_THROW_ON_ERROR);
    expect(str_contains($sent, EARLIER_QUESTION))->toBeFalse()
        ->and(str_contains($sent, SummarisingCompaction::MARKER))->toBe($strategy === 'SummarisingCompaction');
}

function sharedTurn(string $turn): void
{
    match ($turn) {
        'whole' => paySession()->send('next'),
        'whole, without a message' => paySession()->send(''),
        'streamed' => iterator_to_array(paySession()->stream('next'), false),
        'streamed in steps' => iterator_to_array(paySession()->streamSteps(''), false),
        'structured' => rescue(fn () => paySession()->sendStructured('next', new ObjectSchema('answer', 'Answer', [new StringSchema('text', 'Text')], ['text'])), report: false),
    };
}

dataset('shared answers', ['decide()', 'streamDecision()']);
// A structured turn may refuse a waiting call with an error; it pays nothing either way.
dataset('shared turns', ['whole', 'whole, without a message', 'streamed', 'streamed in steps', 'structured']);
dataset('shared strategies', ['KeepRecentTurns', 'SummarisingCompaction']);
dataset('shared calls', ['another call of the step' => ['fc_2'], 'a call the step does not hold' => ['fc_9']]);

it('refuses an approval whose id a later question holds for another call', function (string $way, string $call): void {
    [$alice] = payAsk();
    sharedAsk($alice, $call);

    $told = payAnswer($way, [[$alice, true]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$alice => 'several_questions'])
        ->and(payStored())->toBe([])
        ->and($this->paid)->toBe([]);

    paySession()->send('next');

    expect($this->paid)->toBe([]);
})->with('shared answers')->with('shared calls');

it('refuses an approval whose id an earlier question holds, in a history shortened since', function (string $way, string $strategy): void {
    [$alice] = sharedShortened($this, $strategy);

    $told = payAnswer($way, [[$alice, true]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$alice => 'several_questions'])
        ->and(payStored())->toBe([])
        ->and($this->paid)->toBe([]);

    paySession()->send('next');

    expect($this->paid)->toBe([]);
    sharedExpectShortened($this, $strategy);
})->with('shared answers')->with('shared strategies');

it('stores the denials of a list and no approval when one of its ids is held twice', function (string $way, string $form): void {
    $this->names = ['ALICE', 'BOB', 'CAROL'];
    [$alice, $bob, $carol] = $form === 'a later question' ? payAsk() : sharedShortened($this, 'KeepRecentTurns', $this->names);
    if ($form === 'a later question') {
        sharedAsk($alice, 'fc_9');
    }

    $told = payAnswer($way, [[$alice, true], [$bob, true], [$carol, false]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$alice => 'several_questions', $bob => 'batch_refused'])
        ->and($told->denied)->toBe([$carol])
        ->and(payStored())->toBe([[$carol, false]])
        ->and($this->paid)->toBe([]);
})->with('shared answers')->with(['a later question', 'an earlier question']);

it('starts no call for a stored approval whose id a later question holds for another call', function (string $turn, string $call): void {
    [$alice] = payAsk();
    sharedAsk($alice, $call);
    sharedStored([[$alice, true]]);

    sharedTurn($turn);
    expect($this->paid)->toBe([]);

    paySession()->send('last');
    expect($this->paid)->toBe([]);
})->with('shared turns')->with('shared calls');

it('starts no call for a stored approval whose id an earlier question holds, in a history shortened since', function (string $turn, string $strategy): void {
    [$alice] = sharedShortened($this, $strategy);
    sharedStored([[$alice, true]]);

    sharedTurn($turn);
    expect($this->paid)->toBe([]);
    sharedExpectShortened($this, $strategy, $turn);

    paySession()->send('last');
    expect($this->paid)->toBe([]);
    sharedExpectShortened($this, $strategy);
})->with('shared turns')->with('shared strategies');

it('runs no call when two questions inside one step hold one approval id', function (string $turn, string $answer): void {
    [$alice, $bob] = payAsk();
    $row = DB::table('harness_thread_messages')->where('type', 'assistant')->first();
    DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => str_replace($bob, $alice, (string) $row->payload)]);

    if ($answer === 'answered now') {
        payAnswer($turn === 'streamed' ? 'streamDecision()' : 'decide()', [[$alice, true]]);
    } else {
        sharedStored([[$alice, true]]);
        sharedTurn($turn);
    }
    expect($this->paid)->toBe([]);

    sharedTurn($turn);
    expect($this->paid)->toBe([]);
})->with(['whole', 'streamed'])->with(['answered now', 'already stored']);

it('counts a question stored twice for one call as one question, and lets a denial win', function (string $turn, string $place, array $answers, array $paid): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    sharedAsk($alice, 'fc_1');
    sharedAsk($alice, 'fc_1');
    $answers = array_map(static fn (bool $approved): array => [$alice, $approved], $answers);

    if ($place === 'answered now') {
        expect(payAnswer($turn === 'streamed' ? 'streamDecision()' : 'decide()', $answers))->toBeNull();
    } else {
        sharedStored($answers);
        sharedTurn($turn);
    }
    expect($this->paid)->toBe($paid);

    sharedTurn($turn);
    expect($this->paid)->toBe($paid);
})->with(['whole', 'streamed'])->with(['answered now', 'already stored'])->with([
    'a yes' => [[true], ['ALICE']],
    'a yes twice' => [[true, true], ['ALICE']],
    'a yes, then a no' => [[true, false], []],
    'a no, then a yes' => [[false, true], []],
]);

it('runs no call when a question stored twice names an id that two calls have', function (string $turn, string $place, string $calls): void {
    if ($calls === 'in two steps') {
        $this->names = ['ALICE'];
        payStore('assistant', ['content' => '', 'tool_calls' => [['id' => 'fc_old', 'name' => 'pay', 'arguments' => ['to' => 'CAROL'], 'result_id' => 'call_old', 'reasoning_id' => null, 'reasoning_summary' => null]], 'additional_content' => [], 'tool_approval_requests' => []]);
        payStore('tool_result', ['tool_results' => [['tool_call_id' => 'fc_old', 'tool_name' => 'pay', 'args' => ['to' => 'CAROL'], 'result' => 'PAID CAROL', 'tool_call_result_id' => 'call_old', 'artifacts' => []]], 'tool_approval_responses' => []]);
    }
    [$alice] = payAsk();
    foreach (DB::table('harness_thread_messages')->get() as $row) {
        $payload = $calls === 'in two steps' ? str_replace(['fc_old', 'call_old'], ['fc_1', 'call_1'], (string) $row->payload) : str_replace('fc_2', 'fc_1', (string) $row->payload);
        DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => $payload]);
    }
    sharedAsk($alice, 'fc_1');

    if ($place === 'answered now') {
        payAnswer($turn === 'streamed' ? 'streamDecision()' : 'decide()', [[$alice, true]]);
    } else {
        sharedStored([[$alice, true]]);
        sharedTurn($turn);
    }
    expect($this->paid)->toBe([]);

    sharedTurn($turn);
    expect($this->paid)->toBe([]);
})->with(['whole', 'streamed'])->with(['answered now', 'already stored'])->with(['in one step', 'in two steps']);

it('stops every call a denial could mean when a later question holds its id', function (string $turn, bool $denialFirst): void {
    // The denied id is asked for the first call and, later, for the second.
    [$alice, $bob] = payAsk();
    sharedAsk($alice, 'fc_2');
    sharedStored($denialFirst ? [[$alice, false], [$bob, true]] : [[$bob, true], [$alice, false]]);

    sharedTurn($turn);
    expect($this->paid)->toBe([]);

    paySession()->send('last');
    expect($this->paid)->toBe([]);
})->with('shared turns')->with(['denial first' => [true], 'approval first' => [false]]);

it('takes a denial whose id a later question holds, and no approval for a call it could mean', function (string $way): void {
    [$alice, $bob] = payAsk();
    sharedAsk($alice, 'fc_2');

    $told = payAnswer($way, [[$alice, false], [$bob, true]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$bob => 'several_questions'])
        ->and($told->denied)->toBe([$alice])
        ->and(payStored())->toBe([[$alice, false]])
        ->and($this->paid)->toBe([]);
})->with('shared answers');

it('stops the call for a denial whose id an earlier question holds, wherever the denial is stored', function (string $turn, string $strategy, string $place): void {
    if ($place === 'before the step') {
        $this->names = ['ALICE'];
        sharedAsk('apr_early', 'fc_old', EARLIER_QUESTION);
        sharedStored([['apr_early', false]]);
        [$alice] = payAsk();
        foreach (DB::table('harness_thread_messages')->get() as $row) {
            DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => str_replace('apr_early', $alice, (string) $row->payload)]);
        }
        app()->instance(CompactionStrategy::class, $strategy === 'KeepRecentTurns' ? new KeepRecentTurns(2)
            : new SummarisingCompaction(model: 'gpt-4o', keep: 2, provider: Provider::OpenAI, budget: new AskOnly));
        sharedStored([[$alice, true]]);
    } else {
        [$alice] = sharedShortened($this, $strategy);
        sharedStored($place === 'before an approval' ? [[$alice, false], [$alice, true]] : [[$alice, true], [$alice, false]]);
    }

    sharedTurn($turn);
    expect($this->paid)->toBe([]);
    sharedExpectShortened($this, $strategy, $turn);

    paySession()->send('last');
    expect($this->paid)->toBe([]);
    sharedExpectShortened($this, $strategy);
})->with('shared turns')->with('shared strategies')->with(['before the step', 'before an approval', 'after an approval']);

it('runs an approved call when no other question holds its id or could mean it', function (string $turn, string $chat): void {
    $strategy = str_contains($chat, 'Summarising') ? 'SummarisingCompaction' : 'KeepRecentTurns';
    if (str_contains($chat, 'earlier')) {
        [$alice] = sharedShortened($this, $strategy, shared: false);
    } else {
        $this->names = $chat === 'the same question again' ? ['ALICE'] : ['ALICE', 'BOB'];
        [$alice] = payAsk();
        $chat === 'the same question again' ? sharedAsk($alice, 'fc_1') : sharedAsk('apr_other', 'fc_2');
    }
    sharedStored([[$alice, true]]);

    sharedTurn($turn);
    expect($this->paid)->toBe(['ALICE']);
    if (str_contains($chat, 'earlier')) {
        sharedExpectShortened($this, $strategy);
    }

    paySession()->send('last');
    expect($this->paid)->toBe(['ALICE']);
})->with(['whole', 'whole, without a message', 'streamed', 'streamed in steps'])->with([
    'the same question again', 'a later question about another call, with its own id',
    'an earlier question with its own id, KeepRecentTurns', 'an earlier question with its own id, SummarisingCompaction',
]);

it('still runs the other approved call beside a denial whose id is held twice', function (string $form): void {
    $this->names = ['ALICE', 'BOB'];
    [$alice, $bob] = $form === 'a later question' ? payAsk() : sharedShortened($this, 'KeepRecentTurns', $this->names);
    if ($form === 'a later question') {
        sharedAsk($alice, 'fc_9');
    }

    expect(payAnswer('decide()', [[$alice, false], [$bob, true]]))->toBeNull()
        ->and($this->paid)->toBe(['BOB']);
})->with(['a later question', 'an earlier question']);

it('reads a question with nothing the model said beside it as no reply', function (string $way, array $additional): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    sharedAsk($alice, 'fc_1', additional: $additional);

    expect(payAnswer($way, [[$alice, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE']);
})->with('shared answers')->with([
    'nothing' => [[]],
    'a finish reason' => [['stop_reason' => 'tool_use']],
    'a note of the application' => [['note' => 'asked by mail']],
    'the mark of a row the application recorded' => [['harness_host_row' => true]],
    'an empty reasoning' => [['reasoning' => '']],
]);

it('reads a question with something the model said beside it as a reply', function (string $way, string $key): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    sharedAsk($alice, 'fc_1', additional: [$key => [['type' => 'text', 'text' => 'One moment.']]]);

    $told = payAnswer($way, [[$alice, true]]);

    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe([$alice => 'conversation_went_on'])
        ->and($this->paid)->toBe([]);
})->with('shared answers')->with(ReplyAfterApproval::CONTENT_KEYS);

/**
 * The conversation: a reply, the question about ALICE's call, the step with
 * that call, and the same question again.
 *
 * @param  bool  $own  whether the step holds the question too
 */
function sharedAroundTheStep(object $test, bool $own): string
{
    $test->names = ['ALICE'];
    [$alice] = payAsk();
    $step = DB::table('harness_thread_messages')->where('type', 'assistant')->first(['id', 'payload']);
    payStore('assistant', ['content' => 'One moment.', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => []]);
    sharedAsk($alice, 'fc_1');
    $payload = json_decode((string) $step->payload, true);
    if (! $own) {
        $payload['tool_approval_requests'] = [];
    }
    DB::table('harness_thread_messages')->where('id', $step->id)->update([
        'position' => (int) DB::table('harness_thread_messages')->max('position') + 1,
        'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
    ]);
    sharedAsk($alice, 'fc_1');

    return $alice;
}

it('starts no call whose question also stands before its step, and ends each turn with one request', function (bool $own, string $way): void {
    $alice = sharedAroundTheStep($this, $own);
    $requests = count($this->requests);

    if ($way === 'record()') {
        paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($alice, true)])]);
    } else {
        $told = payAnswer('decide()', [[$alice, true]]);
        if ($own) {
            expect($told)->toBeInstanceOf(ApprovalNotPending::class)
                ->and($told->notRecorded)->toBe([$alice => 'several_questions'])
                ->and(payStored())->toBe([]);
        } else {
            // The answer is stored, and decide() goes on with a turn of its own.
            expect($told)->toBeNull();
            $requests++;
        }
    }
    expect($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount($requests);

    foreach (['', 'x'] as $prompt) {
        expect(paySession()->send($prompt)->text())->toBe('done')
            ->and($this->paid)->toBe([])
            ->and($this->requests)->toHaveCount(++$requests)
            ->and(payTold($this))->toBe(['call_1' => $own ? Session::REPEATED_CALL_ID_REASON : Thread::INTERRUPTED_RESULT]);
    }
})->with(['the step holds the question too' => [true], 'the step holds no question' => [false]])->with(['decide()', 'record()']);
