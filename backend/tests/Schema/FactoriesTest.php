<?php

use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectLabel;
use App\Modules\Project\Infrastructure\Persistence\Models\ProjectMember;
use App\Modules\Project\Infrastructure\Persistence\Models\Task;
use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\MultiTenancy\TenantContext;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-04: factories produce rows the database accepts (composite foreign keys, CHECK constraints, unique keys).

it('builds a whole tenant without violating any constraint', function () {
    $tenant = Tenant::factory()->create();

    app(TenantContext::class)->run($tenant->id, function () {
        $root = Department::factory()->create();
        $child = Department::factory()->childOf($root)->create();
        $employees = Employee::factory()->count(3)->inDepartment($child->id)->create();
        $owner = TenantUser::factory()->owner()->create(['employee_id' => $employees->first()?->id]);
        // The link is two-way: employees.user_id mirrors tenant_users.employee_id.
        $employees->first()?->forceFill(['user_id' => $owner->user_id])->save();
        Role::factory()->count(2)->create();

        expect($child->parent_id)->toBe($root->id)
            ->and($employees->pluck('department_id')->unique()->all())->toBe([$child->id])
            ->and($owner->is_owner)->toBeTrue();
    });

    $db = Fx::db();
    expect($db->table('departments')->where('tenant_id', $tenant->id)->count())->toBe(2)
        ->and($db->table('employees')->where('tenant_id', $tenant->id)->count())->toBe(3)
        ->and($db->table('roles')->where('tenant_id', $tenant->id)->count())->toBe(2)
        ->and($db->table('tenant_users')->where('tenant_id', $tenant->id)->count())->toBe(1);
})->group('db');

it('builds project workspaces and their members in one tenant without violating any constraint', function () {
    $tenant = Tenant::factory()->create();
    $creator = User::factory()->create();

    app(TenantContext::class)->run($tenant->id, function () use ($creator) {
        $workspace = Workspace::factory()->createdBy($creator)->create();
        $owner = WorkspaceMember::factory()->owner()->create(['workspace_id' => $workspace->id]);
        WorkspaceMember::factory()->viewer()->create(['workspace_id' => $workspace->id]);
        // Without a workspace or a membership given, both are made in the same tenant.
        WorkspaceMember::factory()->count(3)->create();
        Workspace::factory()->count(20)->create();

        expect($workspace->created_by)->toBe($creator->id)
            ->and($owner->role)->toBe('OWNER');
    });

    $db = Fx::db();
    expect($db->table('workspaces')->where('tenant_id', $tenant->id)->count())->toBe(24) // 1, 3 made for the members, 20
        ->and($db->table('workspace_members')->where('tenant_id', $tenant->id)->count())->toBe(5)
        ->and($db->table('workspace_members')->where('tenant_id', '!=', $tenant->id)->count())->toBe(0);
})->group('db');

it('builds projects in every status and their members in one tenant without violating any constraint', function () {
    $tenant = Tenant::factory()->create();
    $creator = User::factory()->create();

    app(TenantContext::class)->run($tenant->id, function () use ($creator) {
        $workspace = Workspace::factory()->create();
        $project = Project::factory()->createdBy($creator)->create(['workspace_id' => $workspace->id]);
        foreach (['ACTIVE', 'ON_HOLD', 'COMPLETED'] as $status) {
            Project::factory()->status($status)->create(['workspace_id' => $workspace->id]);
        }
        $archived = Project::factory()->archived('COMPLETED')->create(['workspace_id' => $workspace->id]);
        $manager = ProjectMember::factory()->manager()->create(['project_id' => $project->id]);
        ProjectMember::factory()->viewer()->create(['project_id' => $project->id]);
        // Without a project or a membership given, both are made in the same tenant (and a workspace for the project).
        ProjectMember::factory()->count(2)->create();
        Project::factory()->count(20)->create(['workspace_id' => $workspace->id]);

        expect($project->created_by)->toBe($creator->id)
            ->and($project->refresh()->status)->toBe('PLANNED')
            ->and($archived->refresh()->status_before_archive)->toBe('COMPLETED')
            ->and($manager->role)->toBe('MANAGER');
    });

    $db = Fx::db();
    expect($db->table('projects')->where('tenant_id', $tenant->id)->count())->toBe(27) // 1, 3, 1, 2 made for the members, 20
        ->and($db->table('projects')->where('tenant_id', $tenant->id)->distinct()->count('status'))->toBe(5)
        ->and($db->table('project_members')->where('tenant_id', $tenant->id)->count())->toBe(4)
        ->and($db->table('projects')->where('tenant_id', '!=', $tenant->id)->count())->toBe(0);
})->group('db');

