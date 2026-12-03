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

    /**
     * Gives the roles an invitation named to the person who accepted it, as far as the person who invited them may still give
     * them today. The rules are asked again because time has passed: the person who invited may have been suspended or have
     * left, may have lost role.assign, and a role may have grown. A role they may no longer give is not given, and is reported
     * with the reason; the others are. Nobody gets a role by the invitation of someone who can no longer give it, and no
     * refusal here ever fails the acceptance.
     *
     * @param  list<string>  $roleIds
     * @param  string|null  $invitedBy  the person who invited, or null when that account is gone (then nothing is given)
     * @return array{given: list<string>, skipped: list<array{role_id: string, reason: string}>}
     */
    public function giveInvited(string $userId, array $roleIds, ?string $invitedBy): array;
}
