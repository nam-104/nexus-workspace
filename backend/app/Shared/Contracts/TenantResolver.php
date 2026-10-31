<?php

namespace App\Shared\Contracts;

/**
 * Finds the tenant a request asks for. Implemented by the Tenant module, so Shared never reads its tables.
 * Only ACTIVE tenants resolve; a missing, suspended or expired tenant gets the same answer (null).
 */
interface TenantResolver
{
    /**
     * @return string|null the tenant id, or null when there is no ACTIVE tenant with that id
     */
    public function activeIdById(string $id): ?string;

    /**
     * @return string|null the tenant id, or null when there is no ACTIVE tenant with that slug
     */
    public function activeIdBySlug(string $slug): ?string;
}
