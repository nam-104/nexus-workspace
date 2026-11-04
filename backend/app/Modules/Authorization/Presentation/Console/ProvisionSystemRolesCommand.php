<?php

namespace App\Modules\Authorization\Presentation\Console;

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Shared\Infrastructure\Console\ForEachTenantOptions;
use App\Shared\Infrastructure\Console\RunsForEachTenant;
use Illuminate\Console\Command;

/**
 * Gives every active tenant its built-in roles. Safe to run again: it only creates what is missing and never changes
 * a role the workspace has configured.
 */
final class ProvisionSystemRolesCommand extends Command
{
    use RunsForEachTenant;

    protected $signature = 'authorization:provision-system-roles '.ForEachTenantOptions::SIGNATURE;

    protected $description = 'Create the built-in roles (owner, admin, member) of tenants that lack them';

    public function handle(ProvisionSystemRoles $provision): int
    {
        return $this->runForEachTenant(function (string $tenantId) use ($provision): void {
            $created = $provision();

            $this->components->twoColumnDetail($tenantId, $created === [] ? 'up to date' : 'created '.implode(', ', $created));
        });
    }
}
