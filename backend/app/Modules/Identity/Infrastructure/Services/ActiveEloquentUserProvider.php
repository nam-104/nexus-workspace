<?php

namespace App\Modules\Identity\Infrastructure\Services;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Loads the user of a session on every request, and only while the account is ACTIVE: a user who is blocked or
 * deactivated while signed in is unauthenticated on the very next request, not when the session expires.
 */
class ActiveEloquentUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier): ?Authenticatable
    {
        $user = parent::retrieveById($identifier);

        return $user !== null && $user->getAttribute('status') === 'ACTIVE' ? $user : null;
    }
}
