<?php

namespace App\Modules\Organization\Infrastructure\Providers;

use App\Modules\Organization\Infrastructure\Services\DatabaseTeamMembership;
use App\Modules\Organization\Infrastructure\Services\EloquentDepartmentRegistry;
use App\Modules\Organization\Infrastructure\Services\EloquentPositionRegistry;
use App\Modules\Organization\Infrastructure\Services\RecursiveDepartmentTree;
use App\Shared\Contracts\DepartmentRegistry;
use App\Shared\Contracts\DepartmentTree;
use App\Shared\Contracts\PositionRegistry;
use App\Shared\Contracts\TeamMembership;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings of the Organization module (contracts to implementations).
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DepartmentTree::class, RecursiveDepartmentTree::class);
        $this->app->bind(DepartmentRegistry::class, EloquentDepartmentRegistry::class);
        $this->app->bind(PositionRegistry::class, EloquentPositionRegistry::class);
        $this->app->bind(TeamMembership::class, DatabaseTeamMembership::class);
    }
}
