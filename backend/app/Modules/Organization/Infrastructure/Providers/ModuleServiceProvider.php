<?php

namespace App\Modules\Organization\Infrastructure\Providers;

use App\Modules\Organization\Infrastructure\Services\RecursiveDepartmentTree;
use App\Shared\Contracts\DepartmentTree;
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
    }
}
