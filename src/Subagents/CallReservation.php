<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

final readonly class CallReservation
{
    /**
     * @param  'text'|'structured'|'stream'  $kind
     * @param  list<CallBudgetDiagnostic>  $diagnostics
     * @param  ?int  $inputTokenBound  the input this reservation covers; actual input above it is a `budget_overrun`
     * @param  list<MediaPartBound>  $media  each media part's bound and its source (G-391.1)
     * @param  float  $mediaUsd  unit-billed media USD reserved, charged in full at settlement
     */
    public function __construct(
        public string $callId,
        public string $provider,
        public string $model,
        public float $worstCaseUsd,
        public string $kind,
        public array $diagnostics = [],
        public ?int $inputTokenBound = null,
        public array $media = [],
        public float $mediaUsd = 0.0,
    ) {}
}
