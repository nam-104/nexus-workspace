<?php

namespace App\Shared\Contracts;

use Illuminate\Database\Query\Builder;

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
     * Narrows a query over memberships to the people who hold the role in the workspace of the row (nobody when the role
     * does not exist there). The caller names the columns that hold the workspace id and the account id; the condition
     * only removes rows, it never adds any.
     *
     * @param  string  $tenantIdColumn  the workspace id column of the caller's query, with its table (for example tenant_users.tenant_id)
     * @param  string  $userIdColumn  the account id column of the caller's query, with its table (for example tenant_users.user_id)
     */
    public function narrowToHolders(Builder $query, string $tenantIdColumn, string $userIdColumn, string $roleId): void;
}
