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
 * is refused with this code when the harness receives it. The run ends, and
 * the session's next send works. A sent or structured step reaches core's
 * refusal after core has run its ungated calls. When one of the turn's tools
 * was started, the turn is stored without the content that cannot be sent
 * back; otherwise nothing of it is. When core refuses the request a resume
 * sends, the decisions it recorded, and a call they approved that ran before
 * that request, stay stored. A stored step core
 * refuses is set aside by
 * {@see PrismHarness::recoverRepeatedIdSteps()}. The core
 * exception is the previous one.
 */
final class UnreplayableStoredContent extends RuntimeException implements HasErrorCode
{
    public static function atReceipt(): self
    {
        return new self('A provider step held content that cannot be sent back, so the run ended there.');
    }

    public static function stored(): self
    {
        return new self('A stored step of the conversation holds provider content that does not match its calls, so nothing was sent. Recover the thread to clear it.');
    }

    /** Core's refusal codes, kept as the code of the refusal they raise. */
    private const CORE_CODES = ['unreplayable_stored_content', 'unresolved_tool_result', 'duplicate_tool_call_id'];

    private string $refusalCode = 'unreplayable_stored_content';

    public static function from(Throwable $refused): self
    {
        $refusal = new self('Core refused to send a step of the conversation back to the provider, so the run ended there.', 0, $refused);
        $code = method_exists($refused, 'code') ? $refused->code() : null;
        if (is_string($code) && in_array($code, self::CORE_CODES, true)) {
            $refusal->refusalCode = $code;
        }

        return $refusal;
    }

    /**
     * unreplayable_stored_content, or the code core refused with:
     * unresolved_tool_result or duplicate_tool_call_id.
     */
    #[\Override]
    public function code(): string
    {
        return $this->refusalCode;
    }
}
