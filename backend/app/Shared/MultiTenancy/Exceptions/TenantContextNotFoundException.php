<?php

namespace App\Shared\MultiTenancy\Exceptions;

use RuntimeException;

/**
 * Thrown when a tenant-bound model is queried or created without a tenant context.
 *
 * Console commands, seeders and queue jobs must set the tenant context explicitly;
 * platform-level code that really needs cross-tenant access must opt out with
 * `withoutGlobalScope(TenantScope::class)` on a dedicated connection.
 */
class TenantContextNotFoundException extends RuntimeException
{
    public function __construct(string $message = 'Tenant context is not set for this tenant-bound query.')
    {
        parent::__construct($message);
    }
}
