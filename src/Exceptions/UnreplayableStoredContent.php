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
 * share an id. The run ends; nothing of the turn is stored and the session's
 * next send works. A sent or structured step reaches core's refusal after
 * core has run its ungated calls, so those may have run. A stored step core
 * refuses is set aside by
 * {@see PrismHarness::recoverRepeatedIdSteps()}. The core
 * exception is the previous one.
 */
final class UnreplayableStoredContent extends RuntimeException implements HasErrorCode
{
    public static function from(Throwable $refused): self
    {
        return new self('Core refused to send a step of the conversation back to the provider, so the run ended and nothing of the turn was stored.', 0, $refused);
    }

    #[\Override]
    public function code(): string
    {
        return 'unreplayable_stored_content';
    }
}
