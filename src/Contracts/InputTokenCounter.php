<?php

declare(strict_types=1);

namespace Prism\Harness\Contracts;

use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;

/**
 * Optional exact-count hook (G-391.1), used only for a model whose price
 * entry sets `countPolicy: 'provider'`. The harness asks it for the count of
 * a request holding ONE media part, and the result can only LOWER a bound
 * that is already safe: `min(structural, ceil(count x (1 + countMargin)))`.
 *
 * Null, a throw, or a negative or non-integral count falls back to the
 * structural bound and never refuses the call. Counts are cached per run,
 * never globally, so a count cannot tell one tenant what another sent.
 */
interface InputTokenCounter
{
    public function count(TextRequest|StructuredRequest $request): ?int;
}
