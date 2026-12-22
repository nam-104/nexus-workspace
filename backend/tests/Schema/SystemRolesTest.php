<?php

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Domain\PermissionDefinition;
use App\Modules\Authorization\Domain\SystemRole;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Shared\Contracts\DataScope;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-10 (step 10.2): the built-in roles of every tenant, their defaults, and what can never happen to them.

/**
 * The business error a piece of code ends with: [code, HTTP status], or null when it succeeds.
 *
 * @return array{string, int}|null
 */
function businessError(Closure $act): ?array
{
    try {
        $act();
    } catch (BusinessException $e) {
        return [$e->errorCode, $e->status];
    }

    return null;
}

/** @return list<string> */
function provision(string $tenantId): array
{
    return TenantRun::as($tenantId, fn () => app(ProvisionSystemRoles::class)());
}

/** @return array<string, string> permission code => data scope of one role, read past row-level security */
function grantsOf(string $tenantId, string $roleCode): array
{
    return Fx::db()->table('role_permissions as rp')
        ->join('roles as r', 'r.id', '=', 'rp.role_id')
        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->where('r.tenant_id', $tenantId)->where('r.code', $roleCode)
        ->orderBy('p.action')
        ->pluck('rp.data_scope', 'p.action')
        ->map(fn (mixed $scope) => (string) $scope)
        ->all();
}

/** @return array<string, string> the defaults the catalog promises a built-in role */
function catalogDefaults(SystemRole $role): array
{
    $defaults = [];
    foreach (PermissionCatalog::all() as $d) {
        if (($scope = $d->defaultFor($role)) !== null) {
            $defaults[$d->code] = $scope->value;
        }
    }
    ksort($defaults);

    return $defaults;
}

it('creates owner, admin and member as built-in roles with the catalog defaults', function () {
    $tenant = Fx::tenant();

    expect(provision($tenant))->toBe(['owner', 'admin', 'member']);

    $roles = Fx::db()->table('roles')->where('tenant_id', $tenant)->orderBy('code')->get(['code', 'name', 'is_system']);

    expect($roles->map(fn ($r) => [$r->code, $r->name, $r->is_system])->all())->toBe([
        ['admin', 'Admin', true], ['member', 'Member', true], ['owner', 'Owner', true],
    ])
        ->and(grantsOf($tenant, 'admin'))->toBe(catalogDefaults(SystemRole::Admin))
        // 43 permissions, six of them (salary, contract and personal data of employees) held by Owner alone.
        ->and(grantsOf($tenant, 'admin'))->toHaveCount(37)
        ->and(array_keys(grantsOf($tenant, 'admin')))->not->toContain('employee.salary.view')
        ->and(grantsOf($tenant, 'member'))->toBe(catalogDefaults(SystemRole::Member))
        ->and(grantsOf($tenant, 'owner'))->toBe([], 'the owner flag grants everything, not rows')
        ->and(Fx::db()->table('user_roles')->count())->toBe(0);
})->group('db', 'rbac', 'tenant');

it('changes nothing when run again, and keeps what the workspace changed', function () {
    $tenant = Fx::tenant();
    provision($tenant);
    $member = Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'member')->value('id');
    $salary = Fx::db()->table('permissions')->where('action', 'employee.salary.view')->value('id');
    $department = Fx::db()->table('permissions')->where('action', 'department.view')->value('id');
    Fx::db()->table('role_permissions')->where('role_id', $member)->where('permission_id', $salary)->delete();
    Fx::db()->table('role_permissions')->where('role_id', $member)->where('permission_id', $department)->update(['data_scope' => 'TENANT']);
    Fx::db()->table('roles')->where('id', $member)->update(['name' => 'Staff']);
    $before = [grantsOf($tenant, 'admin'), grantsOf($tenant, 'member')];

    expect(provision($tenant))->toBe([])
        ->and(Fx::db()->table('roles')->where('tenant_id', $tenant)->count())->toBe(3)
        ->and([grantsOf($tenant, 'admin'), grantsOf($tenant, 'member')])->toBe($before)
        ->and(grantsOf($tenant, 'member'))->not->toHaveKey('employee.salary.view')
        ->and(grantsOf($tenant, 'member')['department.view'])->toBe('TENANT')
        ->and(Fx::db()->table('roles')->where('id', $member)->value('name'))->toBe('Staff');
})->group('db', 'rbac', 'tenant');

it('creates only the built-in role that is missing', function () {
    $tenant = Fx::tenant();
    provision($tenant);
    Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'member')->delete();

    expect(provision($tenant))->toBe(['member'])
        ->and(grantsOf($tenant, 'member'))->toBe(catalogDefaults(SystemRole::Member));
})->group('db', 'rbac', 'tenant');

