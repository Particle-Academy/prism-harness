<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

/** A conservative pre-admission bound, not a tokenizer estimate or reservation. */
final readonly class CallBudgetEstimate
{
    /**
     * @param  list<CallBudgetDiagnostic>  $diagnostics
     * @param  list<MediaPartBound>  $media  each media part's bound and its source (G-391.1)
     * @param  float  $mediaUsd  unit-billed media USD inside worstCaseUsd (per page, per minute), after the multiplier
     */
    public function __construct(
        public int $inputTokenBound,
        public float $worstCaseUsd,
        public array $diagnostics = [],
        public array $media = [],
        public float $mediaUsd = 0.0,
    ) {}
}
