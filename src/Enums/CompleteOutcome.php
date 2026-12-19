<?php

declare(strict_types=1);

namespace Prism\Harness\Enums;

use Prism\Harness\Sessions\Session;

/**
 * What {@see Session::completeTool()} did (G-391.6 A).
 *
 * `unknown` covers a malformed, forged, guessed or another session's
 * capability alike, so a caller learns nothing about which it was.
 */
enum CompleteOutcome: string
{
    case Ok = 'ok';

    case Unknown = 'unknown';

    case Expired = 'expired';

    case AlreadyDone = 'already_done';
}
