<?php

namespace App\Modules\Tenant\Presentation\Console;

use App\Modules\Tenant\Application\Tenants\CreateTenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Workspaces for the browser tests that run against the real backend (frontend/tests/e2e-real). Each slug that is not
 * taken becomes a workspace owned by the given account, through the same use case as POST /admin/tenants; the account
 * is created (and mailed its invitation) the first time, and keeps a password nobody knows until the test sets one
 * through the reset link, so no password is written anywhere here. Running it again changes nothing that exists.
 *
 * Only for a development or test machine: it refuses to run anywhere else.
 */
final class E2eSeedCommand extends Command
{
    use RefusesOutsideTestMachines;

    protected $signature = 'e2e:seed {email : The account that owns the workspaces} {slugs* : Slugs of the workspaces to create}';

    protected $description = 'Create workspaces for the end-to-end browser tests (development and test machines only)';

    public function handle(CreateTenant $createTenant): int
    {
        if ($this->refusesHere()) {
            return self::FAILURE;
        }

        $email = (string) $this->argument('email');

        foreach ((array) $this->argument('slugs') as $slug) {
            $slug = (string) $slug;

            if (Tenant::query()->where('slug', $slug)->exists()) {
                $this->line("{$slug}: exists");

                continue;
            }

            $createTenant('E2E '.$slug, $slug, $email, 'E2E User');
            $this->line("{$slug}: created");
        }

        return self::SUCCESS;
    }
}
