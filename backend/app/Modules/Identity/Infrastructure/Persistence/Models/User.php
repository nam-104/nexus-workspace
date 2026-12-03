<?php

namespace App\Modules\Identity\Infrastructure\Persistence\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * Global login identity (one row per person, shared by every tenant); membership lives in Tenant\TenantUser.
 *
 * @property string $id
 * @property string $email
 * @property string $password_hash
 * @property string $full_name
 * @property string|null $avatar_url
 * @property string $status
 * @property Carbon|null $password_set_at when the person chose a password; null: made for an invitation, password unknown
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids;

    protected $table = 'users';

    /** status and the password are changed by dedicated flows, never by mass assignment. */
    protected $fillable = ['email', 'full_name', 'avatar_url'];

    protected $hidden = ['password_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['password_hash' => 'hashed', 'password_set_at' => 'datetime'];
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    /** The users table has no remember_token column: web sessions use Sanctum, not "remember me". */
    public function getRememberTokenName(): string
    {
        return '';
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }
}
