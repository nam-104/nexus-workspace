<?php

namespace Database\Factories;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Create inside a tenant context (App\Shared\MultiTenancy\TenantContext::run); tenant_id is taken from it.
 *
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => null,
            'department_id' => null,
            'employee_code' => 'E-'.Str::upper(Str::random(6)),
            'full_name' => fake()->name(),
            'email' => Str::lower(Str::random(10)).'@example.test',
            'phone' => null,
            'status' => 'ACTIVE',
            'joined_date' => fake()->dateTimeBetween('-3 years', 'now')->format('Y-m-d'),
        ];
    }

    public function inDepartment(string $departmentId): static
    {
        return $this->state(['department_id' => $departmentId]);
    }

    public function terminated(): static
    {
        return $this->state(['status' => 'TERMINATED']);
    }
}
