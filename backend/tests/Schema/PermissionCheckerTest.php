<?php

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Domain\PermissionDefinition;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Modules\Authorization\Infrastructure\Persistence\Models\UserRole;
use App\Modules\Authorization\Infrastructure\Services\PermissionCacheVersion;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\PermissionChecker;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-10 (step 10.3): the effective permissions of a person in a tenant, and their cache.

/** A tenant with its built-in roles. */
function rbacTenant(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());

    return $tenant;
}

/**
 * A user with a membership of the tenant, holding the given roles (codes).
 *
 * @param  list<string>  $roles
 */
function memberWithRoles(string $tenant, array $roles = [], string $status = 'ACTIVE', bool $owner = false, bool $deleted = false): string
{
    $user = Fx::user();
    $membership = Fx::membership($tenant, $user, $status, null, $deleted);
    Fx::db()->table('tenant_users')->where('id', $membership)->update(['is_owner' => $owner]);
    foreach ($roles as $code) {
        Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $user, 'role_id' => roleIdOf($tenant, $code)]);
    }

    return $user;
}

function roleIdOf(string $tenant, string $code): string
{
    return (string) Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', $code)->value('id');
}

/**
 * A custom role with the given grants (code => scope), written past the model, as set-up.
 *
 * @param  array<string, string>  $grants
 */
function customRole(string $tenant, string $code, array $grants): string
{
    $role = Fx::role($tenant, $code);
    foreach ($grants as $permission => $scope) {
        Fx::db()->table('role_permissions')->insert([
            'tenant_id' => $tenant, 'role_id' => $role, 'data_scope' => $scope,
            'permission_id' => Fx::db()->table('permissions')->where('action', $permission)->value('id'),
        ]);
    }

    return $role;
}

function scopeIn(string $tenant, string $user, string $permission): ?DataScope
{
    return TenantRun::as($tenant, fn () => app(PermissionChecker::class)->scope($user, $permission));
}

it('gives the owner every permission of the catalog for the whole workspace, without any role', function () {
    $tenant = rbacTenant();
    $owner = memberWithRoles($tenant, owner: true);

    foreach (PermissionCatalog::codes() as $code) {
        expect(scopeIn($tenant, $owner, $code))->toBe(DataScope::Tenant, $code);
    }
})->group('db', 'rbac', 'tenant');

it('gives nothing to someone who is not an active member, owner flag or roles notwithstanding', function (string $status, bool $deleted) {
    $tenant = rbacTenant();
    $user = memberWithRoles($tenant, ['admin'], $status, owner: true, deleted: $deleted);

    expect(scopeIn($tenant, $user, 'role.view'))->toBeNull()
        ->and(scopeIn($tenant, $user, 'workspace.view'))->toBeNull();
})->with([
    'invited' => ['INVITED', false],
    'suspended' => ['SUSPENDED', false],
    'removed' => ['ACTIVE', true],
])->group('db', 'rbac', 'tenant', 'sec');

it('gives nothing to a stranger, nor to a member without roles', function () {
    $tenant = rbacTenant();
    $stranger = Fx::user();
    $bare = memberWithRoles($tenant);

    expect(scopeIn($tenant, $stranger, 'workspace.view'))->toBeNull()
        ->and(scopeIn($tenant, $bare, 'workspace.view'))->toBeNull();
})->group('db', 'rbac', 'tenant');

it('follows the roles of a member: admin, member, and the union of several, the widest scope winning', function () {
    $tenant = rbacTenant();
    $admin = memberWithRoles($tenant, ['admin']);
    $member = memberWithRoles($tenant, ['member']);
    customRole($tenant, 'hr', ['employee.view' => 'DEPARTMENT', 'employee.salary.view' => 'DEPARTMENT']);
    $both = memberWithRoles($tenant, ['member', 'hr']);

    expect(scopeIn($tenant, $admin, 'employee.update'))->toBe(DataScope::Tenant)
        ->and(scopeIn($tenant, $admin, 'employee.salary.update'))->toBeNull()
        ->and(scopeIn($tenant, $member, 'employee.view'))->toBe(DataScope::Own)
        ->and(scopeIn($tenant, $member, 'employee.update'))->toBeNull()
        ->and(scopeIn($tenant, $member, 'role.view'))->toBeNull()
        ->and(scopeIn($tenant, $both, 'employee.view'))->toBe(DataScope::Department)
        ->and(scopeIn($tenant, $both, 'employee.salary.view'))->toBe(DataScope::Department)
        ->and(scopeIn($tenant, $both, 'employee.contract.view'))->toBeNull()
        ->and(scopeIn($tenant, $both, 'workspace.view'))->toBe(DataScope::Tenant)
        ->and(TenantRun::as($tenant, fn () => app(PermissionChecker::class)->allows($both, 'employee.update')))->toBeFalse()
        ->and(TenantRun::as($tenant, fn () => app(PermissionChecker::class)->allows($both, 'employee.view')))->toBeTrue();
})->group('db', 'rbac', 'tenant');

