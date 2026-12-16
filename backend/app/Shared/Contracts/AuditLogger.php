<?php

namespace App\Shared\Contracts;

/**
 * Writes one entry of the audit log (docs/security/security-policy.md, mục 7). Implemented by the Audit module.
 *
 * Call it inside the transaction of the action it records, on the connection of that action: the entry is then saved
 * together with the action, or dropped together with it. The tenant is the current tenant context (none: an entry that
 * belongs to no tenant, such as a sign-in lockout); the actor, address and browser come from the current request.
 * Values whose key looks like a secret (password, token, secret) are never stored.
 */
interface AuditLogger
{
    /**
     * @param  array<string, mixed>  $oldValues  what changed, before (field => value)
     * @param  array<string, mixed>  $newValues  what changed, after (field => value)
     * @param  string|null  $actorId  who did it, when it is not the caller of the request: work that runs in the queue has no
     *                                caller, and says on whose behalf it runs. Without it the caller of the request is the actor.
     */
    public function record(
        string $action,
        ?string $resourceType = null,
        ?string $resourceId = null,
        array $oldValues = [],
        array $newValues = [],
        ?string $connection = null,
        ?string $actorId = null,
    ): void;
}
