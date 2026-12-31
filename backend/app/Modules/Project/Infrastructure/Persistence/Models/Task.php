<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\Contracts\ScopedRecord;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A task of one project. number is given by the project (next_task_number) and never again; code is
 * "<project code>-<number>". A subtask has a parent in the same project and no subtask of its own. On the board the task
 * is a card at position in a column of its status; board_version counts the times it changed its place.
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
 * @property string|null $sprint_id null: in the backlog
 * @property string $column_id
 * @property int $position
 * @property int $board_version
 * @property string $priority
 * @property Carbon|null $due_date
 * @property string|null $assignee_tenant_user_id
 * @property string|null $created_by
 * @property string|null $assignee_id the user id of the assignee, only on a task read by TaskReader (no column)
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Collection<int, ProjectLabel> $labels
 */
class Task extends Model implements ScopedRecord
{
    /** @use HasFactory<TaskFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    public const STATUSES = ['TODO', 'IN_PROGRESS', 'IN_REVIEW', 'DONE', 'CANCELLED'];

    /** The statuses of a task that is no work any more: done, or dropped. */
    public const FINISHED = ['DONE', 'CANCELLED'];

    public const PRIORITIES = ['LOW', 'MEDIUM', 'HIGH', 'URGENT'];

    /** The most labels one task takes. */
    public const MAX_LABELS = 20;

    protected $table = 'tasks';

    /** The name of the assignee: set by TaskDetails::tell(), not a column. */
    public ?string $assigneeName = null;

    /** @var array<string, bool>|null what the caller may do with it: set by TaskDetails::tell(), not a column */
    public ?array $abilities = null;

    /** The number, the code, the place on the board, the sprint, the assignee and the creator are set by the use cases, never from input. */
    protected $fillable = ['project_id', 'parent_task_id', 'title', 'description', 'status', 'priority', 'due_date'];

    protected $casts = ['due_date' => 'date', 'number' => 'integer', 'position' => 'integer', 'board_version' => 'integer'];

    /**
     * The labels of the task, by name. For reading only: ManageTasks writes them, with the project in the row.
     *
     * @return BelongsToMany<ProjectLabel, $this>
     */
    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(ProjectLabel::class, 'task_labels', 'task_id', 'label_id')->orderBy('project_labels.name');
    }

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
