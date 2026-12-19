<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

/** The result of {@see MediaInputBound::compute()}. */
final readonly class MediaBound
{
    /**
     * @param  list<MediaPartBound>  $parts
     * @param  list<CallBudgetDiagnostic>  $diagnostics
     */
    public function __construct(
        public int $inputTokens,
        public int $mediaTokens,
        public float $mediaUsd,
        public array $parts,
        public array $diagnostics,
    ) {}

    /** @return array{inputTokens: int, mediaTokens: int, mediaUsd: float, parts: list<array<string, mixed>>, diagnostics: list<string>} */
    public function toArray(): array
    {
        return [
            'inputTokens' => $this->inputTokens,
            'mediaTokens' => $this->mediaTokens,
            'mediaUsd' => $this->mediaUsd,
            'parts' => array_map(fn (MediaPartBound $part): array => $part->toArray(), $this->parts),
            'diagnostics' => array_map(fn (CallBudgetDiagnostic $diagnostic): string => $diagnostic->value, $this->diagnostics),
        ];
    }
}
