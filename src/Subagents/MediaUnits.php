<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

use Prism\Harness\Contracts\MediaInspector;

/**
 * What a host {@see MediaInspector} reports for one
 * part: pages for a document, seconds for audio and video. Null is unknown.
 * Values are validated where they are used, never trusted here.
 */
final readonly class MediaUnits
{
    public function __construct(
        public int|float|null $pages = null,
        public int|float|null $seconds = null,
    ) {}
}
