<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

/**
 * @internal Inline document, audio and video bytes are covered by the media
 * bound (G-391.1), so their base64 is not ALSO charged a token per byte.
 *
 * Deliberately narrow, as for images: a value is discounted only inside a
 * USER message's non-text, non-image block, only when it is exactly one charged part's
 * base64 (or a data URI ending in it), each part at most once and in order.
 * A copy of the same bytes pasted as text stays charged, and so does every
 * byte of framing around the data.
 */
final class ProjectedMediaBytes
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $inline  base64 of the inline user media parts, in request order
     */
    public static function excluded(array $payload, array $inline): int
    {
        if ($inline === []) {
            return 0;
        }
        $next = 0;
        $bytes = 0;
        foreach (['messages', 'input'] as $field) {
            if (! is_array($payload[$field] ?? null)) {
                continue;
            }
            foreach ($payload[$field] as $message) {
                if (! is_array($message) || ($message['role'] ?? null) !== 'user' || ! is_array($message['content'] ?? null)) {
                    continue;
                }
                foreach ($message['content'] as $block) {
                    // Image blocks are matched, and discounted, by ProjectedImageBytes alone.
                    if (! is_array($block) || in_array($block['type'] ?? null, ['text', 'input_text', 'image', 'input_image', 'image_url'], true)) {
                        continue;
                    }
                    for ($index = $next; $index < count($inline); $index++) {
                        if (self::holds($block, $inline[$index])) {
                            $bytes += strlen((string) json_encode($inline[$index])) - 2;
                            $next = $index + 1;
                            break;
                        }
                    }
                }
            }
        }

        return $bytes;
    }

    /** @param array<mixed> $value */
    private static function holds(array $value, string $data): bool
    {
        foreach ($value as $item) {
            if (is_string($item) && ($item === $data || (str_starts_with($item, 'data:') && str_ends_with($item, ';base64,'.$data)))) {
                return true;
            }
            if (is_array($item) && self::holds($item, $data)) {
                return true;
            }
        }

        return false;
    }
}
