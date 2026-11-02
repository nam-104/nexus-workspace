<?php

namespace App\Modules\Identity\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * An API token (Sanctum) with a UUID key like every other table. The plain token a client holds is "<id>|<secret>";
 * only the SHA-256 of the secret is stored.
 *
 * Two kinds share the table: a mobile token belongs to a user (tenant_id is null), an integration token belongs to one
 * tenant (tenant_id set; its tokenable is the tenant). Rows with a tenant are protected by row-level security, so a
 * token is looked up through the database function find_personal_access_token, which needs no tenant context.
 *
 * @property string $id
 * @property string $tokenable_type
 * @property string $tokenable_id
 * @property string $name
 * @property string|null $tenant_id
 * @property string|null $created_by_user_id
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 */
final class PersonalAccessToken extends SanctumToken
{
    use HasUuids;

    protected $table = 'personal_access_tokens';

    /**
     * Finds the token a client sent ("<id>|<secret>", or the bare secret). Only a value that hashes to a stored token
     * is ever found; when an id is given it must be the id of that token.
     *
     * @param  string  $token
     */
    public static function findToken($token): ?static
    {
        $id = null;
        $secret = $token;

        if (str_contains($token, '|')) {
            [$id, $secret] = explode('|', $token, 2);
        }

        $instance = new self;
        $row = $instance->getConnection()->selectOne('select * from find_personal_access_token(?)', [hash('sha256', $secret)]);

        if ($row === null) {
            return null;
        }

        $found = $instance->newFromBuilder((array) $row);

        if ($id !== null && ! hash_equals((string) $found->getKey(), $id)) {
            return null;
        }

        return $found;
    }
}
