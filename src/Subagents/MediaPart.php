<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Prism\Prism\ValueObjects\Media\Media;

/**
 * One media part as the bound sees it (G-391.1). Language-neutral on
 * purpose: the cross-language corpus describes parts in exactly these fields.
 *
 * - kind: document, audio, video (anything else is refused)
 * - transport: inline (bytes in hand), file_id, url, or text (a text or
 *   chunked document, bounded by its UTF-8 bytes like any other text)
 * - bytes: decoded byte length for inline and text parts, null otherwise
 */
final readonly class MediaPart
{
    public function __construct(
        public string $kind,
        public string $transport,
        public ?int $bytes = null,
        public ?Media $media = null,
        public ?string $identity = null,
    ) {}
}
