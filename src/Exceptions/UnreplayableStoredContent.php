<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use RuntimeException;
use Throwable;

/**
 * Core refused to send part of the conversation back to the provider: a
 * stored step whose content does not match its calls, or a step whose calls
 * share an id. A provider step whose content names calls other than its own
 * is refused with this code when the harness receives it, before anything of
 * the turn is stored. The run ends; nothing of the turn is stored and the session's
 * next send works. A sent or structured step reaches core's refusal after
 * core has run its ungated calls, so those may have run. When core refuses
 * the request a resume sends, the decisions it recorded, and a call they
 * approved that ran before that request, stay stored. A stored step core
 * refuses is set aside by
 * {@see PrismHarness::recoverRepeatedIdSteps()}. The core
 * exception is the previous one.
 */
final class UnreplayableStoredContent extends RuntimeException implements HasErrorCode
{
    public static function atReceipt(): self
    {
        return new self('A provider step held content naming calls other than its own, so the step was refused and nothing of the turn was stored.');
    }

    public static function stored(): self
    {
        return new self('A stored step of the conversation holds provider content that does not match its calls, so nothing was sent. Recover the thread to clear it.');
    }

    public static function from(Throwable $refused): self
    {
        return new self('Core refused to send a step of the conversation back to the provider, so the run ended before the provider was asked.', 0, $refused);
    }

    #[\Override]
    public function code(): string
    {
        return 'unreplayable_stored_content';
    }
}
