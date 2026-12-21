<?php

use Illuminate\Support\Str;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-03: composite foreign keys, partial unique indexes (soft delete) and CHECK constraints.
// Rows are seeded through the BYPASSRLS connection so row-level security never explains a result.

const FOREIGN_KEY_VIOLATION = '23503';
const UNIQUE_VIOLATION = '23505';
const CHECK_VIOLATION = '23514';

it('rejects a reference to another tenant on every composite foreign key', function (string $name, Closure $crossTenant, Closure $sameTenant) {
    $a = Fx::tenant();
    $b = Fx::tenant();

    // Control, in a tenant of its own (the codes would otherwise collide): the same reference inside one tenant
    // is accepted, so the failure below is caused by the tenant mismatch and nothing else.
    expect(Fx::sqlState(fn () => $sameTenant(Fx::tenant())))->toBeNull($name.' (same tenant)');

    expect(Fx::sqlState(fn () => $crossTenant($a, $b)))->toBe(FOREIGN_KEY_VIOLATION, $name);
})->with([
    'departments.parent_id' => [
        'departments.parent_id',
        fn (string $a, string $b) => Fx::department($b, 'CHILD', Fx::department($a, 'PARENT')),
        fn (string $a) => Fx::department($a, 'CHILD', Fx::department($a, 'PARENT')),
    ],
    'employees.department_id' => [
        'employees.department_id',
        fn (string $a, string $b) => Fx::employee($b, 'E-1', Fx::department($a)),
        fn (string $a) => Fx::employee($a, 'E-1', Fx::department($a)),
    ],
    'employees.position_id' => [
        'employees.position_id',
        fn (string $a, string $b) => Fx::employee($b, 'E-1', null, Fx::position($a)),
        fn (string $a) => Fx::employee($a, 'E-1', null, Fx::position($a)),
    ],
    'teams.department_id' => [
        'teams.department_id',
        fn (string $a, string $b) => Fx::team($b, Fx::department($a)),
        fn (string $a) => Fx::team($a, Fx::department($a)),
    ],
    'team_members.team_id' => [
        'team_members.team_id',
        fn (string $a, string $b) => Fx::teamMember($b, Fx::team($a, Fx::department($a)), Fx::employee($b)),
        fn (string $a) => Fx::teamMember($a, Fx::team($a, Fx::department($a)), Fx::employee($a)),
    ],
    'team_members.employee_id' => [
        'team_members.employee_id',
        fn (string $a, string $b) => Fx::teamMember($b, Fx::team($b, Fx::department($b)), Fx::employee($a)),
        fn (string $a) => Fx::teamMember($a, Fx::team($a, Fx::department($a)), Fx::employee($a)),
    ],
    'workspace_members.workspace_id' => [
        'workspace_members.workspace_id',
        fn (string $a, string $b) => Fx::workspaceMember($b, Fx::workspace($a), Fx::membership($b, Fx::user())),
        fn (string $a) => Fx::workspaceMember($a, Fx::workspace($a), Fx::membership($a, Fx::user())),
    ],
    'workspace_members.tenant_user_id' => [
        'workspace_members.tenant_user_id',
        fn (string $a, string $b) => Fx::workspaceMember($b, Fx::workspace($b), Fx::membership($a, Fx::user())),
        fn (string $a) => Fx::workspaceMember($a, Fx::workspace($a), Fx::membership($a, Fx::user())),
    ],
    'tenant_users.employee_id' => [
        'tenant_users.employee_id',
        fn (string $a, string $b) => Fx::membership($b, Fx::user(), 'ACTIVE', Fx::employee($a)),
        fn (string $a) => Fx::membership($a, Fx::user(), 'ACTIVE', Fx::employee($a)),
    ],
    'role_permissions.role_id' => [
        'role_permissions.role_id',
        fn (string $a, string $b) => Fx::db()->table('role_permissions')->insert(['tenant_id' => $b, 'role_id' => Fx::role($a), 'permission_id' => Fx::permission()]),
        fn (string $a) => Fx::db()->table('role_permissions')->insert(['tenant_id' => $a, 'role_id' => Fx::role($a), 'permission_id' => Fx::permission()]),
    ],
    'user_roles.role_id' => [
        'user_roles.role_id',
        fn (string $a, string $b) => Fx::db()->table('user_roles')->insert(['tenant_id' => $b, 'user_id' => Fx::user(), 'role_id' => Fx::role($a)]),
        fn (string $a) => Fx::db()->table('user_roles')->insert(['tenant_id' => $a, 'user_id' => Fx::user(), 'role_id' => Fx::role($a)]),
    ],
])->group('db', 'sec');

