<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A listed fallback binding was passed over for a step (G-391.6), with the
 * reason recorded: `non_portable_content` (the conversation carries a
 * provider file id, and nothing is re-uploaded) or `limit_exhausted` (a
 * window read for its account and provider is empty and not yet reset).
 */
final readonly class RunFallbackSkipped extends HarnessEvent
{
    public const NON_PORTABLE = 'non_portable_content';

    public const LIMIT_EXHAUSTED = 'limit_exhausted';

    /** @param array{provider: string, model: string, account: ?string} $binding */
    public function __construct(
        string $sessionKey,
        string $runId,
        public array $binding,
        public string $reason,
        ?string $parentRunId = null,
        ?string $rootRunId = null,
        ?string $harnessAgent = null,
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
