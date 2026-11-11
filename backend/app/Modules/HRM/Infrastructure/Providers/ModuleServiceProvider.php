<?php

namespace App\Modules\HRM\Infrastructure\Providers;

use App\Modules\HRM\Infrastructure\Services\EloquentEmployeePlacement;
use App\Shared\Contracts\EmployeePlacement;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings of the HRM module (contracts to implementations).
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(EmployeePlacement::class, EloquentEmployeePlacement::class);
    }
}
