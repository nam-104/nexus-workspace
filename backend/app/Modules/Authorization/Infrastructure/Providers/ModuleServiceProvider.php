<?php

namespace App\Modules\Authorization\Infrastructure\Providers;

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Infrastructure\Listeners\SyncPermissionsAfterMigrations;
use App\Modules\Authorization\Infrastructure\Services\DataScopeEvaluator;
use App\Modules\Authorization\Infrastructure\Services\EloquentMemberRoles;
use App\Modules\Authorization\Infrastructure\Services\EloquentRoleSeeding;
use App\Modules\Authorization\Infrastructure\Services\GuardedRoleAssignments;
use App\Modules\Authorization\Infrastructure\Services\PermissionCacheInvalidation;
use App\Modules\Authorization\Infrastructure\Services\RolePermissionChecker;
use App\Modules\Authorization\Infrastructure\Services\ScopedSensitiveDataAccess;
use App\Modules\Authorization\Infrastructure\Services\SystemRoleProvisioner;
use App\Modules\Authorization\Presentation\Console\ProvisionSystemRolesCommand;
use App\Modules\Authorization\Presentation\Console\SyncPermissionsCommand;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\MemberRoles;
use App\Shared\Contracts\PermissionCache;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\RoleAssignmentGuard;
use App\Shared\Contracts\RoleProvisioner;
use App\Shared\Contracts\RoleSeeding;
use App\Shared\Contracts\SensitiveDataAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings of the Authorization module (contracts to implementations).
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PermissionChecker::class, RolePermissionChecker::class);
        $this->app->bind(PermissionCache::class, PermissionCacheInvalidation::class);
        $this->app->bind(MemberRoles::class, EloquentMemberRoles::class);
        $this->app->bind(SensitiveDataAccess::class, ScopedSensitiveDataAccess::class);
        $this->app->bind(DataScopeFilter::class, DataScopeEvaluator::class);
        $this->app->bind(RoleProvisioner::class, SystemRoleProvisioner::class);
        $this->app->bind(RoleSeeding::class, EloquentRoleSeeding::class);
        $this->app->bind(RoleAssignmentGuard::class, GuardedRoleAssignments::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SyncPermissionsCommand::class, ProvisionSystemRolesCommand::class]);
        }

        Event::listen(MigrationsEnded::class, SyncPermissionsAfterMigrations::class);

        // One Gate ability per catalog code (Gate::authorize('role.view'), @can, policies), same rule as the
        // permission: middleware. Only a person can hold one: the caller of an integration token is a workspace,
        // which the Gate hands over as the "user" all the same, so it is refused here.
        foreach (PermissionCatalog::codes() as $code) {
            Gate::define($code, fn (object $user): bool => $user instanceof Authenticatable
                && $this->app->make(PermissionChecker::class)->allows((string) $user->getAuthIdentifier(), $code));
        }
    }
}
