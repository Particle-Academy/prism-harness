<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Harness\Contracts\HasErrorCode;
use RuntimeException;

/**
 * Thrown before a request is sent when a replayed assistant row carries a
 * stored tool_use block or function_call item that reuses the id of a call
 * of that row under another tool name. The stored record and the call then
 * disagree about which tool the model called, so the row can be neither sent
 * as stored nor sent without it. Nothing is sent.
 *
 * The code is `unreplayable_stored_content`, the code core gives stored
 * content it cannot replay; the message names no id.
 */
final class UnreplayableStoredContent extends RuntimeException implements HasErrorCode
{
    public function code(): string
    {
        return 'unreplayable_stored_content';
    }

    public static function otherTool(): self
    {
        return new self('A stored tool call in this request names another tool than the call with its id, so the request was not sent.');
    }
}
