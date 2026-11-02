<?php

namespace App\Modules\Identity\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * An API token (Sanctum) with a UUID key like every other table. The plain token a client holds is "<id>|<secret>";
 * only the SHA-256 of the secret is stored.
 *
 * @property string $id
 * @property string $tokenable_type
 * @property string $tokenable_id
 * @property string $name
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 */
class PersonalAccessToken extends SanctumToken
{
    use HasUuids;

    protected $table = 'personal_access_tokens';
}
