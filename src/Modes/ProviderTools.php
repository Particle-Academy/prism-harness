<?php

declare(strict_types=1);

namespace Prism\Harness\Modes;

use InvalidArgumentException;
use Prism\Harness\Exceptions\ProviderToolUndeclared;
use Prism\Harness\Sessions\Session;
use Prism\Prism\ValueObjects\ProviderTool;

/**
 * Provider tools (tools the provider runs itself, such as Anthropic's
 * `web_fetch`) on a mode, and a run's narrowing of them.
 *
 *  - OFF unless a mode declares them. The harness has no default provider
 *    tool, no version of its own and no list of known types: the mode's
 *    declaration is the only allow-list, and its `type` reaches core as
 *    declared, for core and the provider to accept or refuse.
 *  - A declaration is copied to plain data ONCE, when the mode is built. A
 *    host's object, a core `ProviderTool` included, is read then and never
 *    held, so nothing the host changes later reaches a request, and every
 *    check reads the copy.
 *  - A tool is identified by its `name`, or by its `type` when it has none,
 *    compared byte for byte. No trimming and no case folding: a near miss is
 *    a different tool, and refused.
 *  - A run names the tools it keeps, nothing more. It cannot pass a
 *    declaration, so it cannot add a tool, change a type or widen an option.
 *  - A subagent's run sends only a tool its parent run sent: the same type,
 *    name and options. The bound is saved with the child and fails closed:
 *    a runner child with none saved, or one that does not read, sends none.
 *
 * @phpstan-type Declaration array{type: string, name: ?string, options: array<string, mixed>}
 */
final class ProviderTools
{
    private const KEYS = ['type', 'name', 'options'];

    private const MAX_DEPTH = 32;

    /**
     * A mode's declared provider tools, as plain data.
     *
     * @return list<Declaration>
     *
     * @throws InvalidArgumentException a malformed declaration, never ignored
     */
    public static function normalise(string $mode, mixed $declared): array
    {
        $malformed = sprintf('Harness mode [%s] declares a malformed provider_tools list: each entry is a type, an optional name and options as a map of plain data.', $mode);
        if (! is_array($declared) || ! array_is_list($declared)) {
            throw new InvalidArgumentException($malformed);
        }

        $tools = [];
        $seen = [];
        foreach ($declared as $entry) {
            if ($entry instanceof ProviderTool) {
                $entry = ['type' => $entry->type, 'name' => $entry->name, 'options' => $entry->options];
            }
            if (! is_array($entry) || array_diff(array_keys($entry), self::KEYS) !== []) {
                throw new InvalidArgumentException($malformed);
            }
            $type = $entry['type'] ?? null;
            $name = $entry['name'] ?? null;
            $options = $entry['options'] ?? [];
            if (! is_string($type) || $type === '' || ($name !== null && (! is_string($name) || $name === ''))
                || ! is_array($options) || ($options !== [] && array_is_list($options))
                // Core spreads the options over `type` and `name`: either key
                // would send a tool other than the one the allow-list matched.
                || array_key_exists('type', $options) || array_key_exists('name', $options)) {
                throw new InvalidArgumentException($malformed);
            }
            /** @var array<string, mixed> $options */
            $options = self::plain($options, 0, $malformed);
            $tool = ['type' => $type, 'name' => $name, 'options' => $options];
            $identity = self::identity($tool);
            if (isset($seen[$identity])) {
                throw new InvalidArgumentException(sprintf('Harness mode [%s] declares the provider tool [%s] twice.', $mode, $identity));
            }
            $seen[$identity] = true;
            $tools[] = $tool;
        }

        return $tools;
    }

    /**
     * A run's override, checked at entry: a list of nonempty names.
     *
     * @return ?list<string>
     *
     * @throws ProviderToolUndeclared
     */
    public static function requested(mixed $names): ?array
    {
        if ($names === null) {
            return null;
        }
        if (! is_array($names) || ! array_is_list($names)) {
            throw ProviderToolUndeclared::malformedOverride();
        }
        foreach ($names as $name) {
            if (! is_string($name) || $name === '') {
                throw ProviderToolUndeclared::malformedOverride();
            }
        }

        return $names;
    }

    /**
     * The provider tools a run in this mode sends: the mode's, narrowed by
     * the run's names. Each name must be one the mode declares. Fresh core
     * objects, in the mode's order, each sent once.
     *
     * @param  ?list<string>  $requested
     * @return list<ProviderTool>
     *
     * @throws ProviderToolUndeclared
     */
    public static function forRun(AgentMode $mode, ?array $requested): array
    {
        return self::objects(self::declaredForRun($mode, $requested));
    }

