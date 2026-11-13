<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Shared\Contracts\RoleProvisioner;

class SystemRoleProvisioner implements RoleProvisioner
{
    public function __construct(private readonly ProvisionSystemRoles $provision) {}

    public function provisionSystemRoles(): array
    {
        return ($this->provision)();
    }
}
