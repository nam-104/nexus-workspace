<?php

use App\Providers\AppServiceProvider;
use App\Providers\ModulesServiceProvider;
use App\Shared\Infrastructure\Queue\TenantQueueServiceProvider;

return [
    AppServiceProvider::class,
    ModulesServiceProvider::class,
    TenantQueueServiceProvider::class,
];
