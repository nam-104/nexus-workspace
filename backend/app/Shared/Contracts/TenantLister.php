<?php

namespace App\Shared\Contracts;

/**
 * Lists the tenants that scheduled work and commands must visit. Implemented by the Tenant module, so Shared never
 * reads its tables. Only ACTIVE tenants are listed.
 */
interface TenantLister
{
    /**
     * The ids of the ACTIVE tenants, in a stable order. The list is produced lazily, so a large number of tenants is
     * never held in memory at once.
     *
     * @return iterable<string>
     */
    public function activeTenantIds(): iterable;
}
