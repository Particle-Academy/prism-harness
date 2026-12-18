<?php

declare(strict_types=1);

namespace Prism\Harness\Runs;

/**
 * Is a run's owning PROCESS still there? Asked by the reaper only for a run
 * owned by a process on the reaper's own host (G-391.5).
 *
 * Answers `alive`, `gone` or `unknown`. `gone` is a positive death signal and
 * must mean exactly that: the {pid, process start} pair the run recorded no
 * longer exists. A PID that now belongs to another process is `gone` for the
 * owner, never `alive`. When the pair cannot be checked, the answer is
 * `unknown`, and an unknown never reaps.
 *
 * The probe only LOOKS. Nothing in the harness signals or kills a process.
 */
interface RunProbe
{
    /** @return 'alive'|'gone'|'unknown' */
    public function status(RunOwner $owner): string;
}
