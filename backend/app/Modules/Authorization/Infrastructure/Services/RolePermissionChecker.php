<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Infrastructure\Cache\TenantCache;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Effective permissions of a person in the current tenant:
 * - not an ACTIVE member: nothing;
 * - owner of the workspace (tenant_users.is_owner): every permission of the catalog, for the whole workspace;
 * - otherwise: the union of the permissions of their roles, the widest scope winning, deprecated permissions left out.
 *
 * Membership and ownership are read on every call (never cached, like IdentifyTenant does). The role-derived set is
 * cached per tenant and person under PermissionCacheVersion, so a check costs at most two small membership queries
 * and, when the cache is warm, no other query.
 */
final class RolePermissionChecker implements PermissionChecker
{
    /** Safety net: even if an announcement were lost, a cached set lives at most this long. */
    public const TTL = 600;

    public function __construct(
        private readonly TenantContext $context,
        private readonly MembershipVerifier $memberships,
        private readonly PermissionCacheVersion $version,
        private readonly TenantCache $cache,
    ) {}

    public function allows(string $userId, string $permission): bool
    {
        return $this->scope($userId, $permission) !== null;
    }

    public function scope(string $userId, string $permission): ?DataScope
    {
        if (PermissionCatalog::find($permission) === null) {
            throw new InvalidArgumentException("Unknown permission [{$permission}]: add it to PermissionCatalog.");
        }

        return $this->effective($userId)[$permission] ?? null;
    }

    public function effective(string $userId): array
    {
        $tenantId = $this->context->current();
        if ($tenantId === null) {
            return [];
        }

        if ($this->memberships->isActiveOwner($tenantId, $userId)) {
            return array_fill_keys(PermissionCatalog::codes(), DataScope::Tenant);
        }

        if (! $this->memberships->isActiveMember($tenantId, $userId)) {
            return [];
        }

        return array_map(fn (string $scope) => DataScope::from($scope), $this->granted($tenantId, $userId));
    }

    /**
     * @return array<string, string> permission code => widest data scope, from the person's roles
     */
    private function granted(string $tenantId, string $userId): array
    {
        $key = 'authz:perms:'.$this->version->current().':'.$userId;

        return $this->cache->remember($key, self::TTL, function () use ($tenantId, $userId): array {
            $rows = DB::table('user_roles as ur')
                ->join('role_permissions as rp', function ($join) {
                    $join->on('rp.tenant_id', '=', 'ur.tenant_id')->on('rp.role_id', '=', 'ur.role_id');
                })
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('ur.tenant_id', $tenantId)
                ->where('ur.user_id', $userId)
                ->whereNull('p.deprecated_at')
                ->get(['p.action', 'rp.data_scope']);

            $granted = [];
            foreach ($rows as $row) {
                $code = (string) $row->action;
                $scope = DataScope::from((string) $row->data_scope);
                $known = isset($granted[$code]) ? DataScope::from($granted[$code]) : null;
                $granted[$code] = ($known === null ? $scope : DataScope::widest($known, $scope))->value;
            }
            ksort($granted);

            return $granted;
        });
    }
}