it('keeps a business key unique among live rows only (soft delete frees the key)', function (string $table, Closure $make) {
    $a = Fx::tenant();
    $b = Fx::tenant();

    $first = $make($a, 'K-1');

    // Two live rows with the same key in one tenant are refused ...
    expect(Fx::sqlState(fn () => $make($a, 'K-1')))->toBe(UNIQUE_VIOLATION);

    // ... the same key in another tenant is fine ...
    expect(Fx::sqlState(fn () => $make($b, 'K-1')))->toBeNull();

    // ... and once the first row is soft-deleted, the key can be used again.
    Fx::db()->table($table)->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => $make($a, 'K-1')))->toBeNull();
})->with([
    'departments.code' => ['departments', fn (string $tenant, string $key) => Fx::department($tenant, $key)],
    'employees.employee_code' => ['employees', fn (string $tenant, string $key) => Fx::employee($tenant, $key)],
    'positions.code' => ['positions', fn (string $tenant, string $key) => Fx::position($tenant, $key)],
])->group('db');

it('keeps a team name unique per department among live teams, ignoring case, and a member listed once', function () {
    $tenant = Fx::tenant();
    $eng = Fx::department($tenant, 'ENG');
    $ops = Fx::department($tenant, 'OPS');

    $first = Fx::team($tenant, $eng, 'Alpha');
    expect(Fx::sqlState(fn () => Fx::team($tenant, $eng, 'ALPHA')))->toBe(UNIQUE_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::team($tenant, $ops, 'Alpha')))->toBeNull();

    // A soft-deleted team frees its name.
    Fx::db()->table('teams')->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::team($tenant, $eng, 'alpha')))->toBeNull();

    $team = Fx::team($tenant, $ops, 'Beta');
    $employee = Fx::employee($tenant, 'E-1', $eng);
    Fx::teamMember($tenant, $team, $employee);
    // Across departments is allowed (the employee is in ENG, the team in OPS), twice in one team is not.
    expect(Fx::sqlState(fn () => Fx::teamMember($tenant, $team, $employee)))->toBe(UNIQUE_VIOLATION);
})->group('db');

it('keeps a workspace code unique among live workspaces, ignoring case, and a member listed once', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();

    $first = Fx::workspace($a, 'Core');
    expect(Fx::sqlState(fn () => Fx::workspace($a, 'CORE')))->toBe(UNIQUE_VIOLATION)
        ->and(Fx::sqlState(fn () => Fx::workspace($b, 'Core')))->toBeNull();

    // A soft-deleted workspace frees its code.
    Fx::db()->table('workspaces')->where('id', $first)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::workspace($a, 'core')))->toBeNull();

    $workspace = Fx::workspace($a, 'Other');
    $member = Fx::membership($a, Fx::user());
    Fx::workspaceMember($a, $workspace, $member);
    expect(Fx::sqlState(fn () => Fx::workspaceMember($a, $workspace, $member, 'OWNER')))->toBe(UNIQUE_VIOLATION);
})->group('db');

it('accepts only the three roles of a workspace member', function () {
    $tenant = Fx::tenant();
    $workspace = Fx::workspace($tenant);

    foreach (['OWNER', 'MEMBER', 'VIEWER'] as $role) {
        expect(Fx::sqlState(fn () => Fx::workspaceMember($tenant, $workspace, Fx::membership($tenant, Fx::user()), $role)))->toBeNull($role);
    }
    foreach (['ADMIN', 'owner', ''] as $role) {
        expect(Fx::sqlState(fn () => Fx::workspaceMember($tenant, $workspace, Fx::membership($tenant, Fx::user()), $role)))->toBe(CHECK_VIOLATION, "role '{$role}'");
    }
})->group('db');

it('removes the members with their workspace and with their tenant membership, and keeps them when only soft-deleted', function () {
    $tenant = Fx::tenant();
    $workspace = Fx::workspace($tenant);
    $kept = Fx::membership($tenant, Fx::user());
    $gone = Fx::membership($tenant, Fx::user());
    Fx::workspaceMember($tenant, $workspace, $kept);
    Fx::workspaceMember($tenant, $workspace, $gone);

    // Soft delete is not a delete: the membership contract (step 1.2) is what skips these rows.
    Fx::db()->table('workspaces')->where('id', $workspace)->update(['deleted_at' => now()]);
    Fx::db()->table('tenant_users')->where('id', $gone)->update(['deleted_at' => now()]);
    expect(Fx::db()->table('workspace_members')->where('workspace_id', $workspace)->count())->toBe(2);

    Fx::db()->table('tenant_users')->where('id', $gone)->delete();
    expect(Fx::db()->table('workspace_members')->where('workspace_id', $workspace)->pluck('tenant_user_id')->all())->toBe([$kept]);

    Fx::db()->table('workspaces')->where('id', $workspace)->delete();
    expect(Fx::db()->table('workspace_members')->count())->toBe(0);
})->group('db');

