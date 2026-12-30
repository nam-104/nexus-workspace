<?php

namespace App\Shared\Contracts;

/**
 * Lets another module say that somebody may see less than before, so what they were let in to on the realtime server stops
 * reaching them. Implemented by the Notification module. Only for what takes away: who gains something asks for it.
 */
interface RealtimeAccess
{
    /**
     * Somebody in the current tenant lost their place in it, or in a project or a workspace. Call it in the transaction that
     * takes the place away: the channels of the tenant move when that commits, and do not when it is rolled back.
     */
    public function narrowed(): void;

    /**
     * The same for a right that comes from a role. The rights of roles are cached, so the channels move once more when the
     * cache was told; call it after announcing the change there (PermissionCache).
     */
    public function rolesNarrowed(): void;

    /** Ends the connections of a person, on all their devices and in every tenant, after the running transaction if any. */
    public function disconnect(string $userId): void;
}
