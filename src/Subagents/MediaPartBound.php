<?php

declare(strict_types=1);

namespace Prism\Harness\Subagents;

/**
 * The bound one media part was reserved at, and which source justified it:
 * inspector, bytes, provider_cap, context_window or counted. Content-free.
 */
final readonly class MediaPartBound
{
    public function __construct(
        public string $kind,
        public string $source,
        public ?int $units,
        public int $tokens,
        public float $usd,
    ) {}

    /** @return array{kind: string, source: string, units: ?int, tokens: int, usd: float} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'source' => $this->source, 'units' => $this->units, 'tokens' => $this->tokens, 'usd' => $this->usd];
    }
}
