<?php

declare(strict_types=1);

use Prism\Harness\Skills\SkillRegistry;
use Prism\Harness\Support\InjectedInput;

// G-391.4: the cross-language corpus every port drives with the same inputs.

function g3914Corpus(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/Fixtures/harness-step-input.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('spells the blank codepoints and the byte cap as the corpus does', function (): void {
    expect(InjectedInput::BLANK_CODEPOINTS)->toBe(g3914Corpus()['blank_codepoints'])
        ->and(InjectedInput::DEFAULT_MAX_BYTES)->toBe(g3914Corpus()['max_bytes_default']);
});

it('parses declared tools as the corpus pins', function (): void {
    foreach (g3914Corpus()['declared_tools'] as $case) {
        expect(SkillRegistry::parseDeclaredTools($case['contents']))->toBe($case['expected'], $case['name']);
    }
});

it('accepts or refuses injected text as the corpus pins', function (): void {
    foreach (g3914Corpus()['inject_text'] as $case) {
        expect(InjectedInput::textOf($case['text'], InjectedInput::DEFAULT_MAX_BYTES) !== null)->toBe($case['expected'], $case['name']);
    }
});

it('skips only the entries a delivery already recorded, as the corpus pins', function (): void {
    foreach (g3914Corpus()['delivery_dedup'] as $case) {
        expect(InjectedInput::alreadyRecorded($case['entries'], $case['rows']))->toBe($case['expected'], $case['name']);
    }
});
