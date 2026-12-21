<?php

namespace App\Modules\Tenant\Presentation\Console;

use App\Modules\Tenant\Infrastructure\Admin\LargeDataset;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Writes the standard large data set for performance measurements (docs/architecture/performance-guidelines.md). Only
 * for a development or test machine; it does not run twice on the same database (reset it with migrate:fresh).
 */
final class PerfSeedCommand extends Command
{
    use RefusesOutsideTestMachines;

    protected $signature = 'perf:seed
        {--tenants=100 : Workspaces to create; the first one is the large one}
        {--members=5000 : Members of the large workspace}
        {--employees=10000 : Employees of the large workspace}
        {--audit=200000 : Audit entries of the large workspace}
        {--small-members=30 : Members (and employees) of each other workspace}
        {--depth=6 : Levels of the department tree of the large workspace}
        {--fan-out=4 : Children of each department of the large workspace}
        {--skip-organization : Leave out the Phase 2 data (positions, teams, invitations, imports), to add it later with perf:seed-organization}
        {--password= : Password of every account (default: the PERF_USER_PASSWORD environment variable)}';

    protected $description = 'Write the large data set for performance measurements (development and test machines only)';

    public function handle(LargeDataset $dataset): int
    {
        if ($this->refusesHere()) {
            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: getenv('PERF_USER_PASSWORD'));

        if ($password === '') {
            $this->components->error('Give a password with --password or the PERF_USER_PASSWORD environment variable.');

            return self::FAILURE;
        }

        if ($dataset->exists()) {
            $this->components->error('The data set is already there. Start from an empty database (php artisan migrate:fresh) to write it again.');

            return self::FAILURE;
        }

        $summary = $dataset->build(
            tenants: max(1, (int) $this->option('tenants')),
            largeMembers: max(1, (int) $this->option('members')),
            largeEmployees: max(1, (int) $this->option('employees')),
            largeAudit: max(0, (int) $this->option('audit')),
            smallMembers: max(1, (int) $this->option('small-members')),
            depth: max(1, (int) $this->option('depth')),
            fanOut: max(1, (int) $this->option('fan-out')),
            passwordHash: Hash::make($password),
            progress: fn (string $step) => $this->line($step),
        );

        if (! $this->option('skip-organization')) {
            $dataset->organization(fn (string $step) => $this->line($step));
        }

        $large = $summary['large'];
        $this->components->info("{$summary['tenants']} workspaces written.");
        $this->table(['Large workspace', ''], [
            ['slug', $large['slug']],
            ['owner (e-mail)', $large['owner']],
            ['members', $large['members']],
            ['employees', $large['employees']],
            ['departments', $large['departments']],
            ['audit entries', $large['audit']],
        ]);

        return self::SUCCESS;
    }
}
