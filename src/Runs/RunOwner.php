<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

/**
 * Who owns a running run, and until when (G-391.5). Written by beginRun into
 * the run record, under the session's fenced lock, and never read from a
 * thread row: a host row cannot state a run's owner or lease.
 *
 * `leaseUntil` is the WORKER's clock (now + the run's lock TTL when it
 * began). It is a hint the reaper reads with a skew margin, never the
 * authority: the session lock's expiry in the store, by the store's own
 * clock, decides whether the lease is still held.
 */
final readonly class RunOwner
{
    public const LEASE_ID = '/\A[0-9a-f]{32}\z/D';

    public function __construct(
        public ?string $installationId,
        public string $host,
        public int $pid,
        public ?string $processStartedAt,
        public ?string $workerId,
        public string $leaseId,
        public int $leaseUntil,
    ) {}

    /**
     * The owner a run record holds, or null when it holds none or one this
     * runtime could not have written (a record is never repaired into one).
     */
    public static function fromRecord(mixed $owner): ?self
    {
        if (! is_array($owner)) {
            return null;
        }
        $installation = $owner['installation_id'] ?? null;
        $started = $owner['process_started_at'] ?? null;
        $worker = $owner['worker_id'] ?? null;
        if (($installation !== null && ! is_string($installation))
            || ! is_string($owner['host'] ?? null) || $owner['host'] === ''
            || ! is_int($owner['pid'] ?? null) || $owner['pid'] < 0
            || ($started !== null && ! is_string($started))
            || ($worker !== null && ! is_string($worker))
            || ! is_string($owner['lease_id'] ?? null) || preg_match(self::LEASE_ID, $owner['lease_id']) !== 1
            || ! is_int($owner['lease_until'] ?? null)) {
            return null;
        }

        return new self($installation, $owner['host'], $owner['pid'], $started, $worker, $owner['lease_id'], $owner['lease_until']);
    }

    /** @return array{installation_id: ?string, host: string, pid: int, process_started_at: ?string, worker_id: ?string, lease_id: string, lease_until: int} */
    public function toArray(): array
    {
        return [
            'installation_id' => $this->installationId,
            'host' => $this->host,
            'pid' => $this->pid,
            'process_started_at' => $this->processStartedAt,
            'worker_id' => $this->workerId,
            'lease_id' => $this->leaseId,
            'lease_until' => $this->leaseUntil,
        ];
    }
}
