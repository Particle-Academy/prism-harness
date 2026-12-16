<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use InvalidArgumentException;
use Prism\Harness\Contracts\HasErrorCode;

/** A run asked for more caching than its mode allows (G-391.2). A run narrows a policy, never widens it. */
final class CachePolicyWidened extends InvalidArgumentException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct('A run may narrow its mode\'s cache policy, never widen it.');
    }

    #[\Override]
    public function code(): string
    {
        return 'cache_policy_widened';
    }
}
