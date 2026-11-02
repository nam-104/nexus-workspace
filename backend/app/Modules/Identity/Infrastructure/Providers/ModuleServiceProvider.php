<?php

namespace App\Modules\Identity\Infrastructure\Providers;

use App\Modules\Identity\Infrastructure\Persistence\Models\PersonalAccessToken;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Identity\Infrastructure\Services\ActiveEloquentUserProvider;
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
        //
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
            return $valid
                && $token instanceof PersonalAccessToken
                && $token->tokenable instanceof User
                && $token->tokenable->status === 'ACTIVE';
        });
    }
}
