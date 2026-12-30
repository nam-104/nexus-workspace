<?php

namespace App\Modules\Notification\Infrastructure\Persistence\Models;

use App\Modules\Notification\Domain\NotificationType;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * How one member of the tenant wants to be told of one type of thing. No row: in the app and by email.
 * The key is (tenant_id, tenant_user_id, type).
 *
 * @property string $tenant_id
 * @property string $tenant_user_id
 * @property NotificationType $type
 * @property bool $in_app
 * @property bool $by_email
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class NotificationPreference extends Model
{
    use BelongsToTenant;

    protected $table = 'notification_preferences';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** Whose it is and of what type are not mass assignable, nor is the tenant (BelongsToTenant). */
    protected $fillable = ['in_app', 'by_email'];

    protected $casts = ['type' => NotificationType::class, 'in_app' => 'boolean', 'by_email' => 'boolean'];

    /**
     * Updates and deletes address the row by its whole composite key (Eloquent knows a single key only).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        foreach (['tenant_id', 'tenant_user_id', 'type'] as $column) {
            $query->where($column, $this->getRawOriginal($column) ?? $this->getAttribute($column));
        }

        return $query;
    }
}
