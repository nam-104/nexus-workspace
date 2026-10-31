<?php

namespace App\Modules\Tenant\Infrastructure\Services;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Shared\Contracts\TenantResolver;

class EloquentTenantResolver implements TenantResolver
{
    public function activeIdById(string $id): ?string
    {
        $found = Tenant::query()->where('id', $id)->where('status', 'ACTIVE')->value('id');

        return is_string($found) ? $found : null;
    }

    public function activeIdBySlug(string $slug): ?string
    {
        $found = Tenant::query()->where('slug', $slug)->where('status', 'ACTIVE')->value('id');

        return is_string($found) ? $found : null;
    }
}
