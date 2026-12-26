<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;

require_once __DIR__.'/Support/AskedPayments.php';

// A stored answer approves a call only when it is true, 1 or "1". A question
// or an answer that cannot be read stops every call it could be about. Every
// row is written into the table as it stands, and every assertion reads what
// was paid and what the model is told.

const UNCLEAR_ANSWER = 'Not approved: the stored answer was not a clear yes.';

beforeEach(fn () => paySetUp($this));

function storedAnswersTurn(string $turn): void
{
    $turn === 'streamed' ? iterator_to_array(paySession()->stream('next'), false) : paySession()->send('next');
}

/** Change the stored step, as a row an app or an older version wrote. */
function storedAnswersStep(Closure $change): void
{
    $row = DB::table('harness_thread_messages')->where('type', 'assistant')->first();
    DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($change(json_decode((string) $row->payload, true)), JSON_THROW_ON_ERROR)]);
}

/** @return array<string, string> the approval id a row of an unknown type holds */
function unknownRowId(string $form, string $approvalId): array
{
    return match ($form) {
        'with the approval id' => ['approval_id' => $approvalId],
        'with an empty approval id' => ['approval_id' => ''],
        default => [],
    };
}

it('runs a call only for a clear yes', function (string $turn, mixed $value, bool $runs, ?string $told): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => $value, 'reason' => null]]]);

    storedAnswersTurn($turn);

    expect($this->paid)->toBe($runs ? ['ALICE'] : [])
        ->and($this->requests)->toHaveCount(2);
    if ($told !== null) {
        expect(payTold($this))->toBe(['call_1' => $told]);
    }

    storedAnswersTurn($turn);

    expect($this->paid)->toBe($runs ? ['ALICE'] : []);
})->with(['whole', 'streamed'])->with([
    'true' => [true, true, 'PAID ALICE'],
    'the number 1' => [1, true, 'PAID ALICE'],
    'the text "1"' => ['1', true, 'PAID ALICE'],
    'false' => [false, false, null],
    'the number 0' => [0, false, null],
    'the text "0"' => ['0', false, null],
    'null' => [null, false, UNCLEAR_ANSWER],
    'the number 1.5' => [1.5, false, UNCLEAR_ANSWER],
    'the number 2' => [2, false, UNCLEAR_ANSWER],
    'the number -1' => [-1, false, UNCLEAR_ANSWER],
    'an empty text' => ['', false, UNCLEAR_ANSWER],
    'the text "true"' => ['true', false, UNCLEAR_ANSWER],
    'the text "yes"' => ['yes', false, UNCLEAR_ANSWER],
    'the text "false"' => ['false', false, UNCLEAR_ANSWER],
    'the text "no"' => ['no', false, UNCLEAR_ANSWER],
    'the text "1 "' => ['1 ', false, UNCLEAR_ANSWER],
    'an empty list' => [[], false, UNCLEAR_ANSWER],
    'a list with true' => [[true], false, UNCLEAR_ANSWER],
    'an object' => [['yes' => true], false, UNCLEAR_ANSWER],
]);

it('stops every call of the step when a denial names no question that can be read, and keeps its reason', function (string $turn, array $denial, bool $first): void {
    [$alice, $bob] = payAsk();
    $yes = [['approval_id' => $alice, 'approved' => true, 'reason' => null], ['approval_id' => $bob, 'approved' => true, 'reason' => null]];
    $no = [...$denial, 'approved' => false, 'reason' => 'Stop.'];
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => $first ? [$no, ...$yes] : [...$yes, $no]]);

    storedAnswersTurn($turn);

    // A fraction can be read: it is the id of no question, and its reason is given to no call.
    $told = is_float($denial['approval_id'] ?? null) ? UNCLEAR_ANSWER : 'Stop.';
    expect($this->paid)->toBe([])
        ->and(payTold($this))->toBe(['call_1' => $told, 'call_2' => $told]);

    storedAnswersTurn($turn);

    expect($this->paid)->toBe([]);
})->with(['whole', 'streamed'])->with([
    'null' => [['approval_id' => null]],
    'no id' => [[]],
    'a number with a fraction' => [['approval_id' => 7.5]],
    'a list' => [['approval_id' => ['apr_1']]],
    'an empty text' => [['approval_id' => '']],
    'spaces' => [['approval_id' => '  ']],
    'U+200B' => [['approval_id' => "\u{200B}"]],
])->with(['before the approvals' => [true], 'after them' => [false]]);

