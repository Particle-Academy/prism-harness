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
    /** The most characters of a refused name the message repeats. */
    public const SHOWN_NAME_LIMIT = 128;

    public static function named(string $name): self
    {
        return new self('The provider tool ['.self::shown($name)."] is not declared by this mode. A run may narrow its mode's provider tools, never add one.");
    }

    /**
     * The name as the message repeats it. The host chose it, so it is capped
     * at 128 characters, then every C0 and C1 control, DEL, line and
     * paragraph separator, bidi control and BOM is written as `\uXXXX`
     * (lowercase hex): a name can neither forge a log line nor reorder the
     * text around it. The same rule, in the same order, in every language.
     */
    private static function shown(string $name): string
    {
        $name = mb_substr(mb_scrub($name, 'UTF-8'), 0, self::SHOWN_NAME_LIMIT, 'UTF-8');

        return (string) preg_replace_callback(
            '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u',
            static fn (array $match): string => sprintf('\\u%04x', mb_ord($match[0], 'UTF-8')),
            $name,
        );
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
