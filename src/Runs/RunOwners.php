<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

/**
 * Builds the owner a beginning run records (G-391.5): this installation, this
 * process, a fresh lease id, and the lease's end on this worker's clock.
 *
 * @internal
 */
final class RunOwners
{
    public function __construct(
        private readonly Clock $clock,
        private readonly ?string $installationId,
        private readonly ?string $workerId,
        private readonly ?ProcessIdentity $process = null,
    ) {}

    /** Whether this installation reaps: an installation id is configured. */
    public function enabled(): bool
    {
        return $this->installationId !== null;
    }

    public function installationId(): ?string
    {
        return $this->installationId;
    }

    public function owner(int $leaseSeconds): RunOwner
    {
        $process = $this->process ?? ProcessIdentity::current();

        return new RunOwner($this->installationId, $process->host, $process->pid, $process->processStartedAt,
            $this->workerId, bin2hex(random_bytes(16)), $this->clock->now() + max(1, $leaseSeconds));
    }

    /** Where a lease renewed now for `$leaseSeconds` ends, on this worker's clock. */
    public function leaseUntil(int $leaseSeconds): int
    {
        return $this->clock->now() + max(1, $leaseSeconds);
    }
}
