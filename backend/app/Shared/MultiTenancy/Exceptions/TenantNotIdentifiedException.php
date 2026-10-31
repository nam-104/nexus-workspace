<?php

namespace App\Shared\MultiTenancy\Exceptions;

use RuntimeException;

/**
 * The request does not name a usable tenant (missing, malformed, unknown or not ACTIVE).
 * One answer for all of these, so a caller cannot tell a suspended tenant from one that never existed.
 * Rendered as 400 `tenant_not_identified`.
 */
class TenantNotIdentifiedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A valid X-Tenant-ID header or an active workspace subdomain is required.');
    }
}
