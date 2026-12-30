<?php

namespace App\Shared\Contracts;

/** What the Tenant module tells other modules about the tenant they work in, for texts people read. */
interface TenantNames
{
    /** The name of the tenant while it is ACTIVE, otherwise null. */
    public function nameOfActive(string $tenantId): ?string;
}
