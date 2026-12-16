<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use InvalidArgumentException;
use Prism\Harness\Contracts\HasErrorCode;

/** A run asked for more caching than its mode allows (G-391.2). A run narrows a policy, never widens it. */
final class CachePolicyWidened extends InvalidArgumentException implements HasErrorCode
{
    public function __construct(string $message = 'A run may narrow its mode\'s cache policy, never widen it.')
    {
        parent::__construct($message);
    }

    /** A sensitive mode's context or conversation would sit before a cache mark the host placed. */
    public static function sensitiveContext(): self
    {
        return new self('A sensitive mode\'s context and conversation may not sit before a cache mark; remove the host\'s cache marks after the system prompt from this mode.');
    }

    #[\Override]
    public function code(): string
    {
        return 'cache_policy_widened';
    }
}