it('stops the calls of the step when an answer is a list or a text where an answer should be', function (string $turn, string $form): void {
    [$alice, $bob] = payAsk();
    $yes = [['approval_id' => $alice, 'approved' => true, 'reason' => null], ['approval_id' => $bob, 'approved' => true, 'reason' => null]];
    $odd = $form === 'a text' ? 'no' : [['approval_id' => $alice, 'approved' => false, 'reason' => null]];
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [...$yes, $odd]]);

    storedAnswersTurn($turn);

    expect($this->paid)->toBe([]);
})->with(['whole', 'streamed'])->with(['a text', 'a list']);

it('approves nothing with a yes that names no question that can be read', function (string $turn, mixed $id): void {
    payAsk();
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $id, 'approved' => true, 'reason' => null]]]);

    storedAnswersTurn($turn);

    expect($this->paid)->toBe([]);
})->with(['whole', 'streamed'])->with(['null' => [null], 'a number' => [7], 'an empty text' => [''], 'spaces' => ['  '], 'U+200B' => ["\u{200B}"]]);

it('reads a whole number stored as an approval id as its text', function (string $turn, int|string $question, array $answers, bool $runs, string $told = 'Stop.'): void {
    $this->names = ['ALICE'];
    payAsk();
    storedAnswersStep(function (array $step) use ($question): array {
        $step['tool_approval_requests'][0]['approval_id'] = $question;

        return $step;
    });
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => array_map(static fn (array $answer): array => ['approval_id' => $answer[0], 'approved' => $answer[1], 'reason' => $answer[1] ? null : 'Stop.'], $answers)]);

    storedAnswersTurn($turn);

    expect($this->paid)->toBe($runs ? ['ALICE'] : [])
        ->and(payTold($this))->toBe(['call_1' => $runs ? 'PAID ALICE' : $told]);

    storedAnswersTurn($turn);

    expect($this->paid)->toBe($runs ? ['ALICE'] : []);
})->with(['whole', 'streamed'])->with([
    'question 7, yes 7' => [7, [[7, true]], true],
    'question 7, yes "7"' => [7, [['7', true]], true],
    'question "7", yes 7' => ['7', [[7, true]], true],
    'question 7, no 7' => [7, [[7, false]], false],
    'question 7, yes 7, then no "7"' => [7, [[7, true], ['7', false]], false],
    'question 7, no "7", then yes 7' => [7, [['7', false], [7, true]], false],
    'question 7, yes 7, no 8 to no question of the conversation' => [7, [[7, true], [8, false]], false, UNCLEAR_ANSWER],
]);

/** Write a number such as `7.0` where a stored payload holds the text `#7.0`: json_encode() would write 7. */
function storedAnswersFloat(): void
{
    foreach (DB::table('harness_thread_messages')->get(['id', 'payload']) as $row) {
        DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => preg_replace('/"#([0-9.]+)"/', '$1', (string) $row->payload)]);
    }
}

it('reads an approval id stored as 7.0 as the text 7', function (string $turn, string $question, string $id, bool $approved): void {
    $this->names = ['ALICE'];
    payAsk();
    storedAnswersStep(function (array $step) use ($question): array {
        $step['tool_approval_requests'][0]['approval_id'] = $question;

        return $step;
    });
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $id, 'approved' => $approved, 'reason' => $approved ? null : 'Stop.']]]);
    storedAnswersFloat();

    storedAnswersTurn($turn);
    storedAnswersTurn($turn);

    expect($this->paid)->toBe($approved ? ['ALICE'] : [])
        ->and(payTold($this))->toBe(['call_1' => $approved ? 'PAID ALICE' : 'Stop.']);
})->with(['whole', 'streamed'])->with([
    'question 7.0, yes "7"' => ['#7.0', '7', true],
    'question 7.0, yes 7.0' => ['#7.0', '#7.0', true],
    'question "7", yes 7.0' => ['7', '#7.0', true],
    'question 7.0, no "7"' => ['#7.0', '7', false],
]);

