<?php

namespace Database\Seeders;

use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectLabel;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Persistence\Models\TaskLabel;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Seeder;

/**
 * Development and test data: several tenants, each with an owner, a three-level department tree, employees, roles,
 * two project workspaces and two projects with tasks and labels. Tenant-bound rows are created inside TenantContext::run(), which sets the
 * tenant for the container and for row-level security in one transaction, so the seeder also works when run outside any
 * transaction (db:seed).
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
                $member = WorkspaceMember::factory()->create(['workspace_id' => $product->id]);
                WorkspaceMember::factory()->viewer()->create(['workspace_id' => $product->id]);

                $internal = Workspace::factory()->createdBy($owner)->create(['code' => 'NB', 'name' => 'Nội bộ']);
                WorkspaceMember::factory()->owner()->create(['workspace_id' => $internal->id, 'tenant_user_id' => $membership->id]);

                // Projects of the product workspace, their people taken from it (a project member is a workspace member):
                // one running with the owner as its manager and the member in it, one archived after it was completed.
                $app = Project::factory()->status('ACTIVE')->createdBy($owner)->create(['workspace_id' => $product->id, 'code' => 'APP', 'name' => 'Ứng dụng di động']);
                ProjectMember::factory()->manager()->create(['project_id' => $app->id, 'tenant_user_id' => $membership->id]);
                ProjectMember::factory()->create(['project_id' => $app->id, 'tenant_user_id' => $member->tenant_user_id]);
                $site = Project::factory()->archived('COMPLETED')->createdBy($owner)->create(['workspace_id' => $product->id, 'code' => 'WEB', 'name' => 'Trang giới thiệu']);
                ProjectMember::factory()->manager()->create(['project_id' => $site->id, 'tenant_user_id' => $membership->id]);

                // Tasks given only to the manager and the member of their project: one with a subtask, one of nobody.
                $bug = ProjectLabel::factory()->create(['project_id' => $app->id, 'name' => 'Lỗi', 'color' => '#D93F0B']);
                $feature = ProjectLabel::factory()->create(['project_id' => $app->id, 'name' => 'Tính năng', 'color' => '#0E8A16']);
                $signIn = Task::factory()->createdBy($owner)->assignedTo($member->tenant_user_id)->create(['project_id' => $app->id, 'title' => 'Đăng nhập bằng passkey', 'status' => 'IN_PROGRESS', 'priority' => 'HIGH', 'due_date' => now()->addWeek()->toDateString()]);
                Task::factory()->subtaskOf($signIn)->createdBy($owner)->assignedTo($member->tenant_user_id)->create(['title' => 'Thiết kế màn hình đăng nhập', 'status' => 'DONE']);
                $crash = Task::factory()->createdBy($owner)->assignedTo($membership->id)->create(['project_id' => $app->id, 'title' => 'Ứng dụng thoát khi mất mạng', 'status' => 'IN_REVIEW', 'priority' => 'URGENT']);
                Task::factory()->createdBy($owner)->create(['project_id' => $app->id, 'title' => 'Viết hướng dẫn sử dụng']);
                Task::factory()->createdBy($owner)->assignedTo($membership->id)->create(['project_id' => $site->id, 'title' => 'Đưa trang lên máy chủ', 'status' => 'DONE']);
                foreach ([[$signIn, $feature], [$crash, $bug]] as [$task, $label]) {
                    TaskLabel::query()->create(['project_id' => $task->project_id, 'task_id' => $task->id, 'label_id' => $label->id]);
                }
            });
        }
    }
}
