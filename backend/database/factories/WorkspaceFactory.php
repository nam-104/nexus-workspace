<?php

namespace Database\Factories;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A project workspace. Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken
 * from it. It has no member: put the owner in with WorkspaceMemberFactory.
 *
 * @extends Factory<Workspace>
 */
class WorkspaceFactory extends Factory
{
    protected $model = Workspace::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => Str::upper(Str::random(6)),
            'name' => 'Dự án '.fake()->word(),
            'description' => null,
        ];
    }

    /** created_by is not mass assignable (the API sets it from the caller), so it is filled after making. */
    public function createdBy(User $user): static
    {
        return $this->afterMaking(function (Workspace $workspace) use ($user): void {
            $workspace->created_by = $user->id;
        });
    }
}
