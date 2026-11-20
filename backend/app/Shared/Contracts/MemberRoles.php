<?php

namespace App\Shared\Contracts;

/**
 * What the Authorization module tells other modules about the roles people hold in the current workspace, so the member
 * list can show them and filter by one without reading the roles tables. Both calls work inside the tenant context.
 */
interface MemberRoles
{
    /**
     * The roles each of the given people holds (a person with no role has an empty list). The owner of the workspace holds
     * no role row: ownership is a flag of the membership.
     *
     * @param  list<string>  $userIds
     * @return array<string, list<array{id: string, name: string, code: string}>>
     */
    public function rolesOf(array $userIds): array;

    /**
     * The ids of the people who hold the role in the current workspace (none when the role does not exist here).
     *
     * @return list<string>
     */
    public function holders(string $roleId): array;
}
