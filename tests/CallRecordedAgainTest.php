<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Prism\Harness\Events\ApprovalNotCarriedOut;
use Prism\Harness\Exceptions\ApprovalNotPending;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\ToolApprovalRequest;
use Prism\Prism\ValueObjects\ToolApprovalResponse;
use Prism\Prism\ValueObjects\ToolCall;

require_once __DIR__.'/Support/ResultsByName.php';

// The application records a step with a question about a call an earlier row
// holds: the same id, tool and arguments, under another call id. It is no new
// call, whether the earlier one ran or still waits. An approval of it is
// refused, and one that is stored starts nothing. The earlier question stays
// as it is. A new call has an id of its own.

const RECORDED_AGAIN_OPEN = 'Tool call has no stored result, it may have run';

dataset('recorded again providers', ['openai', 'gemini', 'vertex', 'ollama']);
dataset('recorded again ways', ['decide()', 'streamDecision()']);
dataset('recorded again earlier calls', ['answered' => [true], 'open' => [false]]);

/**
 * The model calls pay for ALICE, and the call ran on its approval when `$ran`.
 *
 * @return array{0: string, 1: string} the id of the call and that of its question
 */
function recordedAgainFirst(object $test, string $provider, bool $ran): array
{
    if ($provider === 'openai') {
        paySetUp($test);
        $test->names = ['ALICE'];
    } else {
        byNameSetUp($test, $provider);
        $test->asks = true;
    }
    paySession()->send('go');
    [$id, $approval] = byNameAsked();
    if ($ran) {
        expect(payAnswer('decide()', [[$approval, true]]))->toBeNull();
    }
    expect($test->paid)->toBe($ran ? ['ALICE'] : []);

    return [$id, $approval];
}

/** The application records a step with one call of pay and a question about it. */
function recordedAgainStep(string $id, string $to = 'ALICE', string $approval = 'apr_again'): void
{
    paySession()->thread()->record([new AssistantMessage('Payment.', [new ToolCall($id, 'pay', ['to' => $to], 'call_again')], [], [new ToolApprovalRequest($approval, $id)])]);
}

/** Answers stored without a check, for the next turn to act on. @param list<array{0: string, 1: bool}> $answers */
function recordedAgainStored(array $answers): void
{
    paySession()->thread()->record([new ToolResultMessage([], array_map(static fn (array $answer): ToolApprovalResponse => new ToolApprovalResponse($answer[0], $answer[1]), $answers))]);
}

it('refuses an approval of a call that is recorded again under another call id', function (string $provider, bool $ran, string $way): void {
    [$id, $approval] = recordedAgainFirst($this, $provider, $ran);
    recordedAgainStep($id);

    foreach (['first', 'again'] as $time) {
        $told = payAnswer($way, [['apr_again', true]]);
        expect($told)->toBeInstanceOf(ApprovalNotPending::class)
            ->and($told->notRecorded)->toBe(['apr_again' => 'not_waiting'])
            ->and($this->paid)->toBe($ran ? ['ALICE'] : []);
    }

    // The earlier question still waits, and its call runs on its approval.
    if (! $ran) {
        expect(payAnswer($way, [[$approval, true]]))->toBeNull()
            ->and($this->paid)->toBe(['ALICE'])
            ->and(payAnswer($way, [['apr_again', true]]))->toBeInstanceOf(ApprovalNotPending::class);
    }
    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE']);
})->with('recorded again providers')->with('recorded again earlier calls')->with('recorded again ways');

it('starts nothing on a stored approval of a call that is recorded again', function (string $provider, bool $ran): void {
    [$id] = recordedAgainFirst($this, $provider, $ran);
    recordedAgainStep($id);
    recordedAgainStored([['apr_again', true]]);
    $told = [];
    Event::listen(ApprovalNotCarriedOut::class, function (ApprovalNotCarriedOut $event) use (&$told): void {
        $told[] = [$event->approvalId, $event->toolCallId, $event->result];
    });

    foreach (['', 'next'] as $prompt) {
        paySession()->send($prompt);

        // Behind a call that waits, the step is left out and nothing is told.
        expect($this->paid)->toBe($ran ? ['ALICE'] : [])
            ->and($told)->toBe($ran ? [['apr_again', $id, RECORDED_AGAIN_OPEN]] : []);
    }
})->with('recorded again providers')->with('recorded again earlier calls');

it('runs the call once when both its question and the one recorded again have a stored approval', function (string $provider): void {
    [$id, $approval] = recordedAgainFirst($this, $provider, false);
    recordedAgainStep($id);
    recordedAgainStored([[$approval, true], ['apr_again', true]]);

    foreach (['', 'next'] as $prompt) {
        paySession()->send($prompt);

        expect($this->paid)->toBe(['ALICE']);
    }
})->with('recorded again providers');

