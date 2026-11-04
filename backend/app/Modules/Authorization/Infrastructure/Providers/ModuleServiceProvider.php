<?php

namespace App\Modules\Authorization\Infrastructure\Providers;

use App\Modules\Authorization\Infrastructure\Listeners\SyncPermissionsAfterMigrations;
use App\Modules\Authorization\Presentation\Console\ProvisionSystemRolesCommand;
use App\Modules\Authorization\Presentation\Console\SyncPermissionsCommand;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings of the Authorization module (contracts to implementations).
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SyncPermissionsCommand::class, ProvisionSystemRolesCommand::class]);
        }

        Event::listen(MigrationsEnded::class, SyncPermissionsAfterMigrations::class);
    }
}
