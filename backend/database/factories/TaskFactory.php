<?php

namespace Database\Factories;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Services\ProjectBoard;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * A task, TODO and MEDIUM. Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken
 * from it. Without a project given, a new one is made in the same tenant. The number is taken from the project
 * (projects.next_task_number moves on, as with the API) and the code follows from it.
 * The card goes to the end of the first column of its status.
 *
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    protected $model = Task::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'title' => 'Việc '.fake()->word().' '.fake()->word(),
            'description' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Task $task): void {
            if (! isset($task->number)) {
                // Taken from the project as the API takes it, in one statement: count() makes every task before it saves one.
                $taken = DB::selectOne('UPDATE projects SET next_task_number = next_task_number + 1 WHERE id = ? RETURNING next_task_number - 1 AS number', [$task->project_id]);
                $task->number = (int) $taken->number;
            }
            $task->code = Project::withTrashed()->whereKey($task->project_id)->value('code').'-'.$task->number;
            // count() makes every task before it saves one, so each would read the same end: the number sets them apart.
            $end = app(ProjectBoard::class)->endOf($task->project_id, $task->status ?? 'TODO');
            $task->column_id = $end['column_id'];
            $task->position = $end['position'] + $task->number * ProjectBoard::STEP;
        });
    }

    /** A subtask of $parent, in its project. */
    public function subtaskOf(Task $parent): static
    {
        return $this->state(['project_id' => $parent->project_id, 'parent_task_id' => $parent->id]);
    }

    /** The assignee is not mass assignable (the API checks who may be given a task), so it is filled after making. */
    public function assignedTo(string $tenantUserId): static
    {
        return $this->afterMaking(function (Task $task) use ($tenantUserId): void {
            $task->assignee_tenant_user_id = $tenantUserId;
        });
    }

    public function createdBy(User $user): static
    {
        return $this->afterMaking(function (Task $task) use ($user): void {
            $task->created_by = $user->id;
        });
    }
}
