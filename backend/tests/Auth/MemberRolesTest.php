<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\PermissionChecker;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-10 (step 10.5): giving roles to members and taking them away, over real HTTP, against escalation.

function assignWorkspace(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());

    return $tenant;
}

function assignRoleId(string $tenant, string $code): string
{
    return (string) Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', $code)->value('id');
}

/**
 * @param  array<string, string>  $grants  permission code => scope
 */
function assignCustomRole(string $tenant, string $code, array $grants): string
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

/**
 * A member (any status) holding the given roles, and their phone's token (empty when they cannot sign in).
 *
 * @param  list<string>  $roles
 * @return array{0: string, 1: string}
 */
function assignMember(string $tenant, array $roles = [], bool $owner = false, string $status = 'ACTIVE'): array
{
    $user = User::factory()->state(['password_hash' => 'password'])->create();
    $membership = Fx::membership($tenant, $user->id, $status);
    Fx::db()->table('tenant_users')->where('id', $membership)->update(['is_owner' => $owner]);
    foreach ($roles as $code) {
        Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role_id' => assignRoleId($tenant, $code)]);
    }
    $token = (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');

    return [$user->id, $token];
}

/**
 * @param  list<string>  $roleIds
 * @return TestResponse<Response>
 */
function putRoles(string $token, string $tenant, string $userId, array $roleIds): TestResponse
{
    return Http::send('PUT', "/api/v1/members/{$userId}/roles", ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], ['roles' => $roleIds]);
}

/** @return list<string> codes of the roles a user holds in a tenant */
function heldCodes(string $tenant, string $userId): array
{
    return array_values(array_map('strval', Fx::db()->table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
        ->where('ur.tenant_id', $tenant)->where('ur.user_id', $userId)->orderBy('r.code')->pluck('r.code')->all()));
}

/** A manager who may assign roles and holds employee.view for a department, plus a role that matches it. */
function assignManager(string $tenant): string
{
    assignCustomRole($tenant, 'manager', ['role.view' => 'TENANT', 'role.assign' => 'TENANT', 'employee.view' => 'DEPARTMENT']);

    return assignMember($tenant, ['manager'])[1];
}

it('shows the roles of a member, active or invited', function (string $status) {
    $tenant = assignWorkspace();
    [, $admin] = assignMember($tenant, ['admin']);
    [$someone] = assignMember($tenant, ['member', 'admin'], status: $status);

    Http::send('GET', "/api/v1/members/{$someone}/roles", ['Authorization' => 'Bearer '.$admin, 'X-Tenant-ID' => $tenant])
        ->assertOk()
        ->assertJsonPath('data.*.code', ['admin', 'member']);
})->with(['ACTIVE', 'INVITED'])->group('auth', 'rbac');

it('does not find anyone who is not an active or invited member of this workspace', function () {
    $a = assignWorkspace();
    $b = assignWorkspace();
    [, $admin] = assignMember($a, ['admin']);
    [$suspended] = assignMember($a, ['member'], status: 'SUSPENDED');
    $removed = User::factory()->create()->id;
    Fx::membership($a, $removed, 'ACTIVE', null, true);
    [$elsewhere] = assignMember($b, ['member']);
    $stranger = User::factory()->create()->id;
    $headers = ['Authorization' => 'Bearer '.$admin, 'X-Tenant-ID' => $a];

    foreach ([$suspended, $removed, $elsewhere, $stranger, '0198a1c2-0000-7000-8000-0000000000ff'] as $user) {
        Http::send('GET', "/api/v1/members/{$user}/roles", $headers)->assertNotFound()->assertJsonPath('error.code', 'not_found');
        putRoles($admin, $a, $user, [assignRoleId($a, 'member')])->assertNotFound();
    }
    Http::send('GET', '/api/v1/members/not-a-uuid/roles', $headers)->assertNotFound();

    expect(heldCodes($a, $suspended))->toBe(['member'])
        ->and(heldCodes($a, $removed))->toBe([])
        ->and(heldCodes($b, $elsewhere))->toBe(['member']);
})->group('auth', 'rbac', 'tenant', 'sec');

