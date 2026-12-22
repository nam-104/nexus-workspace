<?php

namespace Database\Seeders;

use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Development and test data: several tenants, each with an owner, a three-level department tree, employees, roles and
 * two project workspaces. Tenant-bound rows are created inside TenantContext::run(), which sets the tenant for the container and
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
                $membership = TenantUser::factory()->owner()->create(['user_id' => $owner->id]);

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

                // Two project workspaces made by the owner: one with a member and a viewer, one with the owner alone.
                $product = Workspace::factory()->createdBy($owner)->create(['code' => 'SP', 'name' => 'Sản phẩm']);
                WorkspaceMember::factory()->owner()->create(['workspace_id' => $product->id, 'tenant_user_id' => $membership->id]);
                WorkspaceMember::factory()->create(['workspace_id' => $product->id]);
                WorkspaceMember::factory()->viewer()->create(['workspace_id' => $product->id]);

                $internal = Workspace::factory()->createdBy($owner)->create(['code' => 'NB', 'name' => 'Nội bộ']);
                WorkspaceMember::factory()->owner()->create(['workspace_id' => $internal->id, 'tenant_user_id' => $membership->id]);
            });
        }
    }
}
