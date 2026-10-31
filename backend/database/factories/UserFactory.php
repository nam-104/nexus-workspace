<?php

namespace Database\Factories;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => Str::lower(Str::random(10)).'@example.test',
            // The model hashes this on assignment (cast "hashed").
            'password_hash' => 'password',
            'full_name' => fake()->name(),
            'avatar_url' => null,
            'status' => 'ACTIVE',
        ];
    }

    public function blocked(): static
    {
        return $this->state(['status' => 'BLOCKED']);
    }
}
