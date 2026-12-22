<?php

namespace Database\Factories;

use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A person in a project workspace, by their tenant membership. Create inside a tenant context
 * (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from it. Without a workspace or a membership given,
 * a new one of each is made in the same tenant.
 *
 * @extends Factory<WorkspaceMember>
 */
class WorkspaceMemberFactory extends Factory
{
    protected $model = WorkspaceMember::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'tenant_user_id' => TenantUser::factory(),
            'role' => 'MEMBER',
        ];
    }

    public function owner(): static
    {
        return $this->state(['role' => 'OWNER']);
    }

    public function viewer(): static
    {
        return $this->state(['role' => 'VIEWER']);
    }
}
