<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Shared\Contracts\PermissionCache;

class PermissionCacheInvalidation implements PermissionCache
{
    public function __construct(private readonly PermissionCacheVersion $version) {}

    public function invalidateTenant(): void
    {
        $this->version->bumpTenant();
    }
}
