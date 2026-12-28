<?php

require_once __DIR__.'/Support/AskedPayments.php';

// This file does not declare strict types, on purpose: PHP then turns a value
// into the type a method asks for, as it does in many applications.

beforeEach(fn () => paySetUp($this));

it('approves only with a clear yes from a file without strict types', function (mixed $value, bool $runs): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();

    paySession()->approve($alice, $value);

    expect($this->paid)->toBe($runs ? ['ALICE'] : [])
        ->and(payStored())->toBe([[$alice, $runs]])
        ->and($this->requests)->toHaveCount(2);

    paySession()->send('next');

    expect($this->paid)->toBe($runs ? ['ALICE'] : []);
})->with([
    'true' => [true, true],
    'the number 1' => [1, true],
    'the text "1"' => ['1', true],
    'false' => [false, false],
    'the number 0' => [0, false],
    'the text "0"' => ['0', false],
    'the number 1.0' => [1.0, false],
    'the number 2' => [2, false],
    'the text "true"' => ['true', false],
    'the text "yes"' => ['yes', false],
    'the text "false"' => ['false', false],
    'the text "no"' => ['no', false],
    'an empty text' => ['', false],
    'null' => [null, false],
    'an empty list' => [[], false],
    'a list with true' => [[true], false],
    'an object' => [(object) ['yes' => true], false],
]);

it('approves when no value is given, from a file without strict types', function (): void {
    $this->names = ['ALICE'];
    [$alice] = payAsk();

    paySession()->approve($alice);

    expect($this->paid)->toBe(['ALICE']);
});
