<?php

namespace Database\Factories;

use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from it.
 *
 * @extends Factory<Department>
 */
class DepartmentFactory extends Factory
{
    protected $model = Department::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'parent_id' => null,
            'name' => 'Phòng '.fake()->word(),
            'code' => Str::upper(Str::random(6)),
        ];
    }

    public function childOf(Department $parent): static
    {
        return $this->state(['parent_id' => $parent->id]);
    }
}
