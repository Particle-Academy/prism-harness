<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use stdClass;

/**
 * A stored thread row's payload, read back.
 *
 * Rows are stored as JSON. Read as PHP arrays, an empty JSON object `{}` and
 * an empty list `[]` become the same `[]`, and an object keyed `0`, `1`, ...
 * in order becomes a list, so a turn replayed from storage could send a list
 * where the provider's reply, or a tool's output, held an object.
 *
 * So the parts of a row that are replayed to the provider as they were
 * stored are read with their container types kept:
 *
 *  - an assistant turn's provider content and a tool result's output: a JSON
 *    object comes back as a `stdClass` when an array cannot hold it as an
 *    object (it is empty, or keyed `0`, `1`, ... in order) and as an
 *    associative array otherwise; every list stays a list. The tool output
 *    itself is an array, as core's ToolResult holds one, so only what is
 *    nested inside it can be an object;
 *  - a tool call's arguments, when reading them as arrays would lose a
 *    container type: they come back as the JSON text they were stored as, so
 *    core decodes them for the wire with their container types and for a
 *    handler, an approval check or a binding as the same arrays as before;
 *  - a tool result's artifact metadata: see {@see self::withArtifactMetadata()}.
 *
 * An assistant turn's `citations` and `provider_tool_calls` are lists by
 * definition, so a stored object keyed `0`, `1`, ... in order there reads as
 * the list it is.
 *
 * Everything else in the row, the harness's own fields, is read as plain
 * arrays, as before.
 */
final class StoredPayload
{
    /** The keys of an assistant turn's additional content that hold a list core builds: read as a list. */
    private const LISTS = ['citations', 'provider_tool_calls'];

    /**
     * @return array<array-key, mixed>
     */
    public static function decode(string $type, mixed $raw): array
    {
        if (! is_string($raw)) {
            return is_array($raw) ? $raw : [];
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return [];
        }

        $objects = json_decode($raw);

        if ($type === MessageMapper::TYPE_ASSISTANT) {
            if (is_array($payload['additional_content'] ?? null)) {
                foreach (array_keys($payload['additional_content']) as $key) {
                    $value = self::field(self::field($objects, 'additional_content'), $key);
                    if (is_array($value) || $value instanceof stdClass) {
                        $kept = self::kept($value);
                        // A list by definition, which core indexes as one: an
                        // object keyed 0, 1, ... in order there is that list.
                        $payload['additional_content'][$key] = $kept instanceof stdClass && in_array($key, self::LISTS, true)
                            ? get_object_vars($kept)
                            : $kept;
                    }
                }
            }
            if (is_array($payload['tool_calls'] ?? null)) {
                foreach ($payload['tool_calls'] as $index => $call) {
                    $text = is_array($call) && is_array($call['arguments'] ?? null)
                        ? self::argumentsText(self::field(self::field(self::field($objects, 'tool_calls'), $index), 'arguments'), $call['arguments'])
                        : null;
                    if ($text !== null) {
                        $payload['tool_calls'][$index]['arguments'] = $text;
                    }
                }
            }
        }

        if ($type === MessageMapper::TYPE_TOOL_RESULT && is_array($payload['tool_results'] ?? null)) {
            foreach ($payload['tool_results'] as $index => $result) {
                $output = self::field(self::field(self::field($objects, 'tool_results'), $index), 'result');
                if (is_array($result) && (is_array($output) || $output instanceof stdClass)) {
                    // An array at the top, as a ToolResult holds one.
                    $payload['tool_results'][$index]['result'] = array_map(self::kept(...), $output instanceof stdClass ? get_object_vars($output) : $output);
                }
            }
            $payload = self::withArtifactMetadata($payload, $objects);
        }

        return $payload;
    }

    /**
     * Whether a row's payload is stored, and read back, as it is: what the
     * write's json_encode() and the read's json_decode() both accept, at
     * their own depth.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function fits(array $payload): bool
    {
        $json = json_encode($payload);

        return $json !== false && self::readable($json);
    }

    /**
     * Whether a row's JSON reads back, as arrays and with its container
     * types alike. json_decode() takes one level less than json_encode()
     * writes, so JSON that was written can still be too deep to read.
     */
    public static function readable(string $json): bool
    {
        return is_array(json_decode($json, true)) && json_decode($json) instanceof stdClass;
    }

    /**
     * A tool result's artifact metadata, read with EVERY object kept an
     * object and every list a list: `{}` stays `{}`, `[]` stays `[]`, and a
     * map whose keys are numbers stays a map. Metadata is the tool's own
     * value, carried as itself, so it reads back as it was stored. Only the
     * metadata itself is an array, as an artifact holds one.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private static function withArtifactMetadata(array $payload, mixed $objects): array
    {
        foreach ($payload['tool_results'] as $index => $result) {
            foreach (is_array($result) && is_array($result['artifacts'] ?? null) ? $result['artifacts'] : [] as $at => $artifact) {
                if (! is_array($artifact) || ! array_key_exists('metadata', $artifact)) {
                    continue;
                }
                $metadata = self::field(self::field(self::field(self::field($objects, 'tool_results'), $index), 'artifacts'), $at);
                $metadata = self::field($metadata, 'metadata');
                if ($metadata instanceof stdClass) {
                    $payload['tool_results'][$index]['artifacts'][$at]['metadata'] = get_object_vars($metadata);
                } elseif (is_array($metadata)) {
                    $payload['tool_results'][$index]['artifacts'][$at]['metadata'] = $metadata;
                }
            }
        }

        return $payload;
    }

    /**
     * Stored tool-call arguments as the JSON text they were stored as, when
     * reading them as arrays (`$plain`) would lose a container type: an empty
     * object nested in them, or one keyed `0`, `1`, ... in order. Null when
     * the arrays say the same, so a call that loses nothing reads as before.
     *
     * Text, not objects: core's ToolCall decodes text for the wire with its
     * container types kept, and for arguments() (what a handler, an approval
     * check and a binding's digest read) as the same arrays `$plain` holds.
     *
     * @param  mixed  $objects  the arguments as decoded with objects kept
     * @param  array<array-key, mixed>  $plain  the same arguments as arrays
     */
    public static function argumentsText(mixed $objects, array $plain): ?string
    {
        if (! $objects instanceof stdClass) {
            return null;
        }
        $kept = json_encode($objects);

        return is_string($kept) && $kept !== json_encode((object) $plain) ? $kept : null;
    }

    /**
     * A value decoded with objects kept, as the replayed parts of a row are
     * read: an object an array cannot hold as an object (empty, or keyed `0`,
     * `1`, ... in order, which an array holds as a list) stays a `stdClass`;
     * every other object is an associative array; every list stays a list.
     */
    private static function kept(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = array_map(self::kept(...), get_object_vars($value));

            return array_is_list($properties) ? (object) $properties : $properties;
        }

        return is_array($value) ? array_map(self::kept(...), $value) : $value;
    }

    /** `$key` of a decoded object's property or a decoded list's element, or null. */
    private static function field(mixed $value, int|string $key): mixed
    {
        if (is_array($value)) {
            return $value[$key] ?? null;
        }

        return $value instanceof stdClass && property_exists($value, (string) $key) ? $value->{(string) $key} : null;
    }
}