it('refuses a team without a department', function () {
    expect(Fx::sqlState(fn () => Fx::db()->table('teams')->insert(['id' => (string) Str::uuid(), 'tenant_id' => Fx::tenant(), 'department_id' => null, 'name' => 'x'])))->toBe('23502');
})->group('db');

it('keeps the level of a position between 1 and 99, and lets an employee have none', function () {
    $tenant = Fx::tenant();

    foreach ([0, 100, -1] as $level) {
        expect(Fx::sqlState(fn () => Fx::position($tenant, 'L'.$level, $level)))->toBe(CHECK_VIOLATION, "level {$level}");
    }
    foreach ([1, 99] as $level) {
        expect(Fx::sqlState(fn () => Fx::position($tenant, 'L'.$level, $level)))->toBeNull("level {$level}");
    }

    // position_id is optional: an employee without one is a normal row.
    expect(Fx::sqlState(fn () => Fx::employee($tenant, 'E-none')))->toBeNull()
        ->and(Fx::db()->table('employees')->where('employee_code', 'E-none')->value('position_id'))->toBeNull();
})->group('db');

it('allows a user to be re-invited to a tenant after the membership was soft-deleted', function () {
    $tenant = Fx::tenant();
    $user = Fx::user();

    $membership = Fx::membership($tenant, $user, 'ACTIVE');
    expect(Fx::sqlState(fn () => Fx::membership($tenant, $user, 'INVITED')))->toBe(UNIQUE_VIOLATION);

    Fx::db()->table('tenant_users')->where('id', $membership)->update(['deleted_at' => now()]);
    expect(Fx::sqlState(fn () => Fx::membership($tenant, $user, 'INVITED')))->toBeNull();
})->group('db');

it('rejects values outside the allowed status and scope lists', function (string $name, Closure $insertInvalid, Closure $insertValid) {
    expect(Fx::sqlState($insertValid))->toBeNull($name.' (valid)')
        ->and(Fx::sqlState($insertInvalid))->toBe(CHECK_VIOLATION, $name);
})->with([
    'tenants.status' => [
        'tenants.status',
        fn () => Fx::tenant('DELETED'),
        fn () => Fx::tenant('SUSPENDED'),
    ],
    'users.status' => [
        'users.status',
        fn () => Fx::user('ADMIN'),
        fn () => Fx::user('BLOCKED'),
    ],
    'employees.status' => [
        'employees.status',
        fn () => Fx::db()->table('employees')->insert(['id' => (string) Str::uuid(), 'tenant_id' => Fx::tenant(), 'employee_code' => 'X', 'full_name' => 'x', 'email' => 'x@example.test', 'status' => 'PROBATION']),
        fn () => Fx::db()->table('employees')->insert(['id' => (string) Str::uuid(), 'tenant_id' => Fx::tenant(), 'employee_code' => 'X', 'full_name' => 'x', 'email' => 'x@example.test', 'status' => 'TERMINATED']),
    ],
    'tenant_users.status' => [
        'tenant_users.status',
        fn () => Fx::membership(Fx::tenant(), Fx::user(), 'ENABLED'),
        fn () => Fx::membership(Fx::tenant(), Fx::user(), 'SUSPENDED'),
    ],
    'role_permissions.data_scope' => [
        'role_permissions.data_scope',
        function () {
            $t = Fx::tenant();
            Fx::db()->table('role_permissions')->insert(['tenant_id' => $t, 'role_id' => Fx::role($t), 'permission_id' => Fx::permission(), 'data_scope' => 'GALAXY']);
        },
        function () {
            $t = Fx::tenant();
            Fx::db()->table('role_permissions')->insert(['tenant_id' => $t, 'role_id' => Fx::role($t), 'permission_id' => Fx::permission(), 'data_scope' => 'PARTICIPANT']);
        },
    ],
])->group('db');

it('removes a tenant together with everything it owns', function () {
    $tenant = Fx::tenant();
    $department = Fx::department($tenant);
    $employee = Fx::employee($tenant, 'E-1', $department, Fx::position($tenant));
    Fx::teamMember($tenant, Fx::team($tenant, $department), $employee);
    Fx::role($tenant);

    Fx::db()->table('tenants')->where('id', $tenant)->delete();

    foreach (['departments', 'positions', 'employees', 'teams', 'team_members', 'roles'] as $table) {
        expect(Fx::db()->table($table)->where('tenant_id', $tenant)->count())->toBe(0, $table);
    }
})->group('db');
