<?php

namespace App\Modules\Tenant\Infrastructure\Providers;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Modules\Tenant\Infrastructure\Services\EloquentMembershipVerifier;
use App\Modules\Tenant\Infrastructure\Services\EloquentTenantLister;
use App\Modules\Tenant\Infrastructure\Services\EloquentTenantResolver;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\TenantLister;
use App\Shared\Contracts\TenantResolver;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Bindings of the Tenant module (contracts to implementations).
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TenantResolver::class, EloquentTenantResolver::class);
        $this->app->bind(MembershipVerifier::class, EloquentMembershipVerifier::class);
        $this->app->bind(TenantLister::class, EloquentTenantLister::class);
    }

    public function boot(): void
    {
        // The owner of an integration token is stored as the alias "tenant", not as a class name.
        Relation::morphMap(['tenant' => Tenant::class]);

        // Who may manage the integration tokens of the current workspace (it runs inside the tenant context, so the
        // membership lookup is already limited to that workspace). For now that is its owner; with roles (P1-10)
        // only this rule changes.
        Gate::define('manage-integration-tokens', function (Authenticatable $user): bool {
            return TenantUser::query()
                ->where('user_id', $user->getAuthIdentifier())
                ->where('status', 'ACTIVE')
                ->where('is_owner', true)
                ->exists();
        });
    }
}
