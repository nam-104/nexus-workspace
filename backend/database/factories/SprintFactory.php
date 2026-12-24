<?php

namespace Database\Factories;

use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\Sprint;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A sprint of two weeks, PLANNED. Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is
 * taken from it. Without a project given, a new one is made in the same tenant. Each sprint made starts the day after the
 * one before it ended, so several in one project never overlap.
 *
 * @extends Factory<Sprint>
 */
class SprintFactory extends Factory
{
    protected $model = Sprint::class;

    private static int $made = 0;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = self::$made++;
        $start = today()->addDays($number * 14);

        return [
            'project_id' => Project::factory(),
            'name' => 'Sprint '.($number + 1),
            'goal' => null,
            'start_date' => $start,
            'end_date' => $start->copy()->addDays(13),
        ];
    }

    /** The status is not mass assignable (the API starts and completes a sprint), so it is filled after making. */
    public function active(): static
    {
        return $this->afterMaking(function (Sprint $sprint): void {
            $sprint->status = Sprint::ACTIVE;
            $sprint->started_at = now();
        });
    }

    public function completed(): static
    {
        return $this->afterMaking(function (Sprint $sprint): void {
            $sprint->status = Sprint::COMPLETED;
            $sprint->started_at = now()->subDay();
            $sprint->completed_at = now();
        });
    }
}
