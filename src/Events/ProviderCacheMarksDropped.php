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
 * `marks` holds core's keys of each mark, in core's order, read from the
 * mark's own fields: `{origin: tool_output, reason, type, id, step}` for a mark
 * removed from a tool result (`type` is the result block's type, `id` its tool
 * call id), or `{origin: derived|automatic|..., location, reason, step}` for a
 * breakpoint the budget dropped. Codes only: a `type`, `id` or `location` that
 * is not a code (letters, digits, `_ . : -`, 1 to 128 of them) is null, and a
 * mark whose `origin` or `reason` is not one, or whose step is negative, is
 * left out. Each mark's `step` is the request it was dropped from within the
 * provider call: 0 for its first request, one more for each later request of
 * core's tool loop. The event's `step` is the lowest step among its marks.
 *
 * Each request's hook is live only while that request's call is open: one
 * kept from an earlier request, or called after the run has settled, reports
 * nothing.
 *
 * OBSERVATION ONLY: a listener that throws is reported by its class alone,
 * and the request is still sent.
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
