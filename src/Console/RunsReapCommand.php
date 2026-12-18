<?php

declare(strict_types=1);

namespace Prism\Harness\Console;

use Illuminate\Console\Command;
use Prism\Harness\Runs\RunReaper;

/**
 * End `running` runs whose worker is provably dead (G-391.5). Host-scheduled:
 *
 *     Schedule::command('harness:runs:reap')->everyMinute();
 *
 * Settles records only; it never signals a process. `--dry-run` lists what it
 * would do and changes nothing. Writes the heartbeat `harness:doctor` checks.
 */
final class RunsReapCommand extends Command
{
    protected $signature = 'harness:runs:reap {--dry-run : List the decisions and act on nothing}';

    protected $description = 'End running harness runs whose worker is provably dead.';

    public function handle(RunReaper $reaper): int
    {
        if (! $reaper->enabled()) {
            $this->components->error('The run reaper is off: set prism-harness.runs.installation_id (HARNESS_INSTALLATION_ID).');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        $decisions = $reaper->sweep($dryRun);
        foreach ($decisions as $decision) {
            // The run id and verdict only: a session key names a participant.
            $this->components->twoColumnDetail($decision->runId, $decision->verdict.($decision->reason === null ? '' : ' ('.$decision->reason.')'));
        }
        $count = static fn (string $verdict): int => count(array_filter($decisions, static fn ($d): bool => $d->verdict === $verdict));
        $this->components->info(sprintf('%d reaped, %d reapable, %d suspect, of %d running run(s)%s.',
            $count('reaped'), $count('reapable'), $count('suspect'), count($decisions), $dryRun ? ' (dry run: nothing changed)' : ''));

        return self::SUCCESS;
    }
}
