<?php

declare(strict_types=1);

use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Subagents\MediaInputBound;
use Prism\Harness\Subagents\MediaPart;
use Prism\Harness\Subagents\MediaUnits;

/**
 * The cross-language media-bound corpus (G-391.1).
 *
 * This package is the REFERENCE: this file proves the corpus has not drifted
 * from the code that recorded it. The TypeScript and Python ports assert the
 * same rows against `mediaInputBound` / `media_input_bound`, so a part one
 * language reserves lower than another, or admits where another refuses,
 * fails a build instead of reaching a capped run.
 */
function mediaBoundCorpus(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/harness-media-bound.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** @param array<string, mixed> $case */
function mediaBoundRow(array $case): array
{
    $parts = [];
    foreach ($case['parts'] as $index => $part) {
        $parts[] = new MediaPart($part['kind'], $part['transport'], $part['bytes'], null, (string) $index);
    }
    $answer = static function (array $answers, string $what): Closure {
        return static function (MediaPart $part) use ($answers, $what): mixed {
            $value = $answers[(int) $part->identity];
            if ($value === 'throws') {
                throw new RuntimeException($what.' failure');
            }

            return $what === 'inspector' && is_array($value) ? new MediaUnits($value['pages'] ?? null, $value['seconds'] ?? null) : $value;
        };
    };
    try {
        return MediaInputBound::compute($parts, $case['price'], $case['provider'], $case['baseTokens'], $case['serverTools'] ?? false,
            isset($case['inspector']) ? $answer($case['inspector'], 'inspector') : null,
            isset($case['counter']) ? $answer($case['counter'], 'counter') : null)->toArray();
    } catch (RunNotPermitted $refused) {
        return ['refused' => $refused->code()];
    }
}

it('reproduces every row of the media-bound corpus', function (): void {
    $corpus = mediaBoundCorpus();
    expect($corpus['suite'])->toBe('harness-media-bound')->and($corpus['cases'])->not->toBeEmpty();
    foreach ($corpus['cases'] as $case) {
        expect(mediaBoundRow($case))->toEqual($case['expected'], $case['id'].': '.$case['title']);
    }
});

it('refuses every row whose part has no justified upper bound', function (): void {
    // The trust-rubric row: a part with no justified bound is refused, never reserved at zero.
    foreach (mediaBoundCorpus()['cases'] as $case) {
        if (isset($case['expected']['parts'])) {
            foreach ($case['expected']['parts'] as $part) {
                expect($part['source'])->toBeIn(['inspector', 'bytes', 'provider_cap', 'context_window', 'counted'])
                    ->and($part['tokens'])->toBeGreaterThan(0, $case['id']);
            }
        }
    }
});
