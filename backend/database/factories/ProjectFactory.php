<?php

namespace Database\Factories;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Services\ProjectBoard;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A project, PLANNED, with the default columns of its board. Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from
 * it. Without a workspace given, a new one is made in the same tenant. It has no member: put the manager in with
 * ProjectMemberFactory.
 *
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    protected $model = Project::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'code' => Str::upper(Str::random(6)),
            'name' => 'Dự án '.fake()->word(),
            'description' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Project $project) => app(ProjectBoard::class)->addDefaultColumns($project->id));
    }

    /** status is not mass assignable (the API moves it through its transitions), so it is filled after making. */
    public function status(string $status): static
    {
        return $this->afterMaking(function (Project $project) use ($status): void {
            $project->status = $status;
        });
    }

    /** Archived from $from, which restoring goes back to. */
    public function archived(string $from = 'ACTIVE'): static
    {
        return $this->afterMaking(function (Project $project) use ($from): void {
            $project->status = 'ARCHIVED';
            $project->status_before_archive = $from;
        });
    }

    public function createdBy(User $user): static
    {
        return $this->afterMaking(function (Project $project) use ($user): void {
            $project->created_by = $user->id;
        });
    }
}
