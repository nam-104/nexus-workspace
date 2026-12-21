<?php

namespace App\Modules\Tenant\Presentation\Console;

use App\Modules\Tenant\Infrastructure\Admin\LargeDataset;
use Illuminate\Console\Command;

/**
 * Adds the data of Phase 2 (positions, teams and their people, invitations, imports and the two people who see employees
 * by the TEAM and the DEPARTMENT scope) to a database that perf:seed already filled, for one that was written before these
 * tables existed. A workspace that already has teams is left as it is, so it can be run again. Only for a development or
 * test machine.
 */
final class PerfSeedOrganizationCommand extends Command
{
    use RefusesOutsideTestMachines;

    protected $signature = 'perf:seed-organization';

    protected $description = 'Add the Phase 2 data to the workspaces of perf:seed (development and test machines only)';

    public function handle(LargeDataset $dataset): int
    {
        if ($this->refusesHere()) {
            return self::FAILURE;
        }

        if (! $dataset->exists()) {
            $this->components->error('There is no data set to add to. Run perf:seed first.');

            return self::FAILURE;
        }

        $summary = $dataset->organization(fn (string $step) => $this->line($step));
        $large = $summary[0];
        $this->components->info(count($summary).' workspaces looked at, '.count(array_filter($summary, fn (array $row): bool => ! $row['skipped'])).' written.');
        $this->table(['Large workspace', ''], [
            ['slug', $large['slug']], ['already had its data', $large['skipped'] ? 'yes' : 'no'],
            ['positions', $large['positions']], ['teams', $large['teams']], ['team members', $large['team_members']],
            ['invitations', $large['invitations']], ['imports', $large['import_jobs']],
        ]);

        return self::SUCCESS;
    }
}
