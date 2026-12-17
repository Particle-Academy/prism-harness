<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use Prism\Prism\ValueObjects\ToolCall;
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
    /** The refused approved call's own result (`%s`: the tool), as the ports record it. */
    public const REFUSED_RESULT = 'Not run: this call to %s is not authorized.';

    /** Each LATER call of the refused call's step (G-492): one fixed text in every language. */
    public const LATER_CALL_RESULT = 'Not run: an earlier call in this step was refused by the tool authorization policy, and the subagent run ended.';

    /** @var list<ToolCall> later calls of the step, answered durably, still to be announced as denied */
    private array $ended = [];

    /**
     * The later calls of the step this refusal ended, once their answers are
     * recorded (G-492). Read by the runtime, which announces each as denied
     * by `policy` before the run's RunFailed.
     *
     * @internal
     *
     * @param  list<ToolCall>  $calls
     */
    public function ended(array $calls): void
    {
        $this->ended = $calls;
    }

    /**
     * @internal
     *
     * @return list<ToolCall>
     */
    public function endedCalls(): array
    {
        return $this->ended;
    }

    public static function forTool(string $tool): self
    {
        return new self("This call to [{$tool}] was refused by the tool authorization policy.");
    }

    public function code(): string
    {
        return 'call_not_authorized';
    }
}
