<?php

namespace App\Modules\Tenant\Infrastructure\Providers;

use App\Modules\Tenant\Application\Invitations\InvitationNotifier;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Modules\Tenant\Infrastructure\Persistence\Observers\TenantUserObserver;
use App\Modules\Tenant\Infrastructure\Services\EloquentEmployeeMembership;
use App\Modules\Tenant\Infrastructure\Services\EloquentMemberEmployee;
use App\Modules\Tenant\Infrastructure\Services\EloquentMemberOffboarding;
use App\Modules\Tenant\Infrastructure\Services\EloquentMembershipVerifier;
use App\Modules\Tenant\Infrastructure\Services\EloquentTenantLister;
use App\Modules\Tenant\Infrastructure\Services\EloquentTenantNames;
use App\Modules\Tenant\Infrastructure\Services\EloquentTenantResolver;
use App\Modules\Tenant\Infrastructure\Services\QueueInvitationNotifier;
use App\Modules\Tenant\Presentation\Console\E2eExpireInvitationCommand;
use App\Modules\Tenant\Presentation\Console\E2eRevokeMembershipCommand;
use App\Modules\Tenant\Presentation\Console\E2eSeedCommand;
use App\Modules\Tenant\Presentation\Console\GrantPlatformAdminCommand;
use App\Modules\Tenant\Presentation\Console\PerfSeedCommand;
use App\Modules\Tenant\Presentation\Console\PerfSeedOrganizationCommand;
use App\Modules\Tenant\Presentation\Console\RevokePlatformAdminCommand;
use App\Shared\Contracts\EmployeeMembership;
use App\Shared\Contracts\MemberEmployee;
use App\Shared\Contracts\MemberOffboarding;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\TenantLister;
use App\Shared\Contracts\TenantNames;
use App\Shared\Contracts\TenantResolver;
use Illuminate\Database\Eloquent\Relations\Relation;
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
        $this->app->bind(TenantNames::class, EloquentTenantNames::class);
        $this->app->bind(TenantLister::class, EloquentTenantLister::class);
        $this->app->bind(MemberEmployee::class, EloquentMemberEmployee::class);
        $this->app->bind(EmployeeMembership::class, EloquentEmployeeMembership::class);
        $this->app->bind(MemberOffboarding::class, EloquentMemberOffboarding::class);
        $this->app->bind(InvitationNotifier::class, QueueInvitationNotifier::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([GrantPlatformAdminCommand::class, RevokePlatformAdminCommand::class, E2eSeedCommand::class, E2eRevokeMembershipCommand::class, E2eExpireInvitationCommand::class, PerfSeedCommand::class, PerfSeedOrganizationCommand::class]);
        }

        // A removed member lets go of their employee in the same transaction.
        TenantUser::observe(TenantUserObserver::class);

        // The owner of an integration token is stored as the alias "tenant", not as a class name.
        Relation::morphMap(['tenant' => Tenant::class]);
    }
}
