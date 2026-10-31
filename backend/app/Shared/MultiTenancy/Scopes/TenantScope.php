<?php

namespace App\Shared\MultiTenancy\Scopes;

use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * TenantScope
 *
 * Global Eloquent Scope that automatically appends WHERE tenant_id = :current_tenant_id
 * to all database queries on tenant-bound models.
 *
 * Fails closed: without a tenant context the query is refused instead of running unfiltered.
 */
/**
 * @implements Scope<Model>
 */
class TenantScope implements Scope
{
    /**
     * Apply the scope to a given Eloquent query builder.
     */
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = app()->bound('current_tenant_id') ? app('current_tenant_id') : null;

        if (! $tenantId) {
            throw new TenantContextNotFoundException;
        }

        $builder->where($model->getTable().'.tenant_id', '=', $tenantId);
    }
}
