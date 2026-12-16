<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * The harness left out one or both of its own cache breakpoints for a run
 * (G-391.2), so the request stays within the provider's rules instead of
 * being refused with a 400. Codes only; never prompt text.
 *
 * `dropped` lists `{mark, reason}`: mark `system` (B1) or `conversation` (B2);
 * reason `budget` (the host's marks fill Anthropic's four), `ttl_order` (a
 * longer TTL would follow a shorter one), `host_automatic` (the host already
 * set the moving mark) or `verified_budget` (the projected body still held
 * more than four).
 */
final readonly class CacheMarksDropped
{
    /** @param list<array{mark: string, reason: string}> $dropped */
    public function __construct(
        public string $sessionKey,
        public string $runId,
        public string $provider,
        public string $model,
        public array $dropped,
        public ?string $harnessAgent = null,
    ) {}
}
