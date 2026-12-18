<?php

declare(strict_types=1);

namespace Prism\Harness\Console;

use Illuminate\Console\Command;
use Prism\Harness\Runs\ProcessIdentity;
use Prism\Harness\Runs\RunOwners;
use Prism\Harness\Runs\WorkerRegistry;

/**
 * Write this HOST's heartbeat to the worker registry (G-391.5). Run it on
 * every worker host, as its own scheduled process (never inside a worker, so
 * a worker blocked on a long tool does not stop it):
 *
 *     Schedule::command('harness:workers:beat')->everyMinute();
 *
 * with `host_beat_ttl` comfortably longer than the schedule. Another host's
 * run is reaped only once its host's heartbeat has lapsed.
 */
final class WorkersBeatCommand extends Command
{
    protected $signature = 'harness:workers:beat';

    protected $description = 'Record that this worker host is alive, for the run reaper.';

    public function handle(RunOwners $owners, WorkerRegistry $registry): int
    {
        $installation = $owners->installationId();
        if ($installation === null) {
            $this->components->error('The run reaper is off: set prism-harness.runs.installation_id (HARNESS_INSTALLATION_ID).');

            return self::FAILURE;
        }
        $registry->beat($installation, ProcessIdentity::hostName());
        $this->components->info('Heartbeat written.');

        return self::SUCCESS;
    }
}