it('replaces the roles of a member, who gets the permissions on their next check', function () {
    $tenant = assignWorkspace();
    [, $owner] = assignMember($tenant, owner: true);
    [$someone] = assignMember($tenant, ['member']);
    $hr = assignCustomRole($tenant, 'hr', ['employee.view' => 'DEPARTMENT']);
    $scope = fn () => TenantRun::as($tenant, fn () => app(PermissionChecker::class)->scope($someone, 'employee.view'));
    expect($scope())->toBe(DataScope::Own);

    putRoles($owner, $tenant, $someone, [$hr, assignRoleId($tenant, 'admin')])->assertOk()->assertJsonPath('data.*.code', ['admin', 'hr']);
    expect(heldCodes($tenant, $someone))->toBe(['admin', 'hr'])
        ->and($scope())->toBe(DataScope::Tenant);

    putRoles($owner, $tenant, $someone, [$hr])->assertOk();
    expect($scope())->toBe(DataScope::Department);

    putRoles($owner, $tenant, $someone, [])->assertOk()->assertJsonPath('data', []);
    expect(heldCodes($tenant, $someone))->toBe([])
        ->and($scope())->toBeNull();
})->group('auth', 'rbac');

it('lets nobody change their own roles, not even the owner', function () {
    $tenant = assignWorkspace();
    [$ownerId, $owner] = assignMember($tenant, owner: true);
    [$adminId, $admin] = assignMember($tenant, ['admin']);

    putRoles($owner, $tenant, $ownerId, [assignRoleId($tenant, 'member')])->assertForbidden()->assertJsonPath('error.code', 'own_roles');
    putRoles($admin, $tenant, $adminId, [])->assertForbidden()->assertJsonPath('error.code', 'own_roles');

    expect(heldCodes($tenant, $ownerId))->toBe([])
        ->and(heldCodes($tenant, $adminId))->toBe(['admin']);
})->group('auth', 'rbac', 'sec');

it('lets only the owner give or take the admin role', function () {
    $tenant = assignWorkspace();
    [, $owner] = assignMember($tenant, owner: true);
    [, $admin] = assignMember($tenant, ['admin']);
    [$plain] = assignMember($tenant, ['member']);
    [$otherAdmin] = assignMember($tenant, ['admin']);
    $adminRole = assignRoleId($tenant, 'admin');
    $memberRole = assignRoleId($tenant, 'member');

    putRoles($admin, $tenant, $plain, [$memberRole, $adminRole])->assertForbidden()->assertJsonPath('error.code', 'role_owner_only');
    putRoles($admin, $tenant, $otherAdmin, [])->assertForbidden()->assertJsonPath('error.code', 'role_owner_only');
    expect(heldCodes($tenant, $plain))->toBe(['member'])
        ->and(heldCodes($tenant, $otherAdmin))->toBe(['admin']);

    putRoles($owner, $tenant, $plain, [$memberRole, $adminRole])->assertOk();
    putRoles($owner, $tenant, $otherAdmin, [])->assertOk();
    expect(heldCodes($tenant, $plain))->toBe(['admin', 'member'])
        ->and(heldCodes($tenant, $otherAdmin))->toBe([]);

    // An admin may still hand out roles below admin.
    putRoles($admin, $tenant, $otherAdmin, [$memberRole])->assertOk();
})->group('auth', 'rbac', 'sec');

it('never gives the owner role', function () {
    $tenant = assignWorkspace();
    [, $owner] = assignMember($tenant, owner: true);
    [$someone] = assignMember($tenant, ['member']);

    putRoles($owner, $tenant, $someone, [assignRoleId($tenant, 'owner')])
        ->assertUnprocessable()->assertJsonPath('error.code', 'owner_role_not_assignable');

    expect(heldCodes($tenant, $someone))->toBe(['member']);
})->group('auth', 'rbac', 'sec');

it('lets nobody give a role reaching further than their own, nor take one away', function () {
    $tenant = assignWorkspace();
    $manager = assignManager($tenant);
    $team = assignCustomRole($tenant, 'team', ['employee.view' => 'DEPARTMENT']);
    $mine = assignCustomRole($tenant, 'mine', ['employee.view' => 'OWN']);
    $everyone = assignCustomRole($tenant, 'everyone', ['employee.view' => 'TENANT']);
    $payroll = assignCustomRole($tenant, 'payroll', ['employee.salary.view' => 'TENANT']);
    [$someone] = assignMember($tenant);
    [$accountant] = assignMember($tenant, ['payroll']);

    putRoles($manager, $tenant, $someone, [$everyone])->assertForbidden()
        ->assertJsonPath('error.code', 'role_exceeds_your_permissions')->assertJsonPath('error.details.permissions', ['employee.view']);
    putRoles($manager, $tenant, $someone, [$payroll])->assertForbidden();
    putRoles($manager, $tenant, $accountant, [])->assertForbidden()->assertJsonPath('error.details.permissions', ['employee.salary.view']);
    putRoles($manager, $tenant, $someone, [$team, $everyone])->assertForbidden();
    expect(heldCodes($tenant, $someone))->toBe([], 'all or nothing')
        ->and(heldCodes($tenant, $accountant))->toBe(['payroll']);

    putRoles($manager, $tenant, $someone, [$team, $mine])->assertOk();
    putRoles($manager, $tenant, $someone, [assignRoleId($tenant, 'manager')])->assertOk();
    expect(heldCodes($tenant, $someone))->toBe(['manager']);
})->group('auth', 'rbac', 'sec');

