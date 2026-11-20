<?php

namespace App\Modules\Identity\Infrastructure\Providers;

use App\Modules\Identity\Infrastructure\Persistence\Models\PersonalAccessToken;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Identity\Infrastructure\Services\ActiveEloquentUserProvider;
use App\Modules\Identity\Infrastructure\Services\EloquentMemberProfiles;
use App\Modules\Identity\Infrastructure\Services\EloquentUserDirectory;
use App\Modules\Identity\Infrastructure\Services\MailOwnerInvitations;
use App\Shared\Contracts\MemberProfiles;
use App\Shared\Contracts\OwnerInvitations;
use App\Shared\Contracts\UserDirectory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

/**
 * Bindings of the Identity module (contracts to implementations).
 * Loaded automatically by App\Providers\ModulesServiceProvider.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(UserDirectory::class, EloquentUserDirectory::class);
        $this->app->bind(MemberProfiles::class, EloquentMemberProfiles::class);
        $this->app->bind(OwnerInvitations::class, MailOwnerInvitations::class);
    }

    public function boot(): void
    {
        // The "users" provider of config/auth.php: Eloquent users, but only active ones.
        Auth::provider('active-eloquent', function (Application $app, array $config) {
            return new ActiveEloquentUserProvider($app->make('hash'), $config['model']);
        });

        // Tokens keep an alias, not a class name, in tokenable_type, so moving a class never orphans a token.
        Relation::morphMap(['user' => User::class]);
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // A token is only as good as its owner: a blocked or inactive user's tokens stop working at once (session
        // users are checked by ActiveEloquentUserProvider, but a token reaches its user through the relation).
        Sanctum::authenticateAccessTokensUsing(function (mixed $token, bool $valid): bool {
            if (! $valid || ! $token instanceof PersonalAccessToken) {
                return false;
            }

            $owner = $token->tokenable;

            if ($token->tenant_id === null) {
                return $owner instanceof User && $owner->status === 'ACTIVE';
            }

            // An integration token is owned by its tenant and works while that tenant is active, whoever made it.
            return $token->tokenable_type === 'tenant'
                && $owner !== null
                && (string) $owner->getKey() === $token->tenant_id
                && $owner->getAttribute('status') === 'ACTIVE';
        });
    }
}
