<?php

namespace App\Modules\HRM\Infrastructure\Providers;

use App\Modules\HRM\Infrastructure\Services\EloquentDepartmentOccupancy;
use App\Modules\HRM\Infrastructure\Services\EloquentEmployeeAccountLink;
use App\Modules\HRM\Infrastructure\Services\EloquentEmployeeDirectory;
use App\Modules\HRM\Infrastructure\Services\EloquentEmployeePlacement;
use App\Modules\HRM\Infrastructure\Services\EloquentPositionOccupancy;
use App\Shared\Contracts\DepartmentOccupancy;
use App\Shared\Contracts\EmployeeAccountLink;
use App\Shared\Contracts\EmployeeDirectory;
use App\Shared\Contracts\EmployeePlacement;
use App\Shared\Contracts\PositionOccupancy;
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
        $this->app->bind(EmployeeDirectory::class, EloquentEmployeeDirectory::class);
        $this->app->bind(EmployeeAccountLink::class, EloquentEmployeeAccountLink::class);
        $this->app->bind(DepartmentOccupancy::class, EloquentDepartmentOccupancy::class);
        $this->app->bind(PositionOccupancy::class, EloquentPositionOccupancy::class);
    }
}
