<?php

namespace App\Modules\Tenant\Infrastructure\Persistence\Models;

use App\Shared\Contracts\RealtimeAccess;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\TenantUserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Membership of a user in a tenant (invited, active, suspended). The link to the HR profile is only the
 * employee_id column: the Employee model belongs to another module and is reached through its contract.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string|null $employee_id
 * @property string $status
 * @property string|null $suspension_reason
 * @property bool $is_owner
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class TenantUser extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TenantUserFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'tenant_users';

    /** The status, ownership, tenant and employee link are set by the invitation/membership flows, not by mass assignment. */
    protected $fillable = ['user_id'];

    /** Whoever stops being an active member, or the owner, is let out of the realtime channels too, whichever flow it was. */
    protected static function booted(): void
    {
        static::updated(function (TenantUser $member): void {
            $out = $member->wasChanged('status') && $member->getOriginal('status') === 'ACTIVE';
            if ($out || ($member->wasChanged('is_owner') && ! $member->is_owner)) {
                $member->letOutOfRealtime();
            }
        });
        static::deleted(function (TenantUser $member): void {
            if ($member->status === 'ACTIVE') { // an invitation that is withdrawn takes nothing away
                $member->letOutOfRealtime();
            }
        });
    }

    private function letOutOfRealtime(): void
    {
        app(RealtimeAccess::class)->narrowed();
        app(RealtimeAccess::class)->disconnect($this->user_id);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_owner' => 'boolean'];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    protected static function newFactory(): TenantUserFactory
    {
        return TenantUserFactory::new();
    }
}
