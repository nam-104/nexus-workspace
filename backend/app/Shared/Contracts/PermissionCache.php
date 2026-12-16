<?php

namespace App\Shared\Contracts;

/**
 * Lets another module say that who may do what in the current workspace changed in a way the roles do not show (a member
 * was suspended or came back), so the permission sets cached for the workspace are dropped at once. Implemented by the
 * Authorization module. The checker already refuses anyone who is not an active member before it looks at the cache; this
 * keeps a set computed under the old state from being served at all.
 *
 * Runs inside a tenant context. The change is announced after the transaction commits.
 */
interface PermissionCache
{
    public function invalidateTenant(): void;
}
