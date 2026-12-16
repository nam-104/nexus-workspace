<?php

namespace App\Modules\Tenant\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An invitation of one person to one workspace: it belongs to a membership that is still INVITED, and is open until it is
 * accepted or revoked. Only the SHA-256 of its token is kept, never the token.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $tenant_user_id
 * @property string $email
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $revoked_at
 * @property string|null $invited_by_user_id
 * @property bool $link_employee_by_email
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Invitation extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'invitations';

    /** Everything is set by the use cases (the token above all), never by mass assignment. */
    protected $guarded = ['*'];

    protected $hidden = ['token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'accepted_at' => 'datetime', 'revoked_at' => 'datetime', 'link_employee_by_email' => 'boolean'];
    }

    /**
     * @return HasMany<InvitationRole, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(InvitationRole::class);
    }

    /** One of 'open', 'expired', 'accepted' and 'revoked' at the given moment. */
    public function statusAt(Carbon $now): string
    {
        return match (true) {
            $this->accepted_at !== null => 'accepted',
            $this->revoked_at !== null => 'revoked',
            $this->expires_at->lessThanOrEqualTo($now) => 'expired',
            default => 'open',
        };
    }
}
