<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use JsonException;
use Prism\Prism\Support\Json;
use stdClass;

/**
 * A stored thread row's payload, read back.
 *
 * Rows are stored as JSON. Read as PHP arrays, an empty JSON object `{}` and
 * an empty list `[]` become the same `[]`, so a turn replayed from storage
 * could send `[]` where the provider's reply, or a tool's output, held `{}`.
 *
 * So the parts of a row that are replayed to the provider as they were
 * stored, an assistant turn's provider content and a tool result's output,
 * are read with their container types kept: an empty object nested in them is
 * a `stdClass`, and every list, empty or not, stays a list. Everything else in
 * the row, the harness's own fields, is read as plain arrays, as before. The
 * replayed value itself is an array, as core sends one, so only what is
 * nested inside it can be an object.
 */
final class StoredPayload
{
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

        try {
            $kept = Json::decode($raw, preservingContainerTypes: true);
        } catch (JsonException) {
            return $payload;
        }
        if (! is_array($kept)) {
            return $payload;
        }

        if ($type === MessageMapper::TYPE_ASSISTANT && is_array($payload['additional_content'] ?? null) && is_array($kept['additional_content'] ?? null)) {
            foreach (array_keys($payload['additional_content']) as $key) {
                if (is_array($kept['additional_content'][$key] ?? null)) {
                    $payload['additional_content'][$key] = $kept['additional_content'][$key];
                }
            }
        }

        if ($type === MessageMapper::TYPE_TOOL_RESULT && is_array($payload['tool_results'] ?? null) && is_array($kept['tool_results'] ?? null)) {
            foreach ($payload['tool_results'] as $index => $result) {
                $output = $kept['tool_results'][$index]['result'] ?? null;
                if (is_array($result) && is_array($kept['tool_results'][$index] ?? null) && is_array($output)) {
                    $payload['tool_results'][$index]['result'] = $output;
                }
            }
            $payload = self::withArtifactMetadata($payload, $raw);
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
    private static function withArtifactMetadata(array $payload, string $raw): array
    {
        $objects = null;
        foreach ($payload['tool_results'] as $index => $result) {
            foreach (is_array($result) && is_array($result['artifacts'] ?? null) ? $result['artifacts'] : [] as $at => $artifact) {
                if (! is_array($artifact) || ! array_key_exists('metadata', $artifact)) {
                    continue;
                }
                $objects ??= json_decode($raw);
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

    /** `$key` of a decoded object's property or a decoded list's element, or null. */
    private static function field(mixed $value, int|string $key): mixed
    {
        if (is_array($value)) {
            return $value[$key] ?? null;
        }

        return $value instanceof stdClass && is_string($key) && property_exists($value, $key) ? $value->{$key} : null;
    }
}
