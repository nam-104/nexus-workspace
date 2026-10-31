<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Loads every module under app/Modules: registers its ModuleServiceProvider and its
 * Presentation/Http/routes.php (under the /api/v1 prefix).
 */
class ModulesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ($this->moduleDirectories() as $directory) {
            $provider = 'App\\Modules\\'.basename($directory).'\\Infrastructure\\Providers\\ModuleServiceProvider';

            if (class_exists($provider)) {
                $this->app->register($provider);
            }
        }
    }

    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        foreach ($this->moduleDirectories() as $directory) {
            $routes = $directory.'/Presentation/Http/routes.php';

            if (is_file($routes)) {
                Route::prefix('api/v1')->middleware('api')->group($routes);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function moduleDirectories(): array
    {
        return glob(app_path('Modules/*'), GLOB_ONLYDIR) ?: [];
    }
}
