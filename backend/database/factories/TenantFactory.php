<?php

namespace Database\Factories;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'status' => 'ACTIVE',
            'plan_code' => 'STARTER',
        ];
    }

    public function suspended(): static
    {
        return $this->state(['status' => 'SUSPENDED']);
    }
}
