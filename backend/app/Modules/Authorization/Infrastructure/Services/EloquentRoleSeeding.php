<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Modules\Authorization\Application\Roles\AssignRoles;
use App\Modules\Authorization\Application\Roles\ManageRoles;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Shared\Contracts\RoleSeeding;
use InvalidArgumentException;

/**
 * Seeds roles through ManageRoles and AssignRoles, acting as the owner of the workspace, so nothing here writes a role
 * table by itself and every change is audited like one made on a screen.
 */
class EloquentRoleSeeding implements RoleSeeding
{
    public function __construct(
        private readonly ManageRoles $roles,
        private readonly AssignRoles $assignments,
    ) {}

    public function ensureRole(string $ownerId, string $code, string $name, array $grants = []): string
    {
        $role = Role::query()->where('code', $code)->first();

        if ($role === null) {
            $role = $this->roles->create($name, $code);
            $this->roles->replacePermissions($role, $ownerId, $grants);
        }

        return (string) $role->id;
    }

    public function give(string $ownerId, string $userId, string $roleCode): void
    {
        $role = Role::query()->where('code', $roleCode)->first();

        if ($role === null) {
            throw new InvalidArgumentException("This workspace has no role with the code [{$roleCode}].");
        }

        $held = $this->assignments->rolesOf($userId)->map(fn (Role $held) => (string) $held->id)->all();

        $this->assignments->replace($ownerId, $userId, array_values(array_unique([...$held, (string) $role->id])));
    }
}
