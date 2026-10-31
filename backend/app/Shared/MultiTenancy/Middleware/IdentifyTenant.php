<?php

namespace App\Shared\MultiTenancy\Middleware;

use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\TenantResolver;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\Exceptions\RequestRolledBackException;
use App\Shared\MultiTenancy\Exceptions\TenantNotIdentifiedException;
use App\Shared\MultiTenancy\TenantContext;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chooses the tenant of a request and proves the user may use it (docs/security/tenant-isolation.md, mục 2).
 *
 * X-Tenant-ID (or the workspace subdomain) is only a request to use a workspace: the tenant must exist and be
 * ACTIVE, and the authenticated user must be an ACTIVE member of it, checked on every request. Nothing from the
 * body or query string is used. The request then runs inside TenantContext (one transaction that carries the
 * row-level security setting), which is rolled back when the request ends in a 5xx.
 *
 * Must run after authentication.
 */
class IdentifyTenant
{
    private const HEADER = 'X-Tenant-ID';

    private const SLUG_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantResolver $tenants,
        private readonly MembershipVerifier $memberships,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            throw new AuthenticationException;
        }

        $tenantId = $this->resolveTenantId($request) ?? throw new TenantNotIdentifiedException;

        try {
            return $this->context->run($tenantId, function () use ($request, $next, $tenantId, $user) {
                if (! $this->memberships->isActiveMember($tenantId, (string) $user->getAuthIdentifier())) {
                    throw new BusinessException('not_a_member', 'You are not a member of this workspace.', 403);
                }

                Log::shareContext(['tenant_id' => $tenantId]);

                $response = $next($request);

                if ($response->getStatusCode() >= 500) {
                    throw new RequestRolledBackException($response);
                }

                return $response;
            });
        } catch (RequestRolledBackException $e) {
            return $e->response;
        }
    }

    /**
     * The header wins over the subdomain; a malformed header is never repaired by falling back.
     */
    private function resolveTenantId(Request $request): ?string
    {
        if ($request->headers->has(self::HEADER)) {
            $id = $request->headers->get(self::HEADER);

            return is_string($id) && Str::isUuid($id) ? $this->tenants->activeIdById(strtolower($id)) : null;
        }

        $slug = $this->subdomain($request->getHost());

        return $slug === null ? null : $this->tenants->activeIdBySlug($slug);
    }

    /**
     * The single label in front of the base domain ("acme" for "acme.example.com"), or null.
     */
    private function subdomain(string $host): ?string
    {
        $base = config('tenancy.base_domain');

        if (! is_string($base) || $base === '') {
            return null;
        }

        $suffix = '.'.strtolower($base);
        $host = strtolower($host);

        if (! str_ends_with($host, $suffix)) {
            return null;
        }

        $slug = substr($host, 0, -strlen($suffix));

        return preg_match(self::SLUG_PATTERN, $slug) === 1 ? $slug : null;
    }
}
