<?php

use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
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
