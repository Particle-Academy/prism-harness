<?php

declare(strict_types=1);

require_once __DIR__.'/Support/AskedPayments.php';
require_once __DIR__.'/Support/TakingTurns.php';

// Two runs of one process can take turns, each in a fiber of its own. Each
// reads, pays and sends what its own conversation holds, as it does alone.

beforeEach(fn () => paySetUp($this));

/** What the two turns do, one after the other or taking turns: how each ends, who was paid and what was sent. */
function twoTurns(object $test, array $names, ?int $later): array
{
    $test->paid = [];
    $test->requests = [];
    $work = array_map(static fn (string $name): Closure => static function () use ($name): string {
        try {
            iterator_to_array(sessionOf($name)->stream(''), false);
        } catch (Throwable $failure) {
            return $failure::class;
        }

        return 'done';
    }, $names);
    $ends = $later === null ? array_map(static fn (Closure $do): string => $do(), $work) : takingTurns($work, $later);
    $sent = array_map(static fn (array $request): string => (string) json_encode($request['input'] ?? null), $test->requests);
    sort($sent);

    return [$ends, $test->paid, $sent];
}

it('reads each conversation for its own run when two runs take turns', function (): void {
    twoConversations($this, 'Ada', 'Bea');
    $read = static fn (string $name): string => (string) json_encode(sessionOf($name)->thread()->historyToSend());
    $alone = [$read('Ada'), $read('Bea')];
    expect($alone[0])->toContain('ALICE')->not->toContain('BOB')
        ->and($alone[1])->toContain('BOB')->not->toContain('ALICE');

    foreach (range(-3, 3) as $later) {
        expect(takingTurns([static fn (): string => $read('Ada'), static fn (): string => $read('Bea')], $later))->toBe($alone, "the second begins {$later} later");
    }
});

it('pays and sends for each of two runs that take turns what it does alone', function (): void {
    twoConversations($this, 'Ada', 'Bea', true);
    $alone = twoTurns($this, ['Ada', 'Bea'], null);
    expect($alone[1])->toBe(['ALICE']);

    foreach (range(-5, 5) as $later) {
        twoConversations($this, "Ada {$later}", "Bea {$later}", true);
        expect(twoTurns($this, ["Ada {$later}", "Bea {$later}"], $later))->toBe($alone, "the second begins {$later} later");
    }
});
