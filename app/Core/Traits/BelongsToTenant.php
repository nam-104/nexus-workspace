<?php

namespace App\Core\Traits;

use App\Core\MultiTenancy\Exceptions\TenantContextNotFoundException;
use App\Core\MultiTenancy\Scopes\TenantScope;

/**
 * Trait BelongsToTenant
 *
 * Automatically applies TenantScope to Eloquent queries, assigns current tenant_id
 * upon model creation and forbids changing it afterwards.
 */
trait BelongsToTenant
{
    /**
     * Boot the BelongsToTenant trait for the model.
     */
    protected static function bootBelongsToTenant(): void
    {
        // 1. Register global scope for query filtering
        static::addGlobalScope(new TenantScope());

        // 2. Automatically set tenant_id when creating new record
        static::creating(function ($model) {
            if (empty($model->tenant_id)) {
                $tenantId = app()->bound('current_tenant_id') ? app('current_tenant_id') : null;

                if (!$tenantId) {
                    throw new TenantContextNotFoundException('Cannot create ' . $model::class . ' without a tenant context.');
                }

                $model->tenant_id = $tenantId;
            }
        });

        // 3. tenant_id is immutable once the record exists
        static::updating(function ($model) {
            if ($model->isDirty('tenant_id')) {
                throw new \DomainException('tenant_id of an existing record cannot be changed.');
            }
        });
    }

    /**
     * Define relationship to Tenant model.
     */
    public function tenant()
    {
        return $this->belongsTo(\App\Modules\SaaSAdmin\Models\Tenant::class, 'tenant_id');
    }
}
