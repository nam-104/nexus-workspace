<?php

namespace Database\Factories;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * The row of a file attached to a project itself; onTask() puts it on a task, onComment() on a comment. No file is written.
 * Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from it. Without a
 * project given, a new one is made in the same tenant.
 *
 * @extends Factory<Attachment>
 */
class AttachmentFactory extends Factory
{
    protected $model = Attachment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['project_id' => Project::factory()];
    }

    public function configure(): static
    {
        // Not mass assignable, so filled after making.
        return $this->afterMaking(function (Attachment $attachment): void {
            $attachment->forceFill([
                'original_name' => fake()->word().'.pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => fake()->numberBetween(1, 100000),
                'storage_path' => 'attachments/'.Str::uuid(),
            ]);
        });
    }

    public function onTask(Task $task): static
    {
        return $this->state(['project_id' => $task->project_id, 'task_id' => $task->id]);
    }

    public function onComment(Comment $comment): static
    {
        return $this->state(['project_id' => $comment->project_id, 'task_id' => $comment->task_id, 'comment_id' => $comment->id]);
    }

    public function createdBy(User $user): static
    {
        return $this->afterMaking(function (Attachment $attachment) use ($user): void {
            $attachment->created_by = $user->id;
        });
    }
}
