<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Harness\Models\Thread;
use Prism\Harness\Support\MessageMapper;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/AskedPayments.php';

// An approval id that is a number can lose digits when it is stored as one. A
// no whose id can be that of a question stops the call. An approval counts for
// the question with exactly its id.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = [];
    $this->precision = (string) ini_get('precision');
    payStore('user', ['content' => 'go']);
});

afterEach(fn () => ini_set('precision', $this->precision));

/** A step the application stored that asks for a payment to each of `$people`, by approval id. */
function numberedStep(int $step, array $people): void
{
    $calls = $asks = [];
    foreach ($people as [$approval, $name]) {
        $at = $step.count($calls);
        $calls[] = new ToolCall('fc_'.$at, 'pay', ['to' => $name], 'call_'.$at);
        $asks[] = new ToolApprovalRequest($approval, 'fc_'.$at, ToolApprovalRequest::ARGUMENTS_AS_SENT);
    }
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', $calls, [Thread::HOST_ROW => true], $asks)));
}

/** A row of answers past every check, each as [approval id, value], with the mark the session's own answers carry. */
function numberedAnswers(array ...$answers): void
{
    payStore('tool_result', [Thread::RECORDS_STARTS => true, 'tool_results' => [], 'tool_approval_responses' => array_map(static fn (array $answer): array => ['approval_id' => $answer[0], 'approved' => $answer[1], 'reason' => null], $answers)]);
}

function numberedTurns(object $test, array $paid): void
{
    foreach (['next', 'again'] as $prompt) {
        paySession()->send($prompt);

        expect($test->paid)->toBe($paid);
    }
}

dataset('numbered ids', [
    'a fraction' => ['7.50', '7.5', 14],
    'leading zeros' => ['007', '7', 14],
    'a fraction of zeros' => ['7.00', '7', 14],
    'a long number' => ['12345678901234567890', '1.2345678901235E+19', 14],
    'fewer digits kept' => ['1.23456789', '1.2346', 5],
]);

it('does not run a call after a no under the id of an earlier question that can be its own', function (string $text, string $number, int $precision, bool $asText): void {
    ini_set('precision', (string) $precision);
    [$old, $new] = $asText ? [$text, $number] : [$number, $text];
    // Two calls of this step share an id: the turn ends it, and it is left out from here on.
    payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'ANN'], 'c1'), new ToolCall('c1', 'pay', ['to' => 'BOB'], 'c1')], [Thread::HOST_ROW => true],
        [new ToolApprovalRequest($old, 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)])));
    paySession()->send('first');
    numberedStep(2, [[$new, 'CAROL']]);
    numberedAnswers([$new, true], [$old, false]);

    numberedTurns($this, []);
})->with('numbered ids')->with(['the text first' => [true], 'the number first' => [false]]);

it('takes a no whose id can be that of the question, and does not run the call', function (string $text, string $number, int $precision, bool $asText): void {
    ini_set('precision', (string) $precision);
    [$question, $no] = $asText ? [$text, $number] : [$number, $text];
    numberedStep(1, [[$question, 'ANN']]);
    numberedAnswers([$question, true]);

    try {
        paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse($no, false)])]);
        $told = null;
    } catch (Throwable $failure) {
        $told = $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    numberedTurns($this, []);
    expect($told)->toBeNull();
})->with('numbered ids')->with(['a question with the text' => [true], 'a question with the number' => [false]]);

it('runs the call of a single question with its own approval, and not with one under the other form', function (string $text, string $number, int $precision, bool $own): void {
    ini_set('precision', (string) $precision);
    numberedStep(1, [[$text, 'ANN']]);
    numberedAnswers([$own ? $text : $number, true]);

    numberedTurns($this, $own ? ['ANN'] : []);
})->with('numbered ids')->with(['its own' => [true], 'the other form' => [false]]);

it('does not run a call with its own approval while an approval can be meant for another question', function (string $where, bool $asText, bool $alike): void {
    ini_set('precision', '14');
    [$old, $new] = ['12345678901234567890', '1.2345678901235E+19'];
    [$old, $new] = $asText ? [$old, $new] : [$new, $old];
    $old = $alike ? $old : '98';
    if ($where === 'a step that is no longer sent') {
        // Two calls of this step share an id: the turn ends it, and it is left out from here on.
        payStore('assistant', MessageMapper::toArray(new AssistantMessage('', [new ToolCall('c1', 'pay', ['to' => 'DAN'], 'c1'), new ToolCall('c1', 'pay', ['to' => 'EVE'], 'c1')], [Thread::HOST_ROW => true],
            [new ToolApprovalRequest($old, 'c1', ToolApprovalRequest::ARGUMENTS_AS_SENT)])));
        paySession()->send('first');
    }
    $question = static fn (string $call): array => ['content' => '', 'tool_calls' => [], 'additional_content' => [], 'tool_approval_requests' => [['approval_id' => $old, 'tool_call_id' => $call, 'arguments_format' => 1]]];
    if ($where === 'a row without calls before the step') {
        payStore('assistant', $question('fc_9'));
    }
    numberedStep(2, [[$new, 'ANN'], ['apr_bob', 'BOB']]);
    if ($where === 'a later row about the other call') {
        payStore('assistant', $question('fc_21'));
    }
    numberedAnswers([$new, true]);

    numberedTurns($this, $alike ? [] : ['ANN']);
})->with(['a step that is no longer sent', 'a row without calls before the step', 'a later row about the other call'])
    ->with(['the text first' => [true], 'the number first' => [false]])->with(['ids that can be one' => [true], 'another id' => [false]]);

it('keeps two long ids apart when both are stored as text', function (): void {
    numberedStep(1, [['12345678901234567890', 'ANN'], ['12345678901234567891', 'BOB']]);
    numberedAnswers(['12345678901234567890', true], ['12345678901234567891', false]);

    numberedTurns($this, ['ANN']);
});

it('still refuses a no under a number that can be the id of no question', function (): void {
    numberedStep(1, [['007', 'ANN']]);
    numberedAnswers(['007', true]);
    $rows = DB::table('harness_thread_messages')->count();

    expect(fn () => paySession()->thread()->record([new ToolResultMessage([], [new ToolApprovalResponse('8', false)])]))->toThrow(ApprovalNotPending::class)
        ->and(DB::table('harness_thread_messages')->count())->toBe($rows);

    numberedTurns($this, ['ANN']);
});