it('does not run the call once the question recorded again was denied', function (string $provider, string $way): void {
    [$id, $approval] = recordedAgainFirst($this, $provider, false);
    recordedAgainStep($id);

    expect(payAnswer($way, [['apr_again', false]]))->toBeNull()
        ->and(payAnswer($way, [[$approval, true]]))->toBeInstanceOf(ApprovalNotPending::class);
    paySession()->send('next');

    expect($this->paid)->toBe([]);
})->with('recorded again providers')->with('recorded again ways');

// The step has a call of its own too, so it replaces the step before it, and
// the question asked first is no longer open.
it('runs only the new call of a step that also holds a call recorded again', function (string $provider, bool $ran, string $way): void {
    [$id, $approval] = recordedAgainFirst($this, $provider, $ran);
    paySession()->thread()->record([new AssistantMessage('Payments.', [
        new ToolCall($id, 'pay', ['to' => 'ALICE'], 'call_again'), new ToolCall('fc_own', 'pay', ['to' => 'BOB'], 'call_own'),
    ], [], [new ToolApprovalRequest('apr_again', $id), new ToolApprovalRequest('apr_own', 'fc_own')])]);
    $paid = $ran ? ['ALICE'] : [];

    $told = payAnswer($way, [['apr_again', true]]);
    expect($told)->toBeInstanceOf(ApprovalNotPending::class)
        ->and($told->notRecorded)->toBe(['apr_again' => 'not_waiting']);
    if (! $ran) {
        $told = payAnswer($way, [[$approval, true]]);
        expect($told)->toBeInstanceOf(ApprovalNotPending::class)
            ->and($told->notRecorded)->toBe([$approval => 'call_answered']);
    }
    expect($this->paid)->toBe($paid)
        ->and(payAnswer($way, [['apr_own', true]]))->toBeNull()
        ->and($this->paid)->toBe([...$paid, 'BOB']);
    paySession()->send('next');

    expect($this->paid)->toBe([...$paid, 'BOB']);
})->with(['openai', 'gemini'])->with('recorded again earlier calls')->with('recorded again ways');

// What is not the same call runs, once, on the approval of its own question.

it('runs a call with an id of its own on its own approval', function (string $provider, bool $ran, string $way): void {
    recordedAgainFirst($this, $provider, $ran);
    recordedAgainStep('fc_new');
    $paid = $ran ? ['ALICE'] : [];

    expect($this->paid)->toBe($paid)
        ->and(payAnswer($way, [['apr_again', true]]))->toBeNull()
        ->and($this->paid)->toBe([...$paid, 'ALICE']);
    paySession()->send('next');

    expect($this->paid)->toBe([...$paid, 'ALICE']);
})->with('recorded again providers')->with('recorded again earlier calls')->with('recorded again ways');

it('runs a call with the same id and other arguments on its own approval', function (string $provider, bool $ran, string $way): void {
    [$id] = recordedAgainFirst($this, $provider, $ran);
    recordedAgainStep($id, 'DAVE');
    $paid = $ran ? ['ALICE'] : [];

    expect(payAnswer($way, [['apr_again', true]]))->toBeNull()
        ->and($this->paid)->toBe([...$paid, 'DAVE']);
    paySession()->send('next');

    expect($this->paid)->toBe([...$paid, 'DAVE']);
})->with('recorded again providers')->with('recorded again earlier calls')->with('recorded again ways');

it('runs a call the model makes again on its own approval', function (string $provider, string $way): void {
    recordedAgainFirst($this, $provider, true);
    if ($provider === 'openai') {
        $this->names = ['ALICE'];
        $this->from = 1;
    } else {
        $this->asks = true;
    }
    [$question] = paySession()->send('Once more.')->pendingApprovals();

    expect($this->paid)->toBe(['ALICE'])
        ->and(payAnswer($way, [[$question->approvalId, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE', 'ALICE']);
    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE', 'ALICE']);
})->with('recorded again providers')->with('recorded again ways');

// OpenAI's Responses format keeps the id the provider gave, beside the call id.
it('runs a call the model makes again under the same id on its own approval', function (string $way): void {
    [$id] = recordedAgainFirst($this, 'openai', true);
    $this->names = ['ALICE'];
    $this->from = 1;
    $this->ownIds = [$id];
    [$question] = paySession()->send('Once more.')->pendingApprovals();

    expect($question->toolCallId)->toBe($id)
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payAnswer($way, [[$question->approvalId, true]]))->toBeNull()
        ->and($this->paid)->toBe(['ALICE', 'ALICE']);
    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE', 'ALICE']);
})->with('recorded again ways');
