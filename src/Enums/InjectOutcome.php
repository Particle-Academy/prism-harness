<?php

declare(strict_types=1);

namespace Prism\Harness\Enums;

/**
 * What `Session::inject()` did (G-391.4). The values are the wire strings
 * every port returns.
 */
enum InjectOutcome: string
{
    /** The message is in the session's durable inbox: the run delivers it at its next step boundary, or the next turn opens with it. */
    case Queued = 'queued';

    /** The run is this session's but is not running: it ended, was cancelled, or is parked on an approval (decide it instead). Nothing changed. */
    case NotRunning = 'not-running';

    /** The run id is not one of this session's runs, or the message is not plain text within the size cap. Nothing changed. */
    case Refused = 'refused';

    /** The inbox already holds as many undelivered messages as it may. Nothing changed. */
    case Full = 'full';

    /** This session's stores cannot hold an inbox another process can see. Nothing changed. */
    case Unsupported = 'unsupported';
}
