<?php

namespace App\Modules\Identity\Infrastructure\Providers;

use App\Modules\Identity\Infrastructure\Services\ActiveEloquentUserProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings of the Identity module (contracts to implementations).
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
        // The "users" provider of config/auth.php: Eloquent users, but only active ones.
        Auth::provider('active-eloquent', function (Application $app, array $config) {
            return new ActiveEloquentUserProvider($app->make('hash'), $config['model']);
        });
    }
}
