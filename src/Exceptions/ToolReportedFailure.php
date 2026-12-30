<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use Prism\Prism\ValueObjects\ToolError;
use RuntimeException;

/**
 * Carries a tool's ToolError out of the handler of its guard, which can return
 * only a result: core takes a ToolError from a handler for a wrong type.
 *
 * @internal
 */
final class ToolReportedFailure extends RuntimeException
{
    public function __construct(public readonly ToolError $error)
    {
        parent::__construct($error->message);
    }
}
