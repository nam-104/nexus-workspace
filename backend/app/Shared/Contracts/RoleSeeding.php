<?php

namespace App\Shared\Contracts;

/**
 * Gives roles to people on behalf of the owner of the workspace, for the commands that prepare end-to-end browser tests
 * (e2e:seed). Implemented by the Authorization module; both calls work inside a tenant context and go through the same
 * use cases as the role screens (so the audit trail, the cached permission sets and the rules against escalation all
 * apply, with the owner as the person acting).
 */
interface RoleSeeding
{
    /**
     * The id of the role with this code in the current workspace. A role that is missing is created with the given name
     * and grants; one that exists is left as it is, so running it again changes nothing.
     *
     * @param  array<string, DataScope>  $grants  permission code => scope; only for a role that has to be created
     */
    public function ensureRole(string $ownerId, string $code, string $name, array $grants = []): string;

    /**
     * Gives the member the role with this code, next to the roles they already hold.
     *
     * @throws \InvalidArgumentException when the workspace has no role with this code
     */
    public function give(string $ownerId, string $userId, string $roleCode): void;
}
