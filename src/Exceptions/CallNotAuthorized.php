<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * A SUBAGENT's call was refused by the tool authorization policy (G-479).
 *
 * Thrown, not returned, and only inside a child run. The parent granted the
 * child its tools; a refusal there withdraws that grant, and is not a per-call
 * decision the child's model may route around by calling something else. The
 * child run fails, makes no further provider request, and runs no other tool.
 * The TypeScript and Python ports end the child the same way, with the same
 * code. A top-level run still receives a framed refusal as a tool result.
 */
final class CallNotAuthorized extends RuntimeException implements HasErrorCode
{
    public static function forTool(string $tool): self
    {
        return new self("This call to [{$tool}] was refused by the tool authorization policy.");
    }

    public function code(): string
    {
        return 'call_not_authorized';
    }
}