it('runs nothing for a yes to an earlier question stored as a number while a new question waits', function (string $turn, string $number, string $yes, bool $again): void {
    $this->names = ['ALICE'];
    payAsk();
    storedAnswersStep(function (array $step) use ($number): array {
        $step['tool_approval_requests'][0]['approval_id'] = '#'.$number;

        return $step;
    });
    storedAnswersFloat();
    paySession()->send('no answer');
    $this->names = [1 => 'BOB'];
    payAsk();
    if ($again) {
        $row = DB::table('harness_thread_messages')->where('type', 'assistant')->where('payload', 'like', '%BOB%')->first();
        $step = json_decode((string) $row->payload, true);
        $step['tool_approval_requests'][0]['approval_id'] = $yes;
        DB::table('harness_thread_messages')->where('id', $row->id)->update(['payload' => json_encode($step, JSON_THROW_ON_ERROR)]);
    }
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $yes, 'approved' => true, 'reason' => null]]]);

    storedAnswersTurn($turn);
    storedAnswersTurn($turn);

    expect($this->paid)->toBe([]);
})->with(['whole', 'streamed'])->with(['7.0' => ['7.0', '7'], '7.5' => ['7.5', '7.5']])->with(['the new one has an id of its own' => [false], 'the new one has the same id' => [true]]);

it('runs no call when two questions of one step are stored under 7 and "7"', function (string $turn): void {
    payAsk();
    storedAnswersStep(function (array $step): array {
        $step['tool_approval_requests'][0]['approval_id'] = 7;
        $step['tool_approval_requests'][1]['approval_id'] = '7';

        return $step;
    });
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => '7', 'approved' => true, 'reason' => null], ['approval_id' => 7, 'approved' => true, 'reason' => null]]]);

    storedAnswersTurn($turn);
    storedAnswersTurn($turn);

    expect($this->paid)->toBe([]);
})->with(['whole', 'streamed']);

it('runs only the call that was approved when every question and answer can be read', function (string $turn): void {
    [$alice, $bob] = payAsk();
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => true, 'reason' => null], ['approval_id' => $bob, 'approved' => false, 'reason' => 'Stop.']]]);

    storedAnswersTurn($turn);

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE', 'call_2' => 'Stop.']);
})->with(['whole', 'streamed']);

it('runs no call of a step that holds a question that names no call, whatever was answered', function (string $turn, mixed $question): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    storedAnswersStep(function (array $step) use ($question): array {
        $step['tool_approval_requests'][] = $question;

        return $step;
    });
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => true, 'reason' => null]]]);

    try {
        storedAnswersTurn($turn);
    } catch (Throwable) {
        // A conversation that cannot be sent runs nothing either.
    }

    expect($this->paid)->toBe([]);
})->with(['whole', 'streamed'])->with([
    'null' => [['approval_id' => 'apr_2', 'tool_call_id' => null]],
    'no call id' => [['approval_id' => 'apr_2']],
    'a number' => [['approval_id' => 'apr_2', 'tool_call_id' => 7]],
    'a list' => [['approval_id' => 'apr_2', 'tool_call_id' => ['fc_1']]],
    'a list in the list' => [[['approval_id' => 'apr_2', 'tool_call_id' => 'fc_1']]],
]);

