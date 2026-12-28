<?php

declare(strict_types=1);

use Prism\Harness\StartedToolCalls;

// The sentence that names the calls a turn had started. The cases are read
// from a list every language reads; its lines were written by hand.

dataset('started calls', static function (): Generator {
    $list = json_decode((string) file_get_contents(__DIR__.'/Fixtures/started-calls.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach ($list['cases'] as $case) {
        // A PHP text cannot hold one half of such a character.
        if (! ($case['lone_half'] ?? false)) {
            yield $case['case'] => [$case['calls'], $case['line']];
        }
    }
});

it('reads every case of the list but the one a PHP text cannot hold', function (): void {
    $list = json_decode((string) file_get_contents(__DIR__.'/Fixtures/started-calls.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($list['cases'])->toHaveCount(26)
        ->and(array_column(array_filter($list['cases'], static fn (array $case): bool => $case['lone_half'] ?? false), 'case'))->toBe(['half-character']);
});

it('names the started calls', function (array $calls, string $line): void {
    expect(StartedToolCalls::line($calls) ?? '')->toBe($line);
})->with('started calls');

it('writes a byte that is not UTF-8 as a replacement character', function (): void {
    expect(StartedToolCalls::line([['name' => "p\xffy", 'id' => "\xc3"]]))
        ->toBe('These tool calls of this turn were started before the error: p\ufffdy [\ufffd].');
});

it('knows no calls of an error that ended no turn', function (): void {
    expect(StartedToolCalls::of(new RuntimeException('Nothing ran.')))->toBeNull();
});