    /**
     * The declarations a run in this mode sends: the mode's, narrowed by the
     * run's names (see {@see self::forRun()}), as plain data.
     *
     * @param  ?list<string>  $requested
     * @return list<Declaration>
     *
     * @throws ProviderToolUndeclared
     */
    public static function declaredForRun(AgentMode $mode, ?array $requested): array
    {
        $declared = $mode->providerTools;
        if ($requested !== null) {
            $identities = array_map(self::identity(...), $declared);
            foreach ($requested as $name) {
                if (! in_array($name, $identities, true)) {
                    throw ProviderToolUndeclared::named($name);
                }
            }
            $declared = array_values(array_filter($declared, static fn (array $tool): bool => in_array(self::identity($tool), $requested, true)));
        }

        return $declared;
    }

    /**
     * The declarations a run on `$session` in `$mode` sends: the mode's,
     * narrowed by the session's names, then kept within the bound the run
     * that started the session saved on it, when the session is a subagent
     * child ({@see Session::childProviderTools()}).
     *
     * @return list<Declaration>
     *
     * @throws ProviderToolUndeclared
     */
    public static function sentBy(Session $session, AgentMode $mode): array
    {
        return self::within(self::declaredForRun($mode, $session->providerTools()), $session->childProviderTools());
    }

    /**
     * `$tools`, kept only where `$kept` holds the SAME tool: the same type,
     * the same name (or both unnamed) and options equal as data, map key
     * order aside. Sharing a name is not enough: a tool of another type, or
     * with other options (wider or narrower), under a name the bound keeps
     * is a different tool, and left out. Null bounds nothing; it is read
     * only for a session no runner started. Never refused: what the bound
     * does not hold is simply not sent.
     *
     * @param  list<Declaration>  $tools
     * @param  ?list<Declaration>  $kept
     * @return list<Declaration>
     */
    public static function within(array $tools, ?array $kept): array
    {
        if ($kept === null) {
            return $tools;
        }

        return array_values(array_filter($tools, static function (array $tool) use ($kept): bool {
            foreach ($kept as $parent) {
                if (self::same($parent, $tool)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Whether two declarations are the same tool: type, name and options all equal.
     *
     * @param  Declaration  $a
     * @param  Declaration  $b
     */
    public static function same(array $a, array $b): bool
    {
        return $a['type'] === $b['type'] && $a['name'] === $b['name'] && self::sameData($a['options'], $b['options']);
    }

    /**
     * Fresh core objects for these declarations, in their order.
     *
     * @param  list<Declaration>  $declared
     * @return list<ProviderTool>
     */
    public static function objects(array $declared): array
    {
        return array_map(static fn (array $tool): ProviderTool => new ProviderTool($tool['type'], $tool['name'], $tool['options']), $declared);
    }

    /**
     * A stored bound, read: the declarations it holds, or none at all when
     * it does not read as a list of well-formed declarations.
     *
     * @return list<Declaration>
     */
    public static function storedBound(mixed $stored): array
    {
        if (! is_array($stored) || ! array_is_list($stored)) {
            return [];
        }
        try {
            return self::normalise('stored', $stored);
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /** @param  Declaration  $tool */
    public static function identity(array $tool): string
    {
        return $tool['name'] ?? $tool['type'];
    }

    /** Plain data equal as data: a map's key order aside, a list's order kept, scalars strictly. */
    private static function sameData(mixed $a, mixed $b): bool
    {
        if (! is_array($a) || ! is_array($b)) {
            return $a === $b;
        }
        if (count($a) !== count($b) || array_is_list($a) !== array_is_list($b)) {
            return false;
        }
        foreach ($a as $key => $value) {
            if (! array_key_exists($key, $b) || ! self::sameData($value, $b[$key])) {
                return false;
            }
        }

        // Both lists of one length, compared index by index; or both maps
        // of the same keys, compared key by key.
        return true;
    }

    /**
     * A copy holding only plain data: strings, integers, finite floats,
     * booleans, null and arrays of them. Anything else, an object above all,
     * is refused rather than read later.
     */
    private static function plain(mixed $value, int $depth, string $malformed): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException($malformed);
        }
        if (is_array($value)) {
            $copy = [];
            foreach ($value as $key => $child) {
                $copy[$key] = self::plain($child, $depth + 1, $malformed);
            }

            return $copy;
        }
        if (is_float($value) && ! is_finite($value)) {
            throw new InvalidArgumentException($malformed);
        }
        if ($value === null || is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }

        throw new InvalidArgumentException($malformed);
    }
}
