<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

/**
 * Whether a run's owning HOST, or the worker itself, is known to be gone
 * (G-391.5). Asked by the reaper only for a run owned by ANOTHER host: lease
 * age alone never reaps another host's run; it needs a positive death signal.
 *
 * `beat()` is written by a separate heartbeat process on each worker host
 * (`harness:workers:beat`, or a host supervisor writing the same record), so
 * a worker that blocks for twenty minutes on a tool does not stop its host's
 * heartbeat.
 *
 * `verdict()` answers `live`, `expired` (the host's heartbeat has lapsed: a
 * positive death signal), `gone` (a supervisor reports the worker gone: a
 * positive death signal), or `unknown` (never seen: no signal at all). Only
 * `expired` and `gone` reap; `unknown` and `live` leave the run `suspect`.
 * A host supervisor may bind its own registry and answer `gone`.
 */
interface WorkerRegistry
{
    public function beat(string $installationId, string $host): void;

    /** @return 'live'|'expired'|'gone'|'unknown' */
    public function verdict(RunOwner $owner): string;
}
