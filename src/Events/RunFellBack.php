<?php

declare(strict_types=1);

namespace Prism\Harness\Events;

/**
 * A step's call failed on an availability failure and the step is being
 * tried on the next binding the host listed (G-391.6).
 *
 * `reason` is one of `rate_limited`, `overloaded`, `server_error`,
 * `connection` or `stalled`. A switch loses the provider's prompt cache:
 * `cacheLost` says so, rather than hiding the cost. `primaryMayStillBill`
 * is true when the abandoned call may still be billed by its provider (a
 * `stalled` call cut off mid-stream), so a ledger counts both calls.
 *
 * Bindings are `{provider, model, account}`; nothing else, and never a
 * credential.
 */
final readonly class RunFellBack extends HarnessEvent
{
    /**
     * @param  array{provider: string, model: string, account: ?string}  $from
     * @param  array{provider: string, model: string, account: ?string}  $to
     */
    public function __construct(
        string $sessionKey,
        string $runId,
        public array $from,
        public array $to,
        public string $reason,
        public bool $primaryMayStillBill,
        public bool $cacheLost = true,
        ?string $parentRunId = null,
        ?string $rootRunId = null,
        ?string $harnessAgent = null,
    ) {
        parent::__construct($sessionKey, $runId, $parentRunId, $rootRunId, $harnessAgent);
    }
}
