<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * A provider step whose tool calls repeat an id within the step: an id, a
 * result id (a call id), the call id an approval request names, or an
 * approval id. A result names its call only by id, so such a step cannot say
 * which result belongs to which call, and a provider can refuse every later
 * request that replays it.
 *
 * The step is refused when the harness receives it: nothing of the turn is
 * stored, no gated call runs, and the session's next send works. A streamed
 * step is refused before any of its calls runs. A sent or structured step
 * reaches the harness after core has run its ungated calls, so those may have
 * run.
 */
final class DuplicateToolCallId extends RuntimeException implements HasErrorCode
{
    public static function inStep(): self
    {
        return new self('A provider step gave two of its tool calls the same id, so the step was refused and nothing of the turn was stored.');
    }

    #[\Override]
    public function code(): string
    {
        return 'duplicate_tool_call_id';
    }
}
