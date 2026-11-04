<?php

namespace App\Modules\Authorization\Application\Roles;

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Domain\SystemRole;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;

/**
 * Gives the current tenant its built-in roles (Owner, Admin, Member). Runs inside the tenant context: tenant creation
 * (P1-12) calls it, and authorization:provision-system-roles does it for tenants that already exist.
 *
 * Only a missing role is created, with the catalog defaults. A role that exists is left exactly as the workspace
 * configured it, so running this again never undoes a customisation. Owner receives no permission rows: the owner
 * flag (tenant_users.is_owner) grants everything.
 */
final class ProvisionSystemRoles
{
    /**
     * @return list<string> codes of the roles it created
     */
    public function __invoke(): array
    {
        return DB::transaction(function (): array {
            $created = [];

            foreach (SystemRole::cases() as $system) {
                $existing = Role::query()->where('code', $system->value)->first();

                if ($existing !== null) {
                    if (! $existing->is_system) {
                        throw new BusinessException('role_code_reserved', "A custom role already uses the code [{$system->value}] of a built-in role.", 409);
                    }

                    continue;
                }

                $role = new Role(['name' => $system->label(), 'code' => $system->value]);
                $role->is_system = true;
                $role->save();

                $this->grantDefaults($role, $system);
                $created[] = $system->value;
            }

            return $created;
        });
    }

    private function grantDefaults(Role $role, SystemRole $system): void
    {
        $scopes = [];
        foreach (PermissionCatalog::all() as $definition) {
            if (($scope = $definition->defaultFor($system)) !== null) {
                $scopes[$definition->code] = $scope;
            }
        }

        if ($scopes === []) {
            return;
        }

        $grants = [];
        foreach (Permission::query()->active()->whereIn('action', array_keys($scopes))->get(['id', 'action']) as $permission) {
            $grants[$permission->id] = ['data_scope' => $scopes[$permission->action]];
        }

        $role->permissions()->attach($grants);
    }
}
