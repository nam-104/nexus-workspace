<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Modules\Authorization\Infrastructure\Persistence\Models\UserRole;
use App\Shared\Contracts\MemberRoles;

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

    public function holders(string $roleId): array
    {
        return array_values(UserRole::query()->where('role_id', $roleId)->pluck('user_id')->map(fn ($id) => (string) $id)->all());
    }
}
