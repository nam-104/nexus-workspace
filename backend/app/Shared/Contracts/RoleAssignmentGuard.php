<?php

namespace App\Shared\Contracts;

use App\Shared\Exceptions\BusinessException;

/**
 * The rules about giving roles to people, for modules that give roles without owning them (an invitation names the roles
 * its person will get). Implemented by the Authorization module; runs inside the tenant context and applies the same rules
 * as the role screens: nobody gives a role that reaches further than their own permissions, the admin role only the owner
 * gives, the owner role nobody gives.
 */
interface RoleAssignmentGuard
{
    /**
     * Of the given role ids, the ones that are no role of this workspace.
     *
     * @param  list<string>  $roleIds
     * @return list<string>
     */
    public function unknownIds(array $roleIds): array;

    /**
     * Whether the person may give each of the roles. Roles that do not exist are the caller's business (unknownIds), not
     * this one's.
     *
     * @param  list<string>  $roleIds
     *
     * @throws BusinessException the first role they may not give: 403 role_owner_only, 403 role_exceeds_your_permissions, 422 owner_role_not_assignable
     */
    public function assertMayAssign(array $roleIds, string $actorId): void;
}
