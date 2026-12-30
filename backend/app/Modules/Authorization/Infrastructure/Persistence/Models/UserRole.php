<?php

namespace App\Modules\Authorization\Infrastructure\Persistence\Models;

use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use App\Shared\Contracts\RealtimeAccess;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A role given to a person inside one tenant (user_roles). The key is (tenant_id, user_id, role_id); the owner of the
 * workspace has no row here (tenant_users.is_owner grants everything).
 *
 * @property string $tenant_id
 * @property string $user_id
 * @property string $role_id
 */
class UserRole extends Model
{
    use BelongsToTenant;

    protected $table = 'user_roles';

    public $incrementing = false;

    public $timestamps = false;

    /** tenant_id comes from the current tenant (BelongsToTenant), never from input. */
    protected $fillable = ['user_id', 'role_id'];

    protected static function booted(): void
    {
        static::saved(fn () => app(PermissionCacheVersion::class)->bumpTenant());
        static::deleted(function (): void {
            app(PermissionCacheVersion::class)->bumpTenant();
            app(RealtimeAccess::class)->rolesNarrowed();
        });
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Updates and deletes address the row by its whole composite key (Eloquent knows a single key only).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        foreach (['tenant_id', 'user_id', 'role_id'] as $column) {
            $query->where($column, $this->getOriginal($column) ?? $this->getAttribute($column));
        }

        return $query;
    }
}
