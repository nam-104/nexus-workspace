<?php

namespace App\Shared\Contracts;

/**
 * Tells whether a user may act in a tenant. Implemented by the Tenant module.
 * Called on every request; the answer is never cached across requests.
 */
interface MembershipVerifier
{
    /**
     * True only for a membership that is ACTIVE and not soft-deleted. Must run inside a tenant context.
     */
    public function isActiveMember(string $tenantId, string $userId): bool;

    /**
     * True only for an ACTIVE, not soft-deleted membership that owns the workspace (tenant_users.is_owner).
     * Must run inside a tenant context.
     */
    public function isActiveOwner(string $tenantId, string $userId): bool;

    /**
     * True for an ACTIVE or INVITED, not soft-deleted membership: someone roles may be given to (an invited person
     * can be prepared before they join; they hold nothing until ACTIVE). Must run inside a tenant context.
     */
    public function isActiveOrInvited(string $tenantId, string $userId): bool;

    /**
     * The id of the ACTIVE, not soft-deleted membership (tenant_users.id), or null: what other modules point at when a
     * row is given to a person (the assignee of a task). Must run inside a tenant context.
     */
    public function activeMembershipId(string $tenantId, string $userId): ?string;
}
