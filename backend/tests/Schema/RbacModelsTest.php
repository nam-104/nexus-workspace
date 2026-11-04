<?php

use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\Authorization\Infrastructure\Persistence\Models\RolePermission;
use App\Modules\Authorization\Infrastructure\Persistence\Models\UserRole;
use App\Shared\Contracts\DataScope;
use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-10 (step 10.1): the role-permission and user-role links as models, inside the tenant context.

function permissionId(string $code): string
{
    return (string) Fx::db()->table('permissions')->where('action', $code)->value('id');
}

it('grants a permission to a role with its data scope, filling the tenant from the context', function () {
    $tenant = Fx::tenant();
    $role = Fx::role($tenant, 'hr');

    TenantRun::as($tenant, function () use ($role) {
        Role::query()->findOrFail($role)->permissions()->attach(permissionId('employee.view'), ['data_scope' => DataScope::Department]);
        Role::query()->findOrFail($role)->permissions()->attach(permissionId('role.view'), ['data_scope' => DataScope::Tenant]);
    });

    $granted = TenantRun::as($tenant, fn () => Role::query()->findOrFail($role)->permissions()->orderBy('action')->get());

    expect($granted->pluck('action')->all())->toBe(['employee.view', 'role.view'])
        ->and($granted->first()?->grant)->toBeInstanceOf(RolePermission::class)
        ->and($granted->first()?->grant->data_scope)->toBe(DataScope::Department)
        ->and($granted->first()?->grant->tenant_id)->toBe($tenant)
        ->and(Fx::db()->table('role_permissions')->where('role_id', $role)->pluck('tenant_id')->unique()->all())->toBe([$tenant]);
})->group('db', 'rbac', 'tenant');

it('does not show the permission grants of another tenant', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    $roleA = Fx::role($a, 'hr');
    Fx::db()->table('role_permissions')->insert(['tenant_id' => $a, 'role_id' => $roleA, 'permission_id' => permissionId('employee.view'), 'data_scope' => 'TENANT']);

    expect(TenantRun::as($b, fn () => RolePermission::query()->count()))->toBe(0)
        ->and(TenantRun::as($b, fn () => Role::query()->find($roleA)))->toBeNull()
        ->and(TenantRun::as($a, fn () => RolePermission::query()->count()))->toBe(1);
})->group('db', 'rbac', 'tenant', 'rls');

it('gives a role to a person and takes exactly that one away again', function () {
    $tenant = Fx::tenant();
    $hr = Fx::role($tenant, 'hr');
    $sales = Fx::role($tenant, 'sales');
    [$ann, $bob] = [Fx::user(), Fx::user()];

    TenantRun::as($tenant, function () use ($hr, $sales, $ann, $bob) {
        UserRole::query()->create(['user_id' => $ann, 'role_id' => $hr]);
        UserRole::query()->create(['user_id' => $ann, 'role_id' => $sales]);
        UserRole::query()->create(['user_id' => $bob, 'role_id' => $hr]);

        UserRole::query()->where('user_id', $ann)->where('role_id', $hr)->firstOrFail()->delete();
    });

    $left = Fx::db()->table('user_roles')->orderBy('role_id')->get(['tenant_id', 'user_id', 'role_id'])
        ->map(fn ($r) => [$r->user_id, $r->role_id])->all();

    expect($left)->toEqualCanonicalizing([[$ann, $sales], [$bob, $hr]])
        ->and(TenantRun::as($tenant, fn () => Role::query()->findOrFail($hr)->assignments()->pluck('user_id')->all()))->toBe([$bob])
        ->and(TenantRun::as($tenant, fn () => UserRole::query()->firstOrFail()->role?->code))->toBeIn(['hr', 'sales']);
})->group('db', 'rbac', 'tenant');

it('does not give a role outside a tenant context, nor take tenant_id from input', function () {
    $tenant = Fx::tenant();
    $other = Fx::tenant();
    $role = Fx::role($tenant, 'hr');
    $user = Fx::user();

    expect(fn () => UserRole::query()->create(['user_id' => $user, 'role_id' => $role]))->toThrow(TenantContextNotFoundException::class);

    TenantRun::as($tenant, fn () => UserRole::query()->create(['user_id' => $user, 'role_id' => $role, 'tenant_id' => $other]));

    expect(Fx::db()->table('user_roles')->where('user_id', $user)->value('tenant_id'))->toBe($tenant);
})->group('db', 'rbac', 'tenant');

it('hides deprecated permissions from the active list', function () {
    Fx::db()->table('permissions')->where('action', 'audit.view')->update(['deprecated_at' => now()]);

    $active = Permission::query()->active()->pluck('action')->all();

    expect($active)->not->toContain('audit.view')
        ->and($active)->toContain('role.view')
        ->and(Permission::query()->where('action', 'audit.view')->firstOrFail()->deprecated_at)->not->toBeNull();
})->group('db', 'rbac');
