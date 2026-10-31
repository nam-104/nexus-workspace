<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Shared\Contracts\TenantLister;

class EloquentTenantLister implements TenantLister
{
    private const CHUNK = 100;

    public function activeTenantIds(): iterable
    {
        $tenants = Tenant::query()->where('status', 'ACTIVE')->lazyById(self::CHUNK);

        foreach ($tenants as $tenant) {
            yield (string) $tenant->id;
        }
    }
}
