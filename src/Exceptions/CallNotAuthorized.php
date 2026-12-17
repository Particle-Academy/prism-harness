<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * A SUBAGENT's call was refused by the tool authorization policy (G-479).
 *
 * Thrown, not returned, and only inside a child run (a session linked beneath
 * a parent). The parent granted the child its tools; a refusal there withdraws
 * that grant, and is not a per-call decision the child's model may route
 * around by calling something else. The child run fails at the refused call:
 * no tool runs after it, and the child makes no further provider request. A
 * permitted call ordered BEFORE it in the same step has already run, in every
 * language (G-485). The TypeScript and Python ports end the child the same
 * way, with the same code. A top-level run still receives a framed refusal as
 * a tool result.
 *
 * Not retryable: the parent is told so, since running the child again cannot
 * change a policy's decision.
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
