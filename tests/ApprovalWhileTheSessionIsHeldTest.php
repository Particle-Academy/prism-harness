<?php

declare(strict_types=1);

use Prism\Harness\Exceptions\SessionLocked;

require_once __DIR__.'/Support/AskedPayments.php';

// While another request holds the session, an approval is answered with
// SessionLocked and its call does not run. decide() has stored it by then,
// streamDecision() has not.

beforeEach(fn () => paySetUp($this));

it('does not run a call approved while the session is held until the session is free', function (string $way, bool $stored, bool $again): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();

    expect(payWhileHeld(static fn (): ?Throwable => payAnswer($way, [[$alice, true]])))->toBeInstanceOf(SessionLocked::class)
        ->and($this->paid)->toBe([])
        ->and($this->requests)->toHaveCount(1)
        ->and(payStored())->toBe($stored ? [[$alice, true]] : []);

    // The approval given again, or a turn without a prompt.
    $again ? expect(payAnswer($way, [[$alice, true]]))->toBeNull() : paySession()->send('');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);

    paySession()->send('next');

    expect($this->paid)->toBe(['ALICE'])
        ->and(payTold($this))->toBe(['call_1' => 'PAID ALICE']);
})->with([
    'decide(), given again' => ['decide()', true, true],
    'decide(), not given again' => ['decide()', true, false],
    'streamDecision(), given again' => ['streamDecision()', false, true],
]);
