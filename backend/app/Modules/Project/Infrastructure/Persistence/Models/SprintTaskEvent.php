<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * What happened to a task in a running sprint: the change in the tasks of the sprint (total_delta) and in those still to
 * do (remaining_delta). Rows are only added (the database refuses the rest); SprintLog writes them, SprintBurndown adds
 * them up.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string $sprint_id
 * @property string $task_id
 * @property int $total_delta
 * @property int $remaining_delta
 */
class SprintTaskEvent extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'sprint_task_events';

    public $timestamps = false;

    protected $fillable = ['project_id', 'sprint_id', 'task_id', 'total_delta', 'remaining_delta', 'occurred_at'];
}
