<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use LogicException;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;

/**
 * A write of a stored thread row carrying a key only the harness writes:
 * `unreplayable` or `recovery_denial` (written only by
 * {@see PrismHarness::recoverRepeatedIdSteps()}), or the origin
 * `harness`. A row carrying one is never rewritten either. Nothing is
 * written.
 */
final class ReservedRowKey extends LogicException implements HasErrorCode
{
    public static function in(string $key): self
    {
        return new self("A stored thread row may carry '{$key}' only when the harness writes it, and such a row is never rewritten; nothing was written.");
    }

    #[\Override]
    public function code(): string
    {
        return 'reserved_row_key';
    }
}