it('counts only the roles of the tenant being checked', function () {
    $a = rbacTenant();
    $b = rbacTenant();
    $user = memberWithRoles($a, ['admin']);
    Fx::membership($b, $user);

    expect(scopeIn($a, $user, 'role.view'))->toBe(DataScope::Tenant)
        ->and(scopeIn($b, $user, 'role.view'))->toBeNull()
        ->and(scopeIn($b, $user, 'workspace.view'))->toBeNull();
})->group('db', 'rbac', 'tenant', 'sec');

it('ignores a deprecated permission even while a role still holds it', function () {
    $tenant = rbacTenant();
    $admin = memberWithRoles($tenant, ['admin']);
    $owner = memberWithRoles($tenant, owner: true);

    app(SyncPermissions::class)(array_values(array_filter(PermissionCatalog::all(), fn (PermissionDefinition $d) => $d->code !== 'audit.view')));

    expect(scopeIn($tenant, $admin, 'audit.view'))->toBeNull()
        ->and(scopeIn($tenant, $admin, 'role.view'))->toBe(DataScope::Tenant)
        ->and(scopeIn($tenant, $owner, 'role.view'))->toBe(DataScope::Tenant);
})->group('db', 'rbac', 'tenant');

it('refuses a code that is not in the catalog, and allows nothing outside a tenant', function () {
    $tenant = rbacTenant();
    $admin = memberWithRoles($tenant, ['admin']);

    expect(fn () => scopeIn($tenant, $admin, 'role.viewx'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => scopeIn($tenant, $admin, 'role.*'))->toThrow(InvalidArgumentException::class)
        ->and(app(PermissionChecker::class)->allows($admin, 'role.view'))->toBeFalse();
})->group('db', 'rbac', 'tenant');

it('serves the role-derived permissions from the cache until something changes', function () {
    $tenant = rbacTenant();
    $hr = customRole($tenant, 'hr', ['employee.view' => 'OWN']);
    $user = memberWithRoles($tenant, ['hr']);
    expect(scopeIn($tenant, $user, 'employee.view'))->toBe(DataScope::Own);

    // A change that skips the models (no announcement) is not seen: the answer comes from the cache.
    Fx::db()->table('role_permissions')->where('role_id', $hr)->update(['data_scope' => 'TENANT']);
    expect(scopeIn($tenant, $user, 'employee.view'))->toBe(DataScope::Own);

    // The same kind of change through the models is seen at once.
    TenantRun::as($tenant, fn () => Role::query()->findOrFail($hr)->permissions()->updateExistingPivot(
        Fx::db()->table('permissions')->where('action', 'employee.view')->value('id'), ['data_scope' => DataScope::Department],
    ));
    expect(scopeIn($tenant, $user, 'employee.view'))->toBe(DataScope::Department);
})->group('db', 'rbac', 'tenant');

it('sees every kind of change at once: grant, revoke, assign, unassign, delete a role, catalog sync', function () {
    $tenant = rbacTenant();
    $hr = customRole($tenant, 'hr', []);
    $user = memberWithRoles($tenant, ['hr']);
    $roleView = (string) Fx::db()->table('permissions')->where('action', 'role.view')->value('id');
    $check = fn () => scopeIn($tenant, $user, 'role.view');

    expect($check())->toBeNull();

    TenantRun::as($tenant, fn () => Role::query()->findOrFail($hr)->permissions()->attach($roleView, ['data_scope' => DataScope::Tenant]));
    expect($check())->toBe(DataScope::Tenant, 'granted');

    TenantRun::as($tenant, fn () => Role::query()->findOrFail($hr)->permissions()->detach($roleView));
    expect($check())->toBeNull('revoked');

    TenantRun::as($tenant, fn () => UserRole::query()->create(['user_id' => $user, 'role_id' => roleIdOf($tenant, 'admin')]));
    expect($check())->toBe(DataScope::Tenant, 'assigned');

    TenantRun::as($tenant, fn () => UserRole::query()->where('user_id', $user)->where('role_id', roleIdOf($tenant, 'admin'))->firstOrFail()->delete());
    expect($check())->toBeNull('unassigned');

    TenantRun::as($tenant, fn () => Role::query()->findOrFail($hr)->permissions()->attach($roleView, ['data_scope' => DataScope::Tenant]));
    expect($check())->toBe(DataScope::Tenant);
    TenantRun::as($tenant, fn () => Role::query()->findOrFail($hr)->delete());
    expect($check())->toBeNull('role deleted');

    $admin = memberWithRoles($tenant, ['admin']);
    expect(scopeIn($tenant, $admin, 'audit.view'))->toBe(DataScope::Tenant);
    app(SyncPermissions::class)(array_values(array_filter(PermissionCatalog::all(), fn (PermissionDefinition $d) => $d->code !== 'audit.view')));
    expect(scopeIn($tenant, $admin, 'audit.view'))->toBeNull('deprecated by a sync');
})->group('db', 'rbac', 'tenant');

it('keeps one tenant\'s cache apart from another\'s', function () {
    $a = rbacTenant();
    $b = rbacTenant();
    $user = memberWithRoles($a, ['member']);
    Fx::membership($b, $user);
    expect(scopeIn($a, $user, 'workspace.view'))->toBe(DataScope::Tenant)
        ->and(scopeIn($b, $user, 'workspace.view'))->toBeNull();

    $versionB = TenantRun::as($b, fn () => app(PermissionCacheVersion::class)->current());
    TenantRun::as($a, fn () => UserRole::query()->where('user_id', $user)->firstOrFail()->delete());

    expect(TenantRun::as($b, fn () => app(PermissionCacheVersion::class)->current()))->toBe($versionB, 'B untouched')
        ->and(scopeIn($a, $user, 'workspace.view'))->toBeNull();
})->group('db', 'rbac', 'tenant');

it('announces a change only once the transaction has committed', function () {
    $tenant = rbacTenant();
    $hr = customRole($tenant, 'hr', []);
    $before = TenantRun::as($tenant, fn () => app(PermissionCacheVersion::class)->current());

    TenantRun::as($tenant, function () use ($hr, $before) {
        Role::query()->findOrFail($hr)->permissions()->attach(Fx::db()->table('permissions')->where('action', 'role.view')->value('id'), ['data_scope' => DataScope::Tenant]);
        expect(app(PermissionCacheVersion::class)->current())->toBe($before, 'not before the commit');
    });

    expect(TenantRun::as($tenant, fn () => app(PermissionCacheVersion::class)->current()))->not->toBe($before);

    // A rolled-back change announces nothing.
    $after = TenantRun::as($tenant, fn () => app(PermissionCacheVersion::class)->current());
    try {
        TenantRun::as($tenant, function () use ($hr) {
            Role::query()->findOrFail($hr)->permissions()->detach();
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }
    expect(TenantRun::as($tenant, fn () => app(PermissionCacheVersion::class)->current()))->toBe($after);
})->group('db', 'rbac', 'tenant');

it('costs a fixed number of queries per check once the cache is warm', function () {
    $tenant = rbacTenant();
    $user = memberWithRoles($tenant, ['member', 'admin']);
    $owner = memberWithRoles($tenant, owner: true);
    scopeIn($tenant, $user, 'role.view');

    $count = function (Closure $checks) use ($tenant): int {
        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            if (! str_contains($query->sql, 'set_config')) {
                $queries++;
            }
        });

        TenantRun::as($tenant, function () use ($checks): void {
            $checks();
        });

        return $queries;
    };

    $one = $count(fn () => app(PermissionChecker::class)->allows($user, 'role.view'));
    $ten = $count(fn () => collect(PermissionCatalog::codes())->take(10)->each(fn (string $c) => app(PermissionChecker::class)->allows($user, $c)));
    $ownerOne = $count(fn () => app(PermissionChecker::class)->allows($owner, 'role.view'));

    expect($one)->toBe(2, 'owner? member?')
        ->and($ten)->toBe(20, 'no query for the roles: they come from the cache')
        ->and($ownerOne)->toBe(1);
})->group('db', 'rbac', 'tenant');

it('answers through PgBouncer as it does directly', function () {
    config(['database.connections.pooled_app' => config('database.connections.pgsql_pooled'), 'database.default' => 'pooled_app']);
    DB::purge('pooled_app');

    try {
        DB::connection('pooled_app')->selectOne('select 1');
    } catch (QueryException $e) {
        if (getenv('NEXUS_REQUIRE_POOL')) {
            throw $e;
        }

        Assert::markTestSkipped('PgBouncer is not reachable: '.$e->getMessage());
    }

    $a = rbacTenant();
    $b = rbacTenant();
    $user = memberWithRoles($a, ['admin']);
    Fx::membership($b, $user);

    foreach (range(1, 10) as $round) {
        expect(scopeIn($a, $user, 'role.view'))->toBe(DataScope::Tenant)
            ->and(scopeIn($b, $user, 'role.view'))->toBeNull();
    }
})->group('db', 'rbac', 'tenant');
