<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Modules\Authorization\Application\Roles\RoleChangeGuard;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\Authorization\Infrastructure\Persistence\Models\UserRole;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\RoleAssignmentGuard;
use App\Shared\Exceptions\BusinessException;

/**
 * The role rules of the role screens (RoleChangeGuard::assertMayAssign), offered to modules that name roles without
 * reading the roles tables.
 */
class GuardedRoleAssignments implements RoleAssignmentGuard
{
    public function __construct(
        private readonly RoleChangeGuard $guard,
        private readonly PermissionChecker $permissions,
    ) {}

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

    public function giveInvited(string $userId, array $roleIds, ?string $invitedBy): array
    {
        $given = [];
        $skipped = [];

        if ($roleIds === []) {
            return ['given' => $given, 'skipped' => $skipped];
        }

        // Whoever can no longer give roles gives none. role.assign is held only by an active member (or the active owner), so
        // this also covers an inviter who was suspended, left the workspace or lost the permission; a role with no
        // permissions in it would pass the rules below for anyone, so it must not be the only thing asked.
        if ($invitedBy === null || ! $this->permissions->allows($invitedBy, 'role.assign')) {
            $reason = $invitedBy === null ? 'inviter_unknown' : 'inviter_may_not_assign';

            return ['given' => $given, 'skipped' => array_map(fn (string $id) => ['role_id' => $id, 'reason' => $reason], $roleIds)];
        }

        $roles = Role::query()->whereIn('id', $roleIds)->get()->keyBy('id');
        foreach ($roleIds as $roleId) {
            $role = $roles->get($roleId);
            if ($role === null) {
                $skipped[] = ['role_id' => $roleId, 'reason' => 'role_missing'];

                continue;
            }

            try {
                $this->guard->assertMayAssign($role, $invitedBy);
            } catch (BusinessException $e) {
                $skipped[] = ['role_id' => $roleId, 'reason' => $e->errorCode];

                continue;
            }

            if (! UserRole::query()->where('user_id', $userId)->where('role_id', $roleId)->exists()) {
                UserRole::query()->create(['user_id' => $userId, 'role_id' => $roleId]);
            }
            $given[] = $roleId;
        }

        return ['given' => $given, 'skipped' => $skipped];
    }
}
