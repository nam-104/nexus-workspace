<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Modules\Authorization\Application\Roles\RoleChangeGuard;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Shared\Contracts\RoleAssignmentGuard;

/**
 * The role rules of the role screens (RoleChangeGuard::assertMayAssign), offered to modules that name roles without
 * reading the roles tables.
 */
class GuardedRoleAssignments implements RoleAssignmentGuard
{
    public function __construct(private readonly RoleChangeGuard $guard) {}

    public function unknownIds(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        // Row-level security and the tenant scope narrow this to the roles of the current workspace.
        $known = array_map('strval', Role::query()->whereIn('id', $roleIds)->pluck('id')->all());

        return array_values(array_diff($roleIds, $known));
    }

    public function assertMayAssign(array $roleIds, string $actorId): void
    {
        foreach (Role::query()->whereIn('id', $roleIds)->get() as $role) {
            $this->guard->assertMayAssign($role, $actorId);
        }
    }
}
