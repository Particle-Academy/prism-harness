<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use JsonException;
use LogicException;

/**
 * The one classification of the provider content a host may store from an
 * assistant turn and replay later, read from resources/stored-item-kinds.json
 * (a byte-identical copy of the canonical file, which the harness applies
 * itself before anything of a turn is stored or sent).
 *
 * Each stored entry (an Anthropic content block, an OpenAI Responses output
 * item) is one of the file's classes. Content that is a call or result the
 * client runs or answers, content only a user turn carries, a kind the file
 * does not list (by the provider's unknown rule) and a malformed entry are
 * refused: such a step is not received, and is not replayed.
 *
 * @internal
 */
final class StoredItemKinds
{
    /** The classes that refuse the step that holds them. */
    public const REFUSED = ['client_refused', 'user_turn_only', 'unknown_refused', 'malformed_refused'];

    /** The sha256 of the classification's bytes: the shared file's, byte for byte. */
    public const SHA256 = 'b9257808cf35d97fe549d9ba82c58bd8df22cea0d2baa98ced9a7aa11b52ea1c';

    /** The stored field each provider's list classifies. */
    public const FIELDS = ['anthropic' => 'content_blocks', 'openai_responses' => 'output_items'];

    /** @var array<string, mixed>|null */
    private static ?array $list = null;

    /** @var array<string, array<array-key, list<array<string, mixed>>>> the file's kinds by provider and name, in its order */
    private static array $kinds = [];

    /**
     * The file's contents.
     *
     * @return array<string, mixed>
     */
    public static function list(): array
    {
        if (self::$list === null) {
            $bytes = file_get_contents(self::path());
            self::$list = self::decode(is_string($bytes) ? $bytes : '');
        }

        return self::$list;
    }

    /**
     * The classification `$bytes` hold, read only when they are the pinned
     * bytes: a copy a checkout, an editor or a formatter changed (line
     * endings, indentation) is refused, and nothing of it is applied.
     *
     * @return array<string, mixed>
     */
    public static function decode(string $bytes): array
    {
        if (! hash_equals(self::SHA256, hash('sha256', $bytes))) {
            throw new LogicException('The stored item classification does not have its pinned bytes.');
        }
        try {
            $list = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new LogicException('The stored item classification cannot be read.', 0, $failure);
        }
        if (! is_array($list) || ! is_array($list['providers'] ?? null)) {
            throw new LogicException('The stored item classification cannot be read.');
        }

        return $list;
    }

    public static function path(): string
    {
        return dirname(__DIR__, 2).'/resources/stored-item-kinds.json';
    }

