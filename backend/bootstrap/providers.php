<?php

use App\Providers\AppServiceProvider;
use App\Providers\ModulesServiceProvider;
use App\Shared\Infrastructure\Queue\TenantQueueServiceProvider;
use App\Shared\Infrastructure\Security\SecurityServiceProvider;

return [
    AppServiceProvider::class,
    ModulesServiceProvider::class,
    TenantQueueServiceProvider::class,
    SecurityServiceProvider::class,
];
