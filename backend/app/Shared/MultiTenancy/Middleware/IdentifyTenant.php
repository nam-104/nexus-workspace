<?php

namespace App\Shared\MultiTenancy\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * IdentifyTenant Middleware
 *
 * Extracts current tenant from request header (X-Tenant-ID) or HTTP host/subdomain,
 * verifies the authenticated user is an ACTIVE member of that tenant, binds
 * `current_tenant_id` into the Laravel container and sets the PostgreSQL setting used by RLS.
 *
 * Must run after authentication. The whole request runs in one transaction so the
 * transaction-local setting is visible to every query and never leaks to pooled connections.
 */
class IdentifyTenant
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $this->resolveTenantId($request);

        if (! $tenantId) {
            return response()->json([
                'error' => 'Tenant identification failed',
                'message' => 'A valid X-Tenant-ID header or active tenant subdomain is required',
            ], Response::HTTP_BAD_REQUEST);
        }

        $user = $request->user();

        if (! $user) {
            return response()->json(['error' => 'Unauthenticated'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            return DB::transaction(function () use ($request, $next, $tenantId, $user) {
                // 1. Set PostgreSQL setting for Row-Level Security (is_local = true == SET LOCAL, parameter-bound)
                if (config('database.default') === 'pgsql') {
                    DB::statement("SELECT set_config('app.current_tenant_id', ?, true)", [$tenantId]);
                }

                // 2. Membership check (RLS already narrows tenant_users to this tenant)
                $isMember = DB::table('tenant_users')
                    ->where('tenant_id', $tenantId)
                    ->where('user_id', $user->getAuthIdentifier())
                    ->where('status', 'ACTIVE')
                    ->whereNull('deleted_at')
                    ->exists();

                if (! $isMember) {
                    return response()->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
                }

                // 3. Bind current tenant ID into Laravel container
                app()->instance('current_tenant_id', $tenantId);

                return $next($request);
            });
        } finally {
            // Octane / long-lived workers: never keep the tenant between requests
            app()->forgetInstance('current_tenant_id');
        }
    }

    /**
     * Resolve Tenant ID from HTTP Request (Header or Subdomain). Only ACTIVE tenants resolve.
     */
    protected function resolveTenantId(Request $request): ?string
    {
        // Strategy A: Custom HTTP Header
        if ($request->hasHeader('X-Tenant-ID')) {
            $id = $request->header('X-Tenant-ID');

            if (! is_string($id) || ! Str::isUuid($id)) {
                return null;
            }

            return DB::table('tenants')->where('id', $id)->where('status', 'ACTIVE')->value('id');
        }

        // Strategy B: Subdomain Resolution
        $host = $request->getHost();
        $parts = explode('.', $host);

        if (count($parts) >= 3) {
            return DB::table('tenants')
                ->where('slug', $parts[0])
                ->where('status', 'ACTIVE')
                ->value('id');
        }

        return null;
    }
}
