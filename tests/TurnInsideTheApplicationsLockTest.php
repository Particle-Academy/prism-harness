<?php

declare(strict_types=1);

use Prism\Harness\Exceptions\SessionLocked;
use Prism\Harness\Sessions\Session;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\ToolApprovalResponse;

require_once __DIR__.'/Support/AskedPayments.php';

// Every turn takes the session's lock itself. One started inside the lock the
// application holds is refused, and an answer given there is not used up.

beforeEach(function (): void {
    paySetUp($this);
    $this->names = ['ALICE'];
});

/** What a turn started inside the application's own lock ends with, or null. */
function turnInsideTheLock(Closure $turn, bool $sameObject): ?Throwable
{
    return paySession()->lock(static function (Session $locked) use ($turn, $sameObject): ?Throwable {
        try {
            $turn($sameObject ? $locked : paySession());
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    });
}

it('refuses a new turn inside the application\'s own lock, sends and stores nothing, and takes it outside', function (string $way, bool $sameObject): void {
    $turn = static fn (Session $session): mixed => match ($way) {
        'send' => $session->send('go'),
        'sendStructured' => $session->sendStructured('go', new ObjectSchema('answer', 'The answer', [new StringSchema('text', 'Text')], ['text'])),
        'stream' => iterator_to_array($session->stream('go'), false),
        'streamSteps' => iterator_to_array($session->streamSteps('go'), false),
    };
    $told = turnInsideTheLock($turn, $sameObject);
    $requests = $this->requests;
    $stored = paySession()->thread()->storedMessages()->count();
    $run = paySession()->run();
    // The faked stream answers with a text only.
    $this->names = [];
    paySession()->send('go');

    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and($requests)->toBe([])
        ->and($stored)->toBe(0)
        ->and($run)->toBeNull()
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1);
})->with(['send', 'sendStructured', 'stream', 'streamSteps'])->with(['the locked object' => [true], 'another object' => [false]]);

it('runs nothing for an answer given inside the application\'s own lock, and the same answer runs the call once outside it', function (string $way, bool $sameObject): void {
    [$alice] = payAsk();
    $answer = static fn (Session $session): mixed => match ($way) {
        'approve()' => $session->approve($alice),
        'decide()' => $session->decide([new ToolApprovalResponse($alice, true)]),
        'streamDecision()' => iterator_to_array($session->streamDecision([new ToolApprovalResponse($alice, true)]), false),
    };
    $told = turnInsideTheLock($answer, $sameObject);
    [$paid, $requests, $stored] = [$this->paid, count($this->requests), payStored()];
    $answer(paySession());
    $after = $this->paid;
    $answer(paySession());

    expect($told)->toBeInstanceOf(SessionLocked::class)
        ->and($paid)->toBe([])
        ->and($requests)->toBe(1)
        // approve() and decide() store the answer before they ask for the lock.
        ->and($stored)->toBe($way === 'streamDecision()' ? [] : [[$alice, true]])
        ->and($after)->toBe(['ALICE'])
        ->and($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);
})->with(['approve()', 'decide()', 'streamDecision()'])->with(['the locked object' => [true], 'another object' => [false]]);

it('runs the call at the next turn after an answer that was stored inside the lock, without a second answer', function (): void {
    [$alice] = payAsk();
    turnInsideTheLock(static fn (Session $session): mixed => $session->decide([new ToolApprovalResponse($alice, true)]), true);
    paySession()->send('');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);
});
