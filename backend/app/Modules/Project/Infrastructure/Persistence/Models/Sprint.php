<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\SprintFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A sprint of one project, from start_date to end_date, both included. One sprint of a project is ACTIVE at most, and the
 * days of those not COMPLETED never overlap (both held by the database).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string $name
 * @property string|null $goal
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property string $status
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Sprint extends Model
{
    /** @use HasFactory<SprintFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    public const PLANNED = 'PLANNED';

    public const ACTIVE = 'ACTIVE';

    public const COMPLETED = 'COMPLETED';

    public const STATUSES = [self::PLANNED, self::ACTIVE, self::COMPLETED];

    /** How long a sprint may be, first and last day included. */
    public const MAX_DAYS = 90;

    protected $table = 'sprints';

    /** The status and its times are set by the use cases, never from input. */
    protected $fillable = ['project_id', 'name', 'goal', 'start_date', 'end_date'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'started_at' => 'datetime', 'completed_at' => 'datetime'];

    protected static function newFactory(): SprintFactory
    {
        return SprintFactory::new();
    }
}
