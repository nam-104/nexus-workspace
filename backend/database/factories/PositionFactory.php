<?php

namespace Database\Factories;

use App\Modules\Organization\Infrastructure\Persistence\Models\Position;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from it.
 *
 * @extends Factory<Position>
 */
class PositionFactory extends Factory
{
    protected $model = Position::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Vị trí '.fake()->word(),
            'code' => Str::upper(Str::random(6)),
            'level' => fake()->numberBetween(1, 10),
        ];
    }
}
