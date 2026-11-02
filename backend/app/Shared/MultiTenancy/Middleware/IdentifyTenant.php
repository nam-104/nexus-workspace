<?php

namespace App\Shared\MultiTenancy\Middleware;

use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\TenantResolver;
use App\Shared\Exceptions\BusinessException;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\MultiTenancy\Exceptions\RequestRolledBackException;
use App\Shared\MultiTenancy\Exceptions\TenantNotIdentifiedException;
use App\Shared\MultiTenancy\TenantContext;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chooses the tenant of a request and proves the caller may use it (docs/security/tenant-isolation.md, mục 2).
 *
 * X-Tenant-ID (or the workspace subdomain) is only a request to use a workspace: the tenant must exist and be
 * ACTIVE. For a person, they must also be an ACTIVE member of it, checked on every request. For an integration
 * token, which belongs to one tenant, the requested tenant must be that tenant (naming another one is refused
 * before the database is asked anything) and may be left out; no person is involved, so there is no membership.
 * Nothing from the body or query string is used. The request then runs inside TenantContext (one transaction that
 * carries the row-level security setting), which is rolled back when the request ends in a 5xx.
 *
 * Must run after authentication.
 */
class IdentifyTenant
{
    private const HEADER = 'X-Tenant-ID';

    private const SLUG_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    /** An integration token's last use is written at most this often (seconds). */
    private const LAST_USED_EVERY = 60;

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantResolver $tenants,
        private readonly MembershipVerifier $memberships,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $caller = $request->user();

        if ($caller === null) {
            throw new AuthenticationException;
        }

        $token = $this->integrationToken($caller);
        $tokenTenant = $token === null ? null : strtolower((string) $token->getAttribute('tenant_id'));

        $tenantId = $tokenTenant === null
            ? ($this->resolveTenantId($request) ?? throw new TenantNotIdentifiedException)
            : $this->tenantOfIntegration($request, $tokenTenant);

        try {
            return $this->context->run($tenantId, function () use ($request, $next, $tenantId, $caller, $token) {
                if ($token !== null) {
                    $this->recordUse($token);
                } elseif (! RequireHumanUser::isPerson($caller) || ! $this->memberships->isActiveMember($tenantId, (string) $caller->getAuthIdentifier())) {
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
     * The token of an integration caller (it belongs to one tenant), or null for a person.
     */
    private function integrationToken(object $caller): ?Model
    {
        if (! method_exists($caller, 'currentAccessToken')) {
            return null;
        }

        $token = $caller->currentAccessToken();

        return $token instanceof Model && $token->getAttribute('tenant_id') !== null ? $token : null;
    }

    /**
     * The tenant an integration token may act in. A different one is refused (403), and so is a tenant that is not
     * active (400, as for anyone).
     */
    private function tenantOfIntegration(Request $request, string $tokenTenant): string
    {
        if ($request->headers->has(self::HEADER)) {
            $named = $request->headers->get(self::HEADER);

            if (! is_string($named) || ! Str::isUuid($named)) {
                throw new TenantNotIdentifiedException;
            }

            $this->assertSameTenant(strtolower($named), $tokenTenant);
        } else {
            $slug = $this->subdomain($request->getHost());

            if ($slug !== null) {
                $this->assertSameTenant($this->tenants->activeIdBySlug($slug) ?? throw new TenantNotIdentifiedException, $tokenTenant);
            }
        }

        return $this->tenants->activeIdById($tokenTenant) ?? throw new TenantNotIdentifiedException;
    }

    private function assertSameTenant(string $named, string $tokenTenant): void
    {
        if ($named !== $tokenTenant) {
            throw new BusinessException('token_tenant_mismatch', 'This token belongs to another workspace.', 403);
        }
    }

    /**
     * Records the use of an integration token. It runs inside the tenant context because the token row is only
     * visible there (row-level security), and at most once a minute. It is one conditional UPDATE: the token object
     * is not trusted for this, because Sanctum has already set last_used_at on it in memory (its own write found no
     * row to change, since no tenant was chosen yet).
     */
    private function recordUse(Model $token): void
    {
        $token->newQuery()
            ->whereKey($token->getKey())
            ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<', now()->subSeconds(self::LAST_USED_EVERY)))
            ->update(['last_used_at' => now()]);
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