it('provisions one tenant without touching another', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();

    provision($a);

    expect(Fx::db()->table('roles')->where('tenant_id', $b)->count())->toBe(0)
        ->and(Fx::db()->table('role_permissions')->where('tenant_id', $b)->count())->toBe(0)
        ->and(Fx::db()->table('role_permissions')->distinct()->pluck('tenant_id')->all())->toBe([$a]);
})->group('db', 'rbac', 'tenant');

it('refuses to adopt a custom role that already uses a built-in code, creating nothing', function () {
    $tenant = Fx::tenant();
    Fx::role($tenant, 'admin');

    expect(businessError(fn () => provision($tenant)))->toBe(['role_code_reserved', 409]);

    expect(Fx::db()->table('roles')->where('tenant_id', $tenant)->pluck('code')->all())->toBe(['admin'])
        ->and(Fx::db()->table('role_permissions')->count())->toBe(0);
})->group('db', 'rbac', 'tenant');

it('does not grant a deprecated permission to a new tenant', function () {
    Fx::db()->table('permissions')->where('action', 'audit.view')->update(['deprecated_at' => now()]);
    $tenant = Fx::tenant();

    provision($tenant);

    expect(grantsOf($tenant, 'admin'))->not->toHaveKey('audit.view')
        ->and(grantsOf($tenant, 'admin'))->toHaveCount(36);
})->group('db', 'rbac', 'tenant');

it('never deletes a built-in role, nor changes its code or whether it is built in', function (string $change) {
    $tenant = Fx::tenant();
    provision($tenant);

    $act = fn (Role $r) => match ($change) {
        'delete' => $r->delete(),
        'code' => $r->forceFill(['code' => 'boss'])->save(),
        'custom' => $r->forceFill(['is_system' => false])->save(),
        default => throw new LogicException($change),
    };

    expect(businessError(fn () => TenantRun::as($tenant, fn () => $act(Role::query()->where('code', 'admin')->firstOrFail()))))->toBe(['system_role_protected', 409]);

    expect(Fx::db()->table('roles')->where('tenant_id', $tenant)->orderBy('code')->get(['code', 'is_system'])->map(fn ($r) => [$r->code, $r->is_system])->all())
        ->toBe([['admin', true], ['member', true], ['owner', true]]);
})->with(['delete', 'code', 'custom'])->group('db', 'rbac', 'tenant');

it('lets a workspace rename a built-in role', function () {
    $tenant = Fx::tenant();
    provision($tenant);

    TenantRun::as($tenant, fn () => Role::query()->where('code', 'member')->firstOrFail()->update(['name' => 'Staff']));

    expect(Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'member')->value('name'))->toBe('Staff');
})->group('db', 'rbac', 'tenant');

it('keeps the built-in codes for the built-in roles', function (string $how) {
    $tenant = Fx::tenant();

    $make = fn () => match ($how) {
        'create' => Role::query()->create(['name' => 'Fake owner', 'code' => 'owner']),
        'rename' => Role::query()->create(['name' => 'HR', 'code' => 'hr'])->update(['code' => 'member']),
        default => throw new LogicException($how),
    };

    expect(businessError(fn () => TenantRun::as($tenant, $make)))->toBe(['role_code_reserved', 422]);
    expect(Fx::db()->table('roles')->where('tenant_id', $tenant)->whereIn('code', ['owner', 'member'])->count())->toBe(0);
})->with(['create', 'rename'])->group('db', 'rbac', 'tenant');

it('never turns a custom role into a built-in one', function () {
    $tenant = Fx::tenant();

    expect(businessError(fn () => TenantRun::as($tenant, fn () => Role::query()->create(['name' => 'HR', 'code' => 'hr'])->forceFill(['is_system' => true])->save())))->toBe(['system_role_protected', 409]);
    expect(Fx::db()->table('roles')->where('tenant_id', $tenant)->where('is_system', true)->count())->toBe(0);
})->group('db', 'rbac', 'tenant');

it('still removes the built-in roles when the tenant itself is deleted', function () {
    $tenant = Fx::tenant();
    provision($tenant);

    Fx::db()->table('tenants')->where('id', $tenant)->delete();

    expect(Fx::db()->table('roles')->count())->toBe(0)
        ->and(Fx::db()->table('role_permissions')->count())->toBe(0);
})->group('db', 'rbac');

