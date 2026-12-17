<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use JsonException;
use Prism\Prism\Support\Json;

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
        }

        return $payload;
    }
}