    /**
     * Whether a stored field holds an entry that refuses its step.
     *
     * @param  string  $provider  `anthropic` or `openai_responses`
     * @param  callable(array<array-key, mixed>): bool  $ownsCall  whether an entry is one of its turn's tool calls
     */
    public static function refuses(string $provider, mixed $entries, callable $ownsCall): bool
    {
        if ($entries === null) {
            return false;
        }
        if (! is_array($entries) || ! array_is_list($entries)) {
            return true;
        }
        foreach ($entries as $entry) {
            if (in_array(self::classify($provider, $entry, $entries, $ownsCall), self::REFUSED, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The class of one stored entry.
     *
     * @param  string  $provider  `anthropic` or `openai_responses`
     * @param  list<mixed>  $turn  every entry of the same field, `$entry` among them
     * @param  callable(array<array-key, mixed>): bool  $ownsCall
     */
    public static function classify(string $provider, mixed $entry, array $turn, callable $ownsCall): string
    {
        $rules = self::list()['providers'][$provider] ?? null;
        if (! is_array($rules)) {
            throw new LogicException("The stored item classification has no provider {$provider}.");
        }
        if (self::malformed($entry, $rules)) {
            return 'malformed_refused';
        }
        /** @var array<string, mixed> $entry */
        $type = $entry['type'];
        if (! isset(self::$kinds[$provider])) {
            $kinds = [];
            foreach (is_array($rules['kinds'] ?? null) ? $rules['kinds'] : [] as $kind) {
                if (is_array($kind) && is_string($kind['kind'] ?? null)) {
                    $kinds[$kind['kind']][] = $kind;
                }
            }
            self::$kinds[$provider] = $kinds;
        }
        $candidates = self::$kinds[$provider][$type] ?? [];
        if ($candidates !== []) {
            foreach ($candidates as $kind) {
                if (! isset($kind['when']) || self::meets((string) $kind['when'], $entry, $turn, $ownsCall)) {
                    return (string) $kind['class'];
                }
            }

            return 'unknown_refused';
        }

        return self::unknown($entry, $rules);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private static function malformed(mixed $entry, array $rules): bool
    {
        if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
            return true;
        }
        $rule = is_array($rules['malformed'] ?? null) ? $rules['malformed'] : [];
        self::assertFold($rule['key_fold'] ?? null, ['ascii_lowercase']);
        if (($rule['keys_and_type_printable_ascii'] ?? null) !== true || ($rule['applies_to_every_entry'] ?? null) !== true) {
            throw new LogicException('The stored item classification asks for a malformed rule this release does not apply.');
        }
        $typeKey = (string) ($rule['type_key'] ?? 'type');
        $structural = array_map('strval', (array) ($rule['structural_keys'] ?? []));
        $folded = [];
        foreach (array_keys($entry) as $key) {
            $key = (string) $key;
            $fold = self::fold($key);
            if (! self::printable($key) || isset($folded[$fold]) || ($fold !== $key && in_array($fold, [$typeKey, ...$structural], true))) {
                return true;
            }
            $folded[$fold] = true;
        }
        if (! array_key_exists($typeKey, $entry) || ! is_string($entry[$typeKey]) || ! self::printable($entry[$typeKey])) {
            return true;
        }
        $pattern = $rule['type_pattern'] ?? null;

        return is_string($pattern) && preg_match('/'.str_replace('/', '\\/', $pattern).'/', $entry[$typeKey]) !== 1;
    }

    /**
     * The class of a well-formed entry whose kind the file does not list.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $rules
     */
    private static function unknown(array $entry, array $rules): string
    {
        $rule = is_array($rules['unknown'] ?? null) ? $rules['unknown'] : [];
        $decision = is_array($rule['decision'] ?? null) ? $rule['decision'] : [];
        if (isset($decision['any'])) {
            return (string) $decision['any'];
        }
        self::assertFold($rule['key_fold'] ?? null, ['ascii_lowercase']);
        self::assertFold($rule['type_key_fold'] ?? null, ['ascii_lowercase']);
        self::assertFold($rule['type_fold'] ?? null, ['ascii_lowercase', 'remove characters outside a-z and 0-9']);
        if (($rule['any_depth'] ?? null) !== true || ($rule['non_ascii_is_tool_shaped'] ?? null) !== true) {
            throw new LogicException('The stored item classification asks for an unknown rule this release does not apply.');
        }

        return self::toolShaped($entry, $rule)
            ? (string) ($decision['tool_shaped'] ?? 'unknown_refused')
            : (string) ($decision['otherwise'] ?? 'replayed');
    }

    /**
     * Whether `$value`, or anything at any depth inside it, is tool-shaped.
     *
     * @param  array<string, mixed>  $rule
     */
    private static function toolShaped(mixed $value, array $rule): bool
    {
        if (! is_array($value)) {
            return false;
        }
        $keys = [];
        foreach ($value as $key => $member) {
            if (is_string($key)) {
                if (! self::printable($key)) {
                    return true;
                }
                $keys[self::fold($key)] = $member;
            }
        }
        foreach ((array) ($rule['keys_any'] ?? []) as $key) {
            if (array_key_exists((string) $key, $keys)) {
                return true;
            }
        }
        foreach ((array) ($rule['keys_together'] ?? []) as $together) {
            if (is_array($together) && $together !== [] && array_diff(array_map('strval', $together), array_keys($keys)) === []) {
                return true;
            }
        }
        $typeKey = (string) ($rule['type_key'] ?? 'type');
        if (isset($keys[$typeKey]) && is_string($keys[$typeKey])) {
            if (! self::printable($keys[$typeKey])) {
                return true;
            }
            $type = (string) preg_replace('/[^a-z0-9]/', '', self::fold($keys[$typeKey]));
            foreach ((array) ($rule['type_stems'] ?? []) as $stem) {
                if ((string) $stem !== '' && str_contains($type, (string) $stem)) {
                    return true;
                }
            }
        }
        foreach ($value as $member) {
            if (self::toolShaped($member, $rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$entry` meets a kind's condition.
     *
     * @param  array<string, mixed>  $entry
     * @param  list<mixed>  $turn
     * @param  callable(array<array-key, mixed>): bool  $ownsCall
     */
    private static function meets(string $when, array $entry, array $turn, callable $ownsCall): bool
    {
        return match ($when) {
            "it is one of its turn's tool calls: the same id, name and input (keys in any order; an empty list input reads as {})",
            "it holds one of its turn's tool calls" => $ownsCall($entry),
            'its role, when present, is assistant' => ! array_key_exists('role', $entry) || $entry['role'] === 'assistant',
            'its role is present and is not assistant' => array_key_exists('role', $entry) && $entry['role'] !== 'assistant',
            'execution is server' => ($entry['execution'] ?? null) === 'server',
            'execution is not server' => ($entry['execution'] ?? null) !== 'server',
            'environment.type is container_reference and call_id is a non-empty string' => self::hostedShellCall($entry),
            'a provider-run shell_call of the same call_id is in the same turn' => is_string($entry['call_id'] ?? null) && array_filter(
                $turn,
                static fn (mixed $other): bool => is_array($other) && ($other['type'] ?? null) === 'shell_call'
                    && self::hostedShellCall($other) && ($other['call_id'] ?? null) === $entry['call_id'],
            ) !== [],
            'otherwise' => true,
            default => throw new LogicException('The stored item classification has a condition this release does not apply.'),
        };
    }

    /** @param  array<array-key, mixed>  $entry */
    private static function hostedShellCall(array $entry): bool
    {
        $environment = $entry['environment'] ?? null;

        return is_array($environment) && ($environment['type'] ?? null) === 'container_reference'
            && is_string($entry['call_id'] ?? null) && $entry['call_id'] !== '';
    }

    /** Whether every character of `$value` is printable ASCII (U+0020..U+007E). */
    private static function printable(string $value): bool
    {
        return preg_match('/^[\x20-\x7E]*$/D', $value) === 1;
    }

    /** `$value` with A-Z turned to a-z and every other character unchanged. */
    private static function fold(string $value): string
    {
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /** @param  list<string>  $expected */
    private static function assertFold(mixed $fold, array $expected): void
    {
        if ($fold !== null && $fold !== $expected) {
            throw new LogicException('The stored item classification asks for a fold this release does not apply.');
        }
    }
}
