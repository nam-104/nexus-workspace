<?php

namespace App\Modules\Authorization\Infrastructure\Persistence\Models;

use App\Modules\Authorization\Domain\SystemRole;
use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use App\Shared\Contracts\RealtimeAccess;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A named set of permissions inside one tenant: its permissions (role_permissions, each with a data scope) and the
 * people who hold it (user_roles).
 *
 * Built-in roles (is_system) are never deleted and keep their code; is_system itself never changes, and their codes
 * (SystemRole) are reserved for them. Deleting a tenant still removes them (the database cascade does not go through
 * the model).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $code
 * @property bool $is_system
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Role extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<RoleFactory> */
    use HasFactory, HasUuids;

    protected $table = 'roles';

    /** is_system marks built-in roles and is never set from input. */
    protected $fillable = ['name', 'code'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (Role $role): void {
            if (! $role->is_system && SystemRole::tryFrom($role->code) !== null) {
                throw self::reserved($role->code);
            }
        });

        static::updating(function (Role $role): void {
            if ($role->isDirty('is_system')) {
                throw self::builtIn('Whether a role is built in cannot be changed.');
            }
            if ($role->is_system && $role->isDirty('code')) {
                throw self::builtIn('The code of a built-in role cannot be changed.');
            }
            if ($role->isDirty('code') && SystemRole::tryFrom($role->code) !== null) {
                throw self::reserved($role->code);
            }
        });

        static::deleting(function (Role $role): void {
            if ($role->is_system) {
                throw self::builtIn('A built-in role cannot be deleted.');
            }
        });

        // Deleting a role removes its grants and assignments (database cascade): cached permission sets are stale.
        static::deleted(function (): void {
            app(PermissionCacheVersion::class)->bumpTenant();
            app(RealtimeAccess::class)->rolesNarrowed();
        });
    }

    /** The built-in role this row is, if any. */
    public function systemRole(): ?SystemRole
    {
        return $this->is_system ? SystemRole::tryFrom($this->code) : null;
    }

    private static function builtIn(string $message): BusinessException
    {
        return new BusinessException('system_role_protected', $message, 409);
    }

    private static function reserved(string $code): BusinessException
    {
        return new BusinessException('role_code_reserved', "The code [{$code}] is reserved for a built-in role.", 422);
    }

    /**
     * @return BelongsToMany<Permission, $this, RolePermission, 'grant'>
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions')
            ->using(RolePermission::class)
            ->as('grant')
            ->withPivot('tenant_id', 'data_scope');
    }

    /**
     * @return HasMany<UserRole, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    protected static function newFactory(): RoleFactory
    {
        return RoleFactory::new();
    }
}
