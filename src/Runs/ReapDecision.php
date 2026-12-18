<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

/**
 * What the reaper decided about one `running` run (G-391.5).
 *
 * verdict:
 *  - `reaped`    ended by the reaper (status `failed`, failure `reaped`; or
 *                `cancelled` when a cancel was already requested for it)
 *  - `reapable`  would be reaped; `--dry-run` acted on nothing
 *  - `suspect`   its lease has expired but there is no positive death signal:
 *                reported, never ended
 *  - `live`      its lease has not expired (by the worker's lease plus the
 *                skew margin)
 *  - `held`      its session lock is held (the run itself, or a resume)
 *  - `parked`    it is waiting on a person's decision: never reaped
 *  - `not_ours`  another installation's run, or one with no owner: untouched
 *  - `gone`      it is no longer running as indexed
 *
 * reason (for `reaped`/`reapable`/`suspect`): `process_gone`, `host_expired`,
 * `worker_gone`, `process_alive`, `process_unknown`, `host_live`,
 * `host_unknown`; null otherwise.
 */
final readonly class ReapDecision
{
    public function __construct(
        public string $sessionKey,
        public string $runId,
        public string $verdict,
        public ?string $reason = null,
    ) {}

    /** @return array{session_key: string, run_id: string, verdict: string, reason: ?string} */
    public function toArray(): array
    {
        return ['session_key' => $this->sessionKey, 'run_id' => $this->runId, 'verdict' => $this->verdict, 'reason' => $this->reason];
    }
}
