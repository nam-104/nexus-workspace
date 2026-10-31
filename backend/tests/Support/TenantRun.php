<?php

namespace Tests\Support;

use App\Shared\MultiTenancy\TenantContext;
use Closure;

/**
 * Runs test code as a tenant (container and database session), the way a request, a job or a command does.
 */
final class TenantRun
{
    /**
     * @template T
     *
     * @param  Closure(string): T  $callback
     * @return T
     */
    public static function as(string $tenantId, Closure $callback): mixed
    {
        return app(TenantContext::class)->run($tenantId, $callback);
    }
}
