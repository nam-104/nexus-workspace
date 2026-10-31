<?php

namespace Database\Factories;

use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from it.
 *
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    protected $model = Role::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $code = Str::lower(Str::random(8));

        return [
            'name' => 'Role '.$code,
            'code' => $code,
            'is_system' => false,
        ];
    }

    public function system(): static
    {
        return $this->state(['is_system' => true]);
    }
}
