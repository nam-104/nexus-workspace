<?php

namespace App\Modules\Audit\Infrastructure\Providers;

use App\Modules\Audit\Infrastructure\Services\DatabaseAuditLogger;
use App\Shared\Contracts\AuditLogger;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings of the Audit module (contracts to implementations).
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AuditLogger::class, DatabaseAuditLogger::class);
    }
}
