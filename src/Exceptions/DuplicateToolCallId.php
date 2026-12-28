<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * A provider step whose tool calls repeat an id within the step (an id, a
 * result id (a call id), the call id an approval request names, or an
 * approval id) or reuse the call id of an earlier step's call; or a recorded
 * step reusing the id of an earlier step's call or of a call still running,
 * in which case nothing is recorded. A result names its call only by id, so such a step cannot say
 * which result belongs to which call, and a provider can refuse every later
 * request that replays it.
 *
 * The step is refused when the harness receives it, before any of its calls
 * runs: nothing of the step is stored, and the session's next send works. The
 * steps before it are stored when one of their tools was started.
 */
final class DuplicateToolCallId extends RuntimeException implements HasErrorCode
{
    public static function inStep(): self
    {
        return new self('A provider step gave two of its tool calls the same id, so the run ended there.');
    }

    public static function reusedAcrossSteps(): self
    {
        return new self('A recorded step reuses an id of an earlier step\'s call, so nothing was recorded.');
    }

    public static function reusedRunningCall(): self
    {
        return new self('A recorded step reuses the id of a call that is still running, so nothing was recorded.');
    }

    public static function reusedByProviderStep(): self
    {
        return new self('A provider step reuses an id of an earlier step\'s call, so the run ended there.');
    }

    public static function answeredTwice(): self
    {
        return new self('A tool result names a call that already has an outcome, so nothing was recorded. A call has at most one outcome.');
    }

    #[\Override]
    public function code(): string
    {
        return 'duplicate_tool_call_id';
    }
}
