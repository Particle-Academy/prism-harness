<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use JsonException;
use Prism\Harness\Modes\AgentMode;

/**
 * Which subagent a person was asked about. A question names its tool, and a
 * mode can declare another subagent under the same name, or none. So the step
 * that asks is stored with the declaration of each subagent it asks for, and
 * an approval starts only a subagent declared the same way.
 *
 * The stored list is read by every language of the harness: one entry for
 * each tool name, `{"tool": ..., "subagent": ...}`, where `subagent` is the
 * declaration with every field, null for a tool that was no subagent, and
 * false for a declaration JSON cannot hold.
 *
 * @internal
 *
 * @phpstan-type Declaration array<string, string|int|float|bool|null>
 */
final class AskedSubagents
{
    /** The largest whole number every language of the harness reads exactly. */
    private const EXACT = 9007199254740991;

    /**
     * The subagents `$mode` offers a session of `$agent`, by name. A named
     * agent lists its subagents as tools; one it does not list is none.
     *
     * @return array<array-key, Declaration|false>
     */
    public static function of(AgentMode $mode, ?string $agent): array
    {
        $declared = [];
        foreach ($mode->subagents as $subagent) {
            if ($agent === null || in_array($subagent->name, $mode->tools, true)) {
                $declared[$subagent->name] = self::declaration($subagent);
            }
        }

        return $declared;
    }

    /**
     * What is stored beside a step that asks for calls of these tools.
     *
     * @param  list<string>  $tools
     * @param  array<array-key, mixed>  $declared  as of() gives them
     * @return list<array{tool: string, subagent: mixed}>
     */
    public static function entries(array $tools, array $declared): array
    {
        return array_map(static fn (string $tool): array => ['tool' => $tool, 'subagent' => $declared[$tool] ?? null], array_values(array_unique($tools)));
    }

    /**
     * Whether the stored list says that `$tool` was what `$now` is. A list
     * that cannot be read, or has no entry for the tool, does not.
     *
     * @param  Declaration|false|null  $now
     */
    public static function same(mixed $stored, string $tool, array|false|null $now): bool
    {
        if (! is_array($stored) || ! array_is_list($stored)) {
            return false;
        }
        $found = [];
        foreach ($stored as $entry) {
            $name = is_array($entry) ? ($entry['tool'] ?? null) : null;
            if (! is_array($entry) || ! is_string($name) || isset($found[$name])) {
                return false;
            }
            $found[$name] = $entry;
        }
        $entry = $found[$tool] ?? [];

        return count($entry) === 2 && array_key_exists('subagent', $entry) && self::equal($entry['subagent'], $now);
    }

    /**
     * Whether two declarations are the same, as data: the order of the fields
     * says nothing, and a number is equal by its value. One JSON cannot hold
     * equals none, not even itself.
     */
    public static function equal(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        if (! is_array($a) || ! is_array($b) || count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $field => $value) {
            if (! array_key_exists($field, $b)) {
                return false;
            }
            $other = $b[$field];
            $numbers = (is_int($value) || is_float($value)) && (is_int($other) || is_float($other));
            if ($numbers ? (float) $value !== (float) $other : $value !== $other) {
                return false;
            }
        }

        return true;
    }

    /** @return Declaration|false */
    private static function declaration(Subagent $subagent): array|false
    {
        $whole = static fn (?int $number): ?int => $number === null ? null : min($number, self::EXACT);
        $declaration = [
            'description' => $subagent->description,
            'mode' => $subagent->mode,
            'max_steps' => $whole($subagent->budget->maxSteps),
            'max_cost_usd' => $subagent->budget->maxCostUsd,
            'max_seconds' => $whole($subagent->budget->maxSeconds),
            'max_output_tokens_per_call' => $whole($subagent->budget->maxOutputTokensPerCall),
            'max_tool_calls' => $whole($subagent->budget->maxToolCalls),
            'scope' => $subagent->scopeSuffix ?? $subagent->name,
            'provider' => $subagent->provider,
            'model' => $subagent->model,
            'agent' => $subagent->agent,
            'inherit_session_model' => $subagent->inheritSessionModel,
        ];
        try {
            json_encode($declaration, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return $declaration;
    }
}