it('grants a new permission to the existing admin and member roles of every tenant, once', function () {
    [$a, $b] = [Fx::tenant(), Fx::tenant()];
    provision($a);
    provision($b);
    Fx::role($a, 'hr');
    $sync = fn (PermissionDefinition ...$extra) => app(SyncPermissions::class)([...PermissionCatalog::all(), ...array_values($extra)]);

    $result = $sync(
        new PermissionDefinition('project.view', 'View projects', true, ['admin' => DataScope::Tenant, 'member' => DataScope::Own]),
        new PermissionDefinition('project.delete', 'Delete projects', true, ['admin' => DataScope::Tenant]),
        new PermissionDefinition('billing.view', 'View billing'),
    );

    expect($result->created)->toBe(['project.view', 'project.delete', 'billing.view'])
        ->and($result->defaultGrants)->toBe(6);
    foreach ([$a, $b] as $tenant) {
        expect(grantsOf($tenant, 'admin'))->toMatchArray(['project.view' => 'TENANT', 'project.delete' => 'TENANT'])
            ->and(grantsOf($tenant, 'admin'))->not->toHaveKey('billing.view')
            ->and(grantsOf($tenant, 'member'))->toMatchArray(['project.view' => 'OWN'])
            ->and(grantsOf($tenant, 'member'))->not->toHaveKey('project.delete')
            ->and(grantsOf($tenant, 'owner'))->toBe([]);
    }
    expect(grantsOf($a, 'hr'))->toBe([], 'custom roles get nothing');

    // The member of tenant A drops project.view; the next sync does not give it back.
    Fx::db()->table('role_permissions')->where('tenant_id', $a)
        ->where('permission_id', Fx::db()->table('permissions')->where('action', 'project.view')->value('id'))
        ->where('role_id', Fx::db()->table('roles')->where('tenant_id', $a)->where('code', 'member')->value('id'))->delete();

    $again = $sync(
        new PermissionDefinition('project.view', 'View projects', true, ['admin' => DataScope::Tenant, 'member' => DataScope::Own]),
        new PermissionDefinition('project.delete', 'Delete projects', true, ['admin' => DataScope::Tenant]),
        new PermissionDefinition('billing.view', 'View billing'),
    );

    expect($again->changedNothing())->toBeTrue()
        ->and($again->defaultGrants)->toBe(0)
        ->and(grantsOf($a, 'member'))->not->toHaveKey('project.view');
})->group('db', 'rbac', 'tenant');

it('does not grant a restored permission again', function () {
    $tenant = Fx::tenant();
    provision($tenant);
    $member = Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'member')->value('id');
    Fx::db()->table('role_permissions')->where('role_id', $member)
        ->where('permission_id', Fx::db()->table('permissions')->where('action', 'member.view')->value('id'))->delete();
    $without = array_values(array_filter(PermissionCatalog::all(), fn (PermissionDefinition $d) => $d->code !== 'member.view'));
    app(SyncPermissions::class)($without);

    $result = app(SyncPermissions::class)(PermissionCatalog::all());

    expect($result->restored)->toBe(['member.view'])
        ->and($result->defaultGrants)->toBe(0)
        ->and(grantsOf($tenant, 'member'))->not->toHaveKey('member.view');
})->group('db', 'rbac', 'tenant');

it('provisions every active tenant from the command line, and again without changes', function () {
    [$a, $b] = [Fx::tenant(), Fx::tenant()];
    $suspended = Fx::tenant('SUSPENDED');
    provision($a);

    expect(Artisan::call('authorization:provision-system-roles'))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain("{$a}")->toContain('up to date')->toContain("{$b}")->toContain('created owner, admin, member')
        ->and(Fx::db()->table('roles')->where('tenant_id', $b)->count())->toBe(3)
        ->and(Fx::db()->table('roles')->where('tenant_id', $suspended)->count())->toBe(0);

    $rows = Fx::db()->table('role_permissions')->count();
    expect(Artisan::call('authorization:provision-system-roles', ['--tenant' => [$b]]))->toBe(0)
        ->and(Fx::db()->table('role_permissions')->count())->toBe($rows);
})->group('db', 'rbac', 'tenant');

it('reports a tenant it could not provision and goes on with the others', function () {
    $broken = Fx::tenant();
    Fx::role($broken, 'member');
    $fine = Fx::tenant();

    expect(Artisan::call('authorization:provision-system-roles'))->toBe(1)
        ->and(Artisan::output())->toContain($broken)->toContain('already uses the code [member]')
        ->and(Fx::db()->table('roles')->where('tenant_id', $fine)->count())->toBe(3)
        ->and(Fx::db()->table('roles')->where('tenant_id', $broken)->pluck('code')->all())->toBe(['member']);
})->group('db', 'rbac', 'tenant');
