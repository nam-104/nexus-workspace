<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\Contracts\ScopedRecord;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A task of one project. number is given by the project (next_task_number) and never again; code is
 * "<project code>-<number>". A subtask has a parent in the same project and no subtask of its own.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string|null $parent_task_id
 * @property int $number
 * @property string $code
 * @property string $title
 * @property string|null $description
 * @property string $status
 * @property string $priority
 * @property Carbon|null $due_date
 * @property string|null $assignee_tenant_user_id
 * @property string|null $created_by
 * @property string|null $assignee_id the user id of the assignee, only on a task read by TaskReader (no column)
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Task extends Model implements ScopedRecord
{
    /** @use HasFactory<TaskFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    public const STATUSES = ['TODO', 'IN_PROGRESS', 'IN_REVIEW', 'DONE', 'CANCELLED'];

    public const PRIORITIES = ['LOW', 'MEDIUM', 'HIGH', 'URGENT'];

    protected $table = 'tasks';

    /** The number, the code, the assignee and the creator are set by the use cases, never from input. */
    protected $fillable = ['project_id', 'parent_task_id', 'title', 'description', 'status', 'priority', 'due_date'];

    protected $casts = ['due_date' => 'date', 'number' => 'integer'];

    public function scopeEmployeeId(): ?string
    {
        return null;
    }

    public function scopeDepartmentId(): ?string
    {
        return null;
    }

    public function scopeTeamId(): ?string
    {
        return null;
    }

    public function scopeWorkspaceId(): ?string
    {
        return null;
    }

    public function scopeProjectId(): ?string
    {
        return $this->project_id;
    }

    /** OWN on a task: the person who made it, or the person it is given to. */
    public function scopeOwners(): ?array
    {
        return ['user' => $this->created_by, 'membership' => $this->assignee_tenant_user_id];
    }

    protected static function newFactory(): TaskFactory
    {
        return TaskFactory::new();
    }
}
