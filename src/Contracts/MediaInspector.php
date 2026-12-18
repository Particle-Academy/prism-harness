<?php

declare(strict_types=1);

namespace Prism\Harness\Contracts;

use Prism\Harness\Subagents\MediaUnits;
use Prism\Prism\ValueObjects\Media\Media;

/**
 * Host-owned page and duration truth for a document, audio or video part
 * (G-391.1). The harness ships no media parser: a PDF or audio parser inside
 * it would be a new target for parser exploits and decompression bombs.
 *
 * Optional. Bind it in the container to tighten capped reservations. Return
 * null when the units are unknown. An inspector that throws, or reports a
 * zero, negative or non-finite count, is ignored (the bound falls back to
 * the provider cap or the context window, or the call is refused). One that
 * under-reports is caught at settlement as `budget_overrun`.
 */
interface MediaInspector
{
    public function units(Media $part): ?MediaUnits;
}
