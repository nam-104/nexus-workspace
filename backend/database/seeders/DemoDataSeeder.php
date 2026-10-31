<?php

namespace Database\Seeders;

use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Development and test data: several tenants, each with an owner, a three-level department tree, employees and
 * roles. Tenant-bound rows are created inside TenantContext::run(), which sets the tenant for the container and
 * for row-level security in one transaction, so the seeder also works when run outside any transaction (db:seed).
 */
class DemoDataSeeder extends Seeder
{
    public function __construct(private readonly TenantContext $context) {}

    public function run(int $tenants = 3): void
    {
        for ($i = 0; $i < $tenants; $i++) {
            $tenant = Tenant::factory()->create();
            $owner = User::factory()->create();

            $this->context->run($tenant->id, function () use ($owner): void {
                TenantUser::factory()->owner()->create(['user_id' => $owner->id]);

                $root = Department::factory()->create(['name' => 'Ban giám đốc', 'code' => 'BGD']);
                $departments = [$root];

                foreach (['KT' => 'Kỹ thuật', 'NS' => 'Nhân sự'] as $code => $name) {
                    $child = Department::factory()->childOf($root)->create(['name' => $name, 'code' => $code]);
                    $departments[] = $child;
                    $departments[] = Department::factory()->childOf($child)->create(['code' => $code.'-1']);
                }

                foreach ($departments as $department) {
                    Employee::factory()->count(3)->inDepartment($department->id)->create();
                }

                foreach (['owner' => 'Chủ sở hữu', 'admin' => 'Quản trị', 'member' => 'Thành viên'] as $code => $name) {
                    Role::factory()->system()->create(['name' => $name, 'code' => $code]);
                }
            });
        }
    }
}
