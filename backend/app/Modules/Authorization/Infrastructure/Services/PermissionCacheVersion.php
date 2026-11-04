<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Shared\Infrastructure\Cache\GlobalCache;
use App\Shared\Infrastructure\Cache\TenantCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The version that cached permission sets are stored under. Changing a version makes every set computed before it
 * unreachable at once (nothing is deleted; entries expire on their own).
 *
 * Two parts: one per tenant (its roles, grants and assignments changed) and one global (the catalog changed).
 * A version is a random token, not a counter, so it needs no atomic increment and a lost key only costs a miss.
 *
 * A change is announced only after the transaction commits. A reader reads the version before it queries, so a set
 * computed from data older than the change is stored under the old version and never served after it.
 */
final class PermissionCacheVersion
{
    /** Versions outlive every entry stored under them (RolePermissionChecker::TTL). */
    private const TTL = 86400;

    private const TENANT_KEY = 'authz:version';

    private const GLOBAL_KEY = 'authz:catalog-version';

    public function __construct(private readonly TenantCache $tenant, private readonly GlobalCache $global) {}

    /** The current version, for the tenant of the context. */
    public function current(): string
    {
        return $this->read($this->global->get(self::GLOBAL_KEY)).'.'.$this->read($this->tenant->get(self::TENANT_KEY));
    }

    /** The roles, grants or assignments of the current tenant changed. */
    public function bumpTenant(): void
    {
        $token = Str::random(12);
        DB::afterCommit(fn () => $this->tenant->put(self::TENANT_KEY, $token, self::TTL));
    }

    /** The catalog changed (codes or the grants of every tenant). Called after the sync committed. */
    public function bumpGlobal(): void
    {
        $this->global->put(self::GLOBAL_KEY, Str::random(12), self::TTL);
    }

    private function read(mixed $version): string
    {
        return is_string($version) ? $version : '0';
    }
}
