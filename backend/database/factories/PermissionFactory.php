<?php

namespace Database\Factories;

use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Permission>
 */
class PermissionFactory extends Factory
{
    protected $model = Permission::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'module' => 'employee',
            'action' => 'employee.'.Str::lower(Str::random(8)),
            'description' => null,
        ];
    }
}