it('only checks the roles that change: a stronger role kept as it is stays', function () {
    $tenant = assignWorkspace();
    $manager = assignManager($tenant);
    $payroll = assignCustomRole($tenant, 'payroll', ['employee.salary.view' => 'TENANT']);
    $team = assignCustomRole($tenant, 'team', ['employee.view' => 'OWN']);
    [$accountant] = assignMember($tenant, ['payroll']);

    putRoles($manager, $tenant, $accountant, [$payroll, $team])->assertOk();

    expect(heldCodes($tenant, $accountant))->toBe(['payroll', 'team']);
})->group('auth', 'rbac');

it('prepares an invited member, who holds nothing until they join', function () {
    $tenant = assignWorkspace();
    [, $owner] = assignMember($tenant, owner: true);
    [$invited] = assignMember($tenant, status: 'INVITED');
    $check = fn () => TenantRun::as($tenant, fn () => app(PermissionChecker::class)->scope($invited, 'role.view'));

    putRoles($owner, $tenant, $invited, [assignRoleId($tenant, 'admin')])->assertOk();
    expect(heldCodes($tenant, $invited))->toBe(['admin'])
        ->and($check())->toBeNull();

    Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $invited)->update(['status' => 'ACTIVE']);
    expect($check())->toBe(DataScope::Tenant);
})->group('auth', 'rbac');

it('refuses a malformed list of roles, changing nothing', function (string $case) {
    $a = assignWorkspace();
    $b = assignWorkspace();
    [, $owner] = assignMember($a, owner: true);
    [$someone] = assignMember($a, ['member']);
    $member = assignRoleId($a, 'member');
    $body = match ($case) {
        'missing' => [],
        'not a list' => ['roles' => $member],
        'not a uuid' => ['roles' => ['admin']],
        'twice' => ['roles' => [$member, $member]],
        'unknown id' => ['roles' => ['0198a1c2-0000-7000-8000-0000000000ff']],
        'role of another workspace' => ['roles' => [assignRoleId($b, 'admin')]],
        'too many' => ['roles' => array_map(fn (int $i) => Fx::role($a, "r{$i}"), range(1, 21))],
        default => throw new LogicException($case),
    };

    Http::send('PUT', "/api/v1/members/{$someone}/roles", ['Authorization' => 'Bearer '.$owner, 'X-Tenant-ID' => $a], $body)
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

    expect(heldCodes($a, $someone))->toBe(['member']);
})->with(['missing', 'not a list', 'not a uuid', 'twice', 'unknown id', 'role of another workspace', 'too many'])->group('auth', 'rbac', 'tenant');

it('keeps member roles for people with role.view and role.assign, never for integration tokens', function () {
    $tenant = assignWorkspace();
    [, $owner] = assignMember($tenant, owner: true);
    assignCustomRole($tenant, 'viewer', ['role.view' => 'TENANT']);
    [, $viewer] = assignMember($tenant, ['viewer']);
    [, $plain] = assignMember($tenant, ['member']);
    [$someone] = assignMember($tenant, ['member']);
    $secret = (string) Http::send('POST', '/api/v1/integration-tokens', ['Authorization' => 'Bearer '.$owner, 'X-Tenant-ID' => $tenant], ['name' => 'ERP', 'abilities' => ['*']])->json('data.token');
    $uri = "/api/v1/members/{$someone}/roles";

    Http::send('GET', $uri, ['Authorization' => 'Bearer '.$viewer, 'X-Tenant-ID' => $tenant])->assertOk();
    putRoles($viewer, $tenant, $someone, [])->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    Http::send('GET', $uri, ['Authorization' => 'Bearer '.$plain, 'X-Tenant-ID' => $tenant])->assertForbidden();
    Http::send('GET', $uri, ['Authorization' => 'Bearer '.$secret])->assertForbidden();
    Http::send('PUT', $uri, ['Authorization' => 'Bearer '.$secret], ['roles' => []])->assertForbidden();
    Http::send('GET', $uri, ['X-Tenant-ID' => $tenant])->assertUnauthorized();

    expect(heldCodes($tenant, $someone))->toBe(['member']);
})->group('auth', 'rbac', 'sec');
