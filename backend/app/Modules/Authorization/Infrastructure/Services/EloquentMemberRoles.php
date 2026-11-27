<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Modules\Authorization\Infrastructure\Persistence\Models\UserRole;
use App\Shared\Contracts\MemberRoles;
use Illuminate\Database\Query\Builder;

/**
 * Reads the role grants of the current workspace through UserRole, which the tenant scope and row-level security
 * limit to it: a person's grants in another workspace never show.
 */
class EloquentMemberRoles implements MemberRoles
{
    public function rolesOf(array $userIds): array
    {
        $roles = array_fill_keys($userIds, []);

        if ($userIds === []) {
            return $roles;
        }

        foreach (UserRole::query()->whereIn('user_id', $userIds)->with('role:id,name,code')->get() as $grant) {
            $role = $grant->role;

            // The grant's own foreign key guarantees the role; a missing one is simply not listed.
            if ($role !== null) {
                $roles[$grant->user_id][] = ['id' => (string) $role->id, 'name' => $role->name, 'code' => $role->code];
            }
        }

        foreach ($roles as &$list) {
            usort($list, fn (array $a, array $b) => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);
        }

        return $roles;
    }

    public function narrowToHolders(Builder $query, string $tenantIdColumn, string $userIdColumn, string $roleId): void
    {
        $grants = (new UserRole)->getTable();

        // A plain query builder, so the BelongsToTenant scope is not attached here. The workspace is kept by the join on
        // the caller's tenant column (the primary key (tenant_id, user_id, role_id) and the index (tenant_id, role_id) serve
        // it) and, underneath, by the row-level security of user_roles: a grant of another workspace never matches.
        $query->whereExists(fn (Builder $holders) => $holders
            ->selectRaw('1')
            ->from($grants)
            ->whereColumn("{$grants}.tenant_id", $tenantIdColumn)
            ->whereColumn("{$grants}.user_id", $userIdColumn)
            ->where("{$grants}.role_id", $roleId));
    }
}
