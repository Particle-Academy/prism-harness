<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * A host recorded a result for a call whose approval is not settled: no
 * decision yet, or a no that no run has acted on. Only the approval and the
 * run that resumes it decide that call: nothing is recorded.
 */
final class ApprovalPending extends RuntimeException implements HasErrorCode
{
    public static function forCall(string $toolName): self
    {
        return new self("A tool result names the call to {$toolName}, whose approval is not settled yet, decided or not, so nothing was recorded. Resume or decide the approval instead.");
    }

    #[\Override]
    public function code(): string
    {
        return 'approval_pending';
    }
}
