<?php

namespace App\Modules\Notification\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The key in the names of the realtime channels of the tenant: one row per tenant, read and made by ChannelKeys.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $channel_key
 * @property Carbon $created_at
 * @property Carbon $updated_at when the channels last moved
 */
class ChannelKey extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'realtime_channel_keys';

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** Nothing here ever comes from input. */
    protected $fillable = [];
}
