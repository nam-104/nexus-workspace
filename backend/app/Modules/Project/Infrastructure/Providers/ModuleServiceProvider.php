<?php

namespace App\Modules\Project\Infrastructure\Providers;

use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Project\Infrastructure\Services\CheckedWorkPlaces;
use App\Modules\Project\Infrastructure\Services\DatabaseProjectMembership;
use App\Modules\Project\Infrastructure\Services\DatabaseWorkspaceMembership;
use App\Shared\Contracts\ProjectMembership;
use App\Shared\Contracts\WorkspaceMembership;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings of the Project module (contracts to implementations).
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(WorkspaceMembership::class, DatabaseWorkspaceMembership::class);
        $this->app->bind(ProjectMembership::class, DatabaseProjectMembership::class);
        $this->app->bind(WorkPlaces::class, CheckedWorkPlaces::class);
    }
}
