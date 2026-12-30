<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Shared\Contracts\TenantNames;

final class EloquentTenantNames implements TenantNames
{
    public function nameOfActive(string $tenantId): ?string
    {
        $name = Tenant::query()->whereKey($tenantId)->where('status', 'ACTIVE')->value('name');

        return is_string($name) ? $name : null;
    }
}
