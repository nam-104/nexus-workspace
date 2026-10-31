<?php

namespace Database\Factories;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from it.
 *
 * @extends Factory<TenantUser>
 */
class TenantUserFactory extends Factory
{
    protected $model = TenantUser::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'employee_id' => null,
            'status' => 'ACTIVE',
            'is_owner' => false,
        ];
    }

    public function owner(): static
    {
        return $this->state(['is_owner' => true]);
    }

    public function invited(): static
    {
        return $this->state(['status' => 'INVITED']);
    }

    public function suspended(): static
    {
        return $this->state(['status' => 'SUSPENDED']);
    }
}
