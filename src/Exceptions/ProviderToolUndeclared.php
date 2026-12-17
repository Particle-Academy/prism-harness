<?php

declare(strict_types=1);

namespace Prism\Harness\Exceptions;

use InvalidArgumentException;
use Prism\Harness\Contracts\HasErrorCode;

/**
 * A run asked for a provider tool its mode does not declare. A mode's
 * `provider_tools` is the only allow-list: a run may narrow it, never add to
 * it, and never supply a declaration of its own.
 */
final class ProviderToolUndeclared extends InvalidArgumentException implements HasErrorCode
{
    public static function named(string $name): self
    {
        return new self("The provider tool [{$name}] is not declared by this mode. A run may narrow its mode's provider tools, never add one.");
    }

    public static function malformedOverride(): self
    {
        return new self('A run names the provider tools it keeps as a list of declared tool names.');
    }

    #[\Override]
    public function code(): string
    {
        return 'provider_tool_undeclared';
    }
}
