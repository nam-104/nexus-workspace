<?php

namespace App\Shared\Contracts;

/**
 * Gives the current tenant its built-in roles. Implemented by the Authorization module; must run inside a tenant context.
 */
interface RoleProvisioner
{
    /**
     * @return list<string> codes of the roles it created
     */
    public function provisionSystemRoles(): array;
}
