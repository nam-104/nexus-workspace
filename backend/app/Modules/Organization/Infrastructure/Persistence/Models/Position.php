<?php

namespace App\Modules\Organization\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\PositionFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A job title of one tenant, with a level for ordering. Belongs to no department.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $code
 * @property int $level
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Position extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PositionFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'positions';

    protected $fillable = ['name', 'code', 'level'];

    protected $casts = ['level' => 'integer'];

    protected static function newFactory(): PositionFactory
    {
        return PositionFactory::new();
    }
}
