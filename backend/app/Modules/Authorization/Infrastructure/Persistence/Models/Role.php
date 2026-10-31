<?php

namespace App\Modules\Authorization\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A named set of permissions inside one tenant. Permission bindings (role_permissions) and user assignments
 * (user_roles) are added with the RBAC task (P1-10).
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

    protected static function newFactory(): RoleFactory
    {
        return RoleFactory::new();
    }
}