it('builds tasks, subtasks and labels of a project without violating any constraint', function () {
    $tenant = Tenant::factory()->create();
    $creator = User::factory()->create();

    app(TenantContext::class)->run($tenant->id, function () use ($creator) {
        $project = Project::factory()->create(['code' => 'MOB']);
        $member = TenantUser::factory()->create();
        $parent = Task::factory()->createdBy($creator)->assignedTo($member->id)->create(['project_id' => $project->id]);
        $child = Task::factory()->subtaskOf($parent)->create();
        Task::factory()->count(20)->create(['project_id' => $project->id]);
        // Without a project given, one is made in the same tenant.
        Task::factory()->create();
        $label = ProjectLabel::factory()->create(['project_id' => $project->id]);
        ProjectLabel::factory()->count(5)->create(['project_id' => $project->id]);

        expect($parent->code)->toBe('MOB-1')
            ->and($child->refresh()->number)->toBe(2)
            ->and($child->parent_task_id)->toBe($parent->id)
            ->and($parent->refresh()->status)->toBe('TODO')
            ->and($parent->assignee_tenant_user_id)->toBe($member->id)
            ->and($label->color)->toMatch('/^#[0-9A-F]{6}$/')
            ->and($project->refresh()->next_task_number)->toBe(23);
    });

    $db = Fx::db();
    expect($db->table('tasks')->where('tenant_id', $tenant->id)->count())->toBe(23)
        ->and($db->table('tasks')->where('tenant_id', $tenant->id)->where('code', 'MOB-22')->exists())->toBeTrue()
        ->and($db->table('project_labels')->where('tenant_id', $tenant->id)->count())->toBe(6);
})->group('db');

it('generates unique business keys so many records can be created together', function () {
    $tenant = Tenant::factory()->count(5)->create();
    $tenantId = $tenant->first()?->id;
    expect($tenantId)->toBeString();

    app(TenantContext::class)->run((string) $tenantId, function () {
        Department::factory()->count(20)->create();
        Employee::factory()->count(20)->create();
        Role::factory()->count(20)->create();
    });

    // The permission list is global and read-only for the application role (P1-10): written as the platform role.
    $catalog = Permission::count();
    Permission::factory()->count(20)->connection('pgsql_admin')->create();
    User::factory()->count(20)->create();

    expect(Department::withoutGlobalScopes()->count())->toBe(0, 'invisible outside the context')
        ->and(Permission::count())->toBe($catalog + 20)
        ->and(User::count())->toBe(20)
        ->and(Tenant::count())->toBe(5);
})->group('db');

it('offers states for the lifecycle values that the CHECK constraints allow', function () {
    $tenant = Tenant::factory()->suspended()->create();
    User::factory()->blocked()->create();

    app(TenantContext::class)->run($tenant->id, function () {
        $invited = TenantUser::factory()->invited()->create();
        $suspended = TenantUser::factory()->suspended()->create();
        $terminated = Employee::factory()->terminated()->create();
        $system = Role::factory()->system()->create();

        expect($invited->status)->toBe('INVITED')
            ->and($suspended->status)->toBe('SUSPENDED')
            ->and($terminated->status)->toBe('TERMINATED')
            ->and($system->is_system)->toBeTrue();
    });

    expect($tenant->status)->toBe('SUSPENDED');
})->group('db');
