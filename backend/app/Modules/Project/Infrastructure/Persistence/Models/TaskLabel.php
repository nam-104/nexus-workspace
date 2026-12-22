<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A label on a task (task_labels). The key is (tenant_id, task_id, label_id); project_id is there so the database holds
 * the task and the label to the same project.
 *
 * @property string $tenant_id
 * @property string $project_id
 * @property string $task_id
 * @property string $label_id
 * @property Carbon $created_at
 */
class TaskLabel extends Model
{
    use BelongsToTenant;

    protected $table = 'task_labels';

    public $incrementing = false;

    public $timestamps = false;

    /** tenant_id comes from the current tenant (BelongsToTenant), never from input. */
    protected $fillable = ['project_id', 'task_id', 'label_id'];

    protected $casts = ['created_at' => 'datetime'];

    /**
     * Updates and deletes address the row by its whole composite key (Eloquent knows a single key only).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        foreach (['tenant_id', 'task_id', 'label_id'] as $column) {
            $query->where($column, $this->getOriginal($column) ?? $this->getAttribute($column));
        }

        return $query;
    }
}