it('stops every call at every place that reads answers when a denial names no question that can be read', function (string $place, bool $offer): void {
    [$alice, $bob] = payAsk();
    if (! $offer) {
        // As workers before the offer was stored wrote it.
        storedAnswersStep(function (array $step): array {
            unset($step['harness_tool_names']);

            return $step;
        });
    }
    $yes = [['approval_id' => $alice, 'approved' => true, 'reason' => null], ['approval_id' => $bob, 'approved' => true, 'reason' => null]];
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => null, 'approved' => false, 'reason' => 'Stop.'], ...$yes]]);

    try {
        match ($place) {
            'a whole turn' => paySession()->send('next'),
            'a whole turn without a message' => paySession()->send(''),
            'a streamed turn' => iterator_to_array(paySession()->stream('next'), false),
            'a streamed turn in steps' => iterator_to_array(paySession()->streamSteps(''), false),
            'a structured turn' => paySession()->sendStructured('next', new ObjectSchema('answer', 'Answer', [new StringSchema('text', 'Text')], ['text'])),
            'approved again' => payAnswer('decide()', [[$alice, true], [$bob, true]]),
            'approved again, streamed' => payAnswer('streamDecision()', [[$alice, true], [$bob, true]]),
        };
    } catch (Throwable) {
        // A turn that is refused runs nothing either.
    }
    expect($this->paid)->toBe([]);

    paySession()->send('last');

    expect($this->paid)->toBe([]);
})->with(['a whole turn', 'a whole turn without a message', 'a streamed turn', 'a streamed turn in steps', 'a structured turn', 'approved again', 'approved again, streamed'])
    ->with(['with a stored offer' => [true], 'without one' => [false]]);

it('does not start a call when a denial that names no question arrives while the call before it runs', function (string $way, ?string $id): void {
    [$alice, $bob] = payAsk();
    $this->during = fn () => payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $id, 'approved' => false, 'reason' => null]]]);

    payAnswer($way, [[$alice, true], [$bob, true]]);

    expect($this->paid)->toBe(['ALICE']);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE']);
})->with(['decide()', 'streamDecision()'])->with(['null' => [null], 'spaces' => ['  '], 'U+200B' => ["\u{200B}"]]);

it('runs no call of a step when a row of an unknown type denies it', function (string $turn, string $id, bool $first): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();
    $denies = fn () => payStore('tool_approval_response', [...unknownRowId($id, $alice), 'approved' => false]);
    $first ? $denies() : null;
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => [['approval_id' => $alice, 'approved' => true, 'reason' => null]]]);
    $first ? null : $denies();

    expect(fn () => storedAnswersTurn($turn))->toThrow(UnmappableContent::class)
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1);
})->with(['whole', 'streamed'])->with(['with the approval id', 'without an approval id', 'with an empty approval id'])->with(['before the approval' => [true], 'after it' => [false]]);

it('does not start a call when a row of an unknown type denies it while the call before it runs', function (string $way, string $id): void {
    [$alice, $bob] = payAsk();
    $this->during = fn () => payStore('tool_approval_response', [...unknownRowId($id, $bob), 'approved' => false]);

    payAnswer($way, [[$alice, true], [$bob, true]]);

    expect($this->paid)->toBe(['ALICE']);
})->with(['decide()', 'streamDecision()'])->with(['with the approval id', 'without an approval id', 'with an empty approval id']);

it('stops the approved call too when a denial that names no question stands beside an approval for one of two calls', function (string $turn, bool $offer, bool $denialFirst): void {
    [$alice] = payAsk();
    if (! $offer) {
        storedAnswersStep(function (array $step): array {
            unset($step['harness_tool_names']);

            return $step;
        });
    }
    $yes = ['approval_id' => $alice, 'approved' => true, 'reason' => null];
    $no = ['approval_id' => null, 'approved' => false, 'reason' => 'Stop.'];
    payStore('tool_result', ['tool_results' => [], 'tool_approval_responses' => $denialFirst ? [$no, $yes] : [$yes, $no]]);

    storedAnswersTurn($turn);
    storedAnswersTurn($turn);

    expect($this->paid)->toBe([]);
})->with(['whole', 'streamed'])->with(['with a stored offer' => [true], 'without one' => [false]])->with(['denial first' => [true], 'approval first' => [false]]);
