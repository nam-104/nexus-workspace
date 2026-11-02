<?php

namespace App\Modules\Tenant\Infrastructure\Persistence\Models;

use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * A customer company (workspace). Global table: it is the owner of the tenant_id values, so it has no tenant scope.
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string $status
 * @property string $plan_code
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    // HasApiTokens: a tenant owns its integration tokens (P1-09), so the caller of such a token is the tenant itself.
    use HasApiTokens, HasFactory, HasUuids;

    protected $table = 'tenants';

    /** status and plan_code change through the tenant lifecycle and subscription flows. */
    protected $fillable = ['name', 'slug'];

    /**
     * Memberships of this tenant. Querying them needs the tenant context (TenantScope fails closed without it).
     *
     * @return HasMany<TenantUser, $this>
     */
    public function tenantUsers(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    protected static function newFactory(): TenantFactory
    {
        return TenantFactory::new();
    }
}
