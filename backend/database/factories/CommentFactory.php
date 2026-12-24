<?php

namespace Database\Factories;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A comment on a project itself; onTask() puts it on a task, replyTo() under another comment. Create inside a tenant
 * context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from it. Without a project given, a new one is
 * made in the same tenant.
 *
 * @extends Factory<Comment>
 */
class CommentFactory extends Factory
{
    protected $model = Comment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'body' => fake()->sentence(),
        ];
    }

    public function onTask(Task $task): static
    {
        return $this->state(['project_id' => $task->project_id, 'task_id' => $task->id]);
    }

    public function replyTo(Comment $parent): static
    {
        return $this->state(['project_id' => $parent->project_id, 'task_id' => $parent->task_id, 'parent_comment_id' => $parent->id]);
    }

    /** The writer is not mass assignable, so it is filled after making. */
    public function createdBy(User $user): static
    {
        return $this->afterMaking(function (Comment $comment) use ($user): void {
            $comment->created_by = $user->id;
        });
    }
}
