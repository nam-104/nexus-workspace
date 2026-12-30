<?php

namespace App\Modules\Authorization\Infrastructure\Persistence\Models;

use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\RealtimeAccess;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A permission granted to a role, with the scope of data it reaches (role_permissions). Attaching through
 * Role::permissions() fills tenant_id from the current tenant; the composite foreign key keeps it equal to the role's.
 *
 * @property string $tenant_id
 * @property string $role_id
 * @property string $permission_id
 * @property DataScope $data_scope
 */
class RolePermission extends Pivot
{
    use BelongsToTenant;

    protected $table = 'role_permissions';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['data_scope' => DataScope::class];
    }

    protected static function booted(): void
    {
        // attach, detach, sync and updateExistingPivot go through this class (Role::permissions() uses it).
        static::saved(fn () => app(PermissionCacheVersion::class)->bumpTenant());
        static::deleted(function (): void {
            app(PermissionCacheVersion::class)->bumpTenant();
            app(RealtimeAccess::class)->rolesNarrowed();
        });
        // Another scope. It may be a wider one; the channels move all the same.
        static::updated(fn () => app(RealtimeAccess::class)->rolesNarrowed());
    }
}
