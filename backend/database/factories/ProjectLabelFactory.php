<?php

namespace Database\Factories;

use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectLabel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A label of a project. Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken
 * from it. Without a project given, a new one is made in the same tenant.
 *
 * @extends Factory<ProjectLabel>
 */
class ProjectLabelFactory extends Factory
{
    protected $model = ProjectLabel::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'name' => 'nhãn-'.Str::lower(Str::random(6)),
            'color' => '#'.Str::upper(substr(md5(Str::random(8)), 0, 6)),
        ];
    }
}
