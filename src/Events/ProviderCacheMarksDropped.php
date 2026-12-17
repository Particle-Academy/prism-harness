<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * Prism core left out cache marks from a request it was about to send for a
 * run: marks in tool output, which are data and never a breakpoint, and on
 * Anthropic breakpoints its budget gave up. Core's report, passed on as it is.
 * Codes only, never prompt text or tool output.
 *
 * A sibling of {@see CacheMarksDropped}, which reports the marks the HARNESS
 * chose not to place before the request was built; this one reports what core
 * dropped while building it. Dispatched once per core report, so once per
 * request that dropped anything, and never with an empty list.
 *
 * `marks` is core's `DroppedCacheMark::toArray()` for each mark, in core's
 * order: `{origin: tool_output, reason, type, id, step}` for a mark removed
 * from a tool result (`type` is the result block's type, `id` its tool call
 * id), or `{origin: derived|automatic|..., location, reason, step}` for a
 * breakpoint the budget dropped. `step` is the request the marks were dropped
 * from within the provider call: 0 for its first request, one more for each
 * later request of core's tool loop.
 *
 * OBSERVATION ONLY: a listener that throws is reported, and the request is
 * still sent.
 */
final readonly class ProviderCacheMarksDropped
{
    /** @param list<array<string, mixed>> $marks */
    public function __construct(
        public string $sessionKey,
        public string $runId,
        public string $provider,
        public string $model,
        public int $step,
        public array $marks,
        public ?string $harnessAgent = null,
    ) {}
}
