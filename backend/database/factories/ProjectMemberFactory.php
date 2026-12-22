<?php

namespace Database\Factories;

use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A person in a project, by their tenant membership. Create inside a tenant context
 * (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from it. Without a project or a membership given, a new
 * one of each is made in the same tenant. The database does not ask that the person be in the project's workspace (the
 * API does): give a membership that is, when it matters.
 *
 * @extends Factory<ProjectMember>
 */
class ProjectMemberFactory extends Factory
{
    protected $model = ProjectMember::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'tenant_user_id' => TenantUser::factory(),
            'role' => 'MEMBER',
        ];
    }

    public function manager(): static
    {
        return $this->state(['role' => 'MANAGER']);
    }

    public function viewer(): static
    {
        return $this->state(['role' => 'VIEWER']);
    }
}
