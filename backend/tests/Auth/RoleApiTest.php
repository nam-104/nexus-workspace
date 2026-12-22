<?php

use App\Modules\Authorization\Application\Catalog\SyncPermissions;
use App\Modules\Authorization\Application\Roles\ManageRoles;
use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Domain\PermissionDefinition;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\PermissionChecker;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-10 (step 10.4b): the role API, over real HTTP, with the rules against escalation and sabotage.

const ROLES = '/api/v1/roles';

/** A workspace with its built-in roles. */
function roleWorkspace(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());

    return $tenant;
}

function roleIdByCode(string $tenant, string $code): string
{
    return (string) Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', $code)->value('id');
}

/**
 * A role written past the API, with grants (code => scope), as set-up.
 *
 * @param  array<string, string>  $grants
 */
function seededRole(string $tenant, string $code, array $grants = []): string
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
 * A member holding the given roles (codes), and their phone's Bearer token.
 *
 * @param  list<string>  $roles
 * @return array{0: string, 1: string} user id, token
 */
function roleActor(string $tenant, array $roles = [], bool $owner = false): array
{
    $user = User::factory()->state(['password_hash' => 'password'])->create();
    $membership = Fx::membership($tenant, $user->id);
    Fx::db()->table('tenant_users')->where('id', $membership)->update(['is_owner' => $owner]);
    foreach ($roles as $code) {
        Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role_id' => roleIdByCode($tenant, $code)]);
    }
    $token = (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');

    return [$user->id, $token];
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function roleCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * A manager: may run the role API, holds employee.view for one department only.
 *
 * @return array{0: string, 1: string}
 */
function managerOf(string $tenant): array
{
    seededRole($tenant, 'manager', [
        'role.view' => 'TENANT', 'role.create' => 'TENANT', 'role.update' => 'TENANT', 'role.delete' => 'TENANT',
        'employee.view' => 'DEPARTMENT',
    ]);

    return roleActor($tenant, ['manager']);
}

/** @return array<string, string> code => scope stored for a role */
function storedGrants(string $roleId): array
{
    return Fx::db()->table('role_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->where('rp.role_id', $roleId)->orderBy('p.action')->pluck('rp.data_scope', 'p.action')
        ->map(fn (mixed $s) => (string) $s)->all();
}

// --- List and show ---------------------------------------------------------------------------------------------

it('lists the roles of the workspace with their permissions, the owner role showing everything', function () {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);

    $response = roleCall($admin, $tenant, 'GET', ROLES)->assertOk();

    expect($response->json('data.*.code'))->toBe(['admin', 'member', 'owner'])
        ->and($response->json('meta'))->toBe(['current_page' => 1, 'per_page' => 20, 'total' => 3])
        ->and($response->json('data.2.editable'))->toBeFalse()
        ->and($response->json('data.2.permissions'))->toHaveCount(count(PermissionCatalog::all()))
        ->and(array_values(array_unique(array_column((array) $response->json('data.2.permissions'), 'data_scope'))))->toBe(['TENANT'])
        ->and($response->json('data.1.permissions'))->toContain(['code' => 'employee.view', 'data_scope' => 'OWN'])
        ->and($response->json('data.1.editable'))->toBeTrue()
        ->and($response->json('data.0.is_system'))->toBeTrue();
})->group('auth', 'rbac');

it('lists only this workspace, sorts and pages as the list convention says', function () {
    $a = roleWorkspace();
    $b = roleWorkspace();
    seededRole($b, 'theirs');
    seededRole($a, 'zeta');
    seededRole($a, 'alpha');
    [, $admin] = roleActor($a, ['admin']);

    // By name: Admin, Member, Owner, then "Role alpha", "Role zeta" (the set-up names).
    expect(roleCall($admin, $a, 'GET', ROLES)->json('data.*.code'))->toBe(['admin', 'member', 'owner', 'alpha', 'zeta'])
        ->and(roleCall($admin, $a, 'GET', ROLES.'?sort=-name&per_page=2&page=2')->json('data.*.code'))->toBe(['owner', 'member'])
        ->and(roleCall($admin, $a, 'GET', ROLES.'?sort=-name&per_page=2&page=2')->json('meta'))->toBe(['current_page' => 2, 'per_page' => 2, 'total' => 5]);
    roleCall($admin, $a, 'GET', ROLES.'?sort=code')->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    roleCall($admin, $a, 'GET', ROLES.'?filter[system]=true')->assertUnprocessable();
})->group('auth', 'rbac', 'tenant');

it('lists in a fixed number of queries, however many roles there are', function () {
    // Sanctum writes the token's last use when the second has changed since the last write: with a moving clock a
    // request that crosses a second boundary has one statement more than the one before it. The clock stands still here.
    Carbon::setTestNow(Carbon::now());
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);
    $log = [];
    DB::listen(function (QueryExecuted $query) use (&$log) {
        $log[] = $query->sql;
    });
    $queries = function () use ($admin, $tenant, &$log): array {
        $before = count($log);
        roleCall($admin, $tenant, 'GET', ROLES)->assertOk();

        return array_slice($log, $before);
    };

    roleCall($admin, $tenant, 'GET', ROLES)->assertOk(); // warms the token's last use and the permission cache
    $few = $queries();
    foreach (range(1, 10) as $i) {
        seededRole($tenant, "r{$i}", ['role.view' => 'TENANT', 'employee.view' => 'OWN']);
    }
    $many = $queries();

    // The same statements; only the number of ids in the eager load of the permissions grows. The statements are in
    // the message so that a run that counts differently (the mutation job once did) shows which one is extra.
    $statements = 'few:
'.implode('
', $few).'
many:
'.implode('
', $many);
    expect(count($many))->toBe(count($few), $statements)
        ->and(count($few))->toBe(10, $statements);
})->group('auth', 'rbac');

it('shows one role of the workspace, and nothing of another', function () {
    $a = roleWorkspace();
    $b = roleWorkspace();
    [, $admin] = roleActor($a, ['admin']);
    $hr = seededRole($a, 'hr', ['employee.view' => 'DEPARTMENT']);

    roleCall($admin, $a, 'GET', ROLES."/{$hr}")->assertOk()
        ->assertJsonPath('data.code', 'hr')
        ->assertJsonPath('data.permissions', [['code' => 'employee.view', 'data_scope' => 'DEPARTMENT']]);
    roleCall($admin, $a, 'GET', ROLES.'/'.roleIdByCode($b, 'member'))->assertNotFound();
    roleCall($admin, $a, 'GET', ROLES.'/0198a1c2-0000-7000-8000-0000000000ff')->assertNotFound();
    roleCall($admin, $a, 'GET', ROLES.'/not-a-uuid')->assertNotFound();
})->group('auth', 'rbac', 'tenant', 'sec');

it('keeps the role API for people with the role permissions', function () {
    $tenant = roleWorkspace();
    [, $member] = roleActor($tenant, ['member']);
    $hr = seededRole($tenant, 'hr');

    roleCall($member, $tenant, 'GET', ROLES)->assertForbidden();
    roleCall($member, $tenant, 'GET', ROLES."/{$hr}")->assertForbidden();
    roleCall($member, $tenant, 'POST', ROLES, ['name' => 'X', 'code' => 'x_role'])->assertForbidden();
    roleCall($member, $tenant, 'PATCH', ROLES."/{$hr}", ['name' => 'X'])->assertForbidden();
    roleCall($member, $tenant, 'PUT', ROLES."/{$hr}/permissions", ['permissions' => []])->assertForbidden();
    roleCall($member, $tenant, 'DELETE', ROLES."/{$hr}")->assertForbidden();
    Http::send('GET', ROLES, ['X-Tenant-ID' => $tenant])->assertUnauthorized();
    Http::send('GET', ROLES, ['Authorization' => 'Bearer '.$member])->assertStatus(400);

    expect(Fx::db()->table('roles')->where('tenant_id', $tenant)->count())->toBe(4);
})->group('auth', 'rbac', 'sec');

// --- Create ----------------------------------------------------------------------------------------------------

it('creates a custom role without permissions', function () {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);

    $response = roleCall($admin, $tenant, 'POST', ROLES, ['name' => 'HR manager', 'code' => 'hr_manager'])->assertCreated();

    expect($response->json('data'))->toMatchArray(['name' => 'HR manager', 'code' => 'hr_manager', 'is_system' => false, 'editable' => true, 'permissions' => []])
        ->and(Fx::db()->table('roles')->where('code', 'hr_manager')->value('tenant_id'))->toBe($tenant);
})->group('auth', 'rbac');

it('refuses a role code that is taken, reserved or malformed', function (string $code, int $status) {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);
    seededRole($tenant, 'hr');

    roleCall($admin, $tenant, 'POST', ROLES, ['name' => 'Role', 'code' => $code])->assertStatus($status);

    expect(Fx::db()->table('roles')->where('tenant_id', $tenant)->count())->toBe(4);
})->with([
    'taken' => ['hr', 409],
    'owner' => ['owner', 422],
    'admin' => ['admin', 422],
    'member' => ['member', 422],
    'upper case' => ['HR', 422],
    'starts with a digit' => ['1hr', 422],
    'one character' => ['h', 422],
    'too long' => [str_repeat('a', 51), 422],
    'dash' => ['hr-team', 422],
    'space' => ['hr team', 422],
])->group('auth', 'rbac');

it('takes the same code in two workspaces, and refuses a bad name', function () {
    $a = roleWorkspace();
    $b = roleWorkspace();
    seededRole($b, 'hr');
    [, $admin] = roleActor($a, ['admin']);

    roleCall($admin, $a, 'POST', ROLES, ['name' => 'HR', 'code' => 'hr'])->assertCreated();
    roleCall($admin, $a, 'POST', ROLES, ['name' => "Bad\x07name", 'code' => 'other'])->assertUnprocessable();
    roleCall($admin, $a, 'POST', ROLES, ['name' => str_repeat('n', 101), 'code' => 'other'])->assertUnprocessable();
    roleCall($admin, $a, 'POST', ROLES, ['code' => 'other'])->assertUnprocessable();
})->group('auth', 'rbac', 'tenant');

it('stops at 100 roles per workspace', function () {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);
    foreach (range(1, ManageRoles::MAX_ROLES - 3) as $i) {
        Fx::role($tenant, "r{$i}");
    }

    roleCall($admin, $tenant, 'POST', ROLES, ['name' => 'One more', 'code' => 'one_more'])
        ->assertStatus(409)->assertJsonPath('error.code', 'role_limit_reached');
    expect(Fx::db()->table('roles')->where('tenant_id', $tenant)->count())->toBe(ManageRoles::MAX_ROLES);
})->group('auth', 'rbac');

// --- Rename ----------------------------------------------------------------------------------------------------

it('renames a role but never changes its code', function () {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);
    $hr = seededRole($tenant, 'hr');

    roleCall($admin, $tenant, 'PATCH', ROLES."/{$hr}", ['name' => 'People team'])->assertOk()->assertJsonPath('data.name', 'People team');
    roleCall($admin, $tenant, 'PATCH', ROLES."/{$hr}", ['name' => 'X', 'code' => 'people'])->assertUnprocessable();
    roleCall($admin, $tenant, 'PATCH', ROLES."/{$hr}", ['name' => 'X', 'is_system' => true])->assertUnprocessable();

    expect(Fx::db()->table('roles')->where('id', $hr)->first(['name', 'code', 'is_system']))
        ->toEqual((object) ['name' => 'People team', 'code' => 'hr', 'is_system' => false]);
})->group('auth', 'rbac');

it('applies the change rules to every kind of change', function (string $change) {
    $tenant = roleWorkspace();
    [, $owner] = roleActor($tenant, owner: true);
    [, $admin] = roleActor($tenant, ['admin']);
    $send = fn (string $token, string $role) => match ($change) {
        'rename' => roleCall($token, $tenant, 'PATCH', ROLES."/{$role}", ['name' => 'Renamed']),
        'permissions' => roleCall($token, $tenant, 'PUT', ROLES."/{$role}/permissions", ['permissions' => [['code' => 'workspace.view']]]),
        default => throw new LogicException($change),
    };

    $send($owner, roleIdByCode($tenant, 'owner'))->assertStatus(409)->assertJsonPath('error.code', 'system_role_protected');
    $send($admin, roleIdByCode($tenant, 'admin'))->assertStatus(403)->assertJsonPath('error.code', 'role_owner_only');
    $send($admin, roleIdByCode($tenant, 'member'))->assertOk();
    $send($owner, roleIdByCode($tenant, 'admin'))->assertOk();
})->with(['rename', 'permissions'])->group('auth', 'rbac', 'sec');

it('does not let anyone but the owner change a role they hold', function () {
    $tenant = roleWorkspace();
    seededRole($tenant, 'hr', ['role.update' => 'TENANT', 'role.view' => 'TENANT']);
    [, $hrPerson] = roleActor($tenant, ['hr']);
    [$ownerId, $owner] = roleActor($tenant, owner: true);
    Fx::db()->table('user_roles')->insert(['tenant_id' => $tenant, 'user_id' => $ownerId, 'role_id' => roleIdByCode($tenant, 'hr')]);

    roleCall($hrPerson, $tenant, 'PATCH', ROLES.'/'.roleIdByCode($tenant, 'hr'), ['name' => 'Mine'])
        ->assertForbidden()->assertJsonPath('error.code', 'role_held_by_you');
    roleCall($owner, $tenant, 'PATCH', ROLES.'/'.roleIdByCode($tenant, 'hr'), ['name' => 'Mine'])->assertOk();
})->group('auth', 'rbac', 'sec');

it('does not let anyone touch a role that reaches further than they do', function () {
    $tenant = roleWorkspace();
    [, $manager] = managerOf($tenant);
    $payroll = seededRole($tenant, 'payroll', ['employee.salary.view' => 'TENANT']);
    $wide = seededRole($tenant, 'wide', ['employee.view' => 'TENANT']);
    $narrow = seededRole($tenant, 'narrow', ['employee.view' => 'OWN']);

    roleCall($manager, $tenant, 'PATCH', ROLES."/{$payroll}", ['name' => 'Gone'])
        ->assertForbidden()->assertJsonPath('error.code', 'role_exceeds_your_permissions')
        ->assertJsonPath('error.details.permissions', ['employee.salary.view']);
    roleCall($manager, $tenant, 'PUT', ROLES."/{$payroll}/permissions", ['permissions' => []])->assertForbidden();
    roleCall($manager, $tenant, 'DELETE', ROLES."/{$payroll}")->assertForbidden();
    roleCall($manager, $tenant, 'PATCH', ROLES."/{$wide}", ['name' => 'Gone'])->assertForbidden();
    roleCall($manager, $tenant, 'PATCH', ROLES."/{$narrow}", ['name' => 'Fine'])->assertOk();

    expect(storedGrants($payroll))->toBe(['employee.salary.view' => 'TENANT'])
        ->and(Fx::db()->table('roles')->where('id', $payroll)->value('name'))->toBe('Role payroll');
})->group('auth', 'rbac', 'sec');

// --- Replace permissions ---------------------------------------------------------------------------------------

it('replaces the permissions of a role, and the holders get them on their next check', function () {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);
    $hr = seededRole($tenant, 'hr', ['audit.view' => 'TENANT']);
    [$holder] = roleActor($tenant, ['hr']);
    $check = fn (string $code) => TenantRun::as($tenant, fn () => app(PermissionChecker::class)->scope($holder, $code));
    expect($check('audit.view'))->toBe(DataScope::Tenant);

    roleCall($admin, $tenant, 'PUT', ROLES."/{$hr}/permissions", ['permissions' => [
        ['code' => 'employee.view', 'data_scope' => 'DEPARTMENT'],
        ['code' => 'role.view'],
    ]])->assertOk()->assertJsonPath('data.permissions', [
        ['code' => 'employee.view', 'data_scope' => 'DEPARTMENT'],
        ['code' => 'role.view', 'data_scope' => 'TENANT'],
    ]);

    expect(storedGrants($hr))->toBe(['employee.view' => 'DEPARTMENT', 'role.view' => 'TENANT'])
        ->and(Fx::db()->table('role_permissions')->where('role_id', $hr)->distinct()->pluck('tenant_id')->all())->toBe([$tenant])
        ->and($check('audit.view'))->toBeNull()
        ->and($check('employee.view'))->toBe(DataScope::Department);

    roleCall($admin, $tenant, 'PUT', ROLES."/{$hr}/permissions", ['permissions' => []])->assertOk()->assertJsonPath('data.permissions', []);
    expect(storedGrants($hr))->toBe([]);
})->group('auth', 'rbac');

it('offers the TEAM scope for employees only, and says which scopes a permission offers when asked for another', function () {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);
    $hr = seededRole($tenant, 'hr', ['role.view' => 'TENANT']);

    roleCall($admin, $tenant, 'PUT', ROLES."/{$hr}/permissions", ['permissions' => [['code' => 'employee.view', 'data_scope' => 'TEAM']]])
        ->assertOk()->assertJsonPath('data.permissions', [['code' => 'employee.view', 'data_scope' => 'TEAM']]);
    expect(storedGrants($hr))->toBe(['employee.view' => 'TEAM']);

    roleCall($admin, $tenant, 'PUT', ROLES."/{$hr}/permissions", ['permissions' => [['code' => 'department.view', 'data_scope' => 'TEAM']]])
        ->assertUnprocessable()
        ->assertJsonPath('error.details.fields', ['permissions.0.data_scope' => ['This permission is not offered at that scope: use OWN, DEPARTMENT or TENANT.']]);
    roleCall($admin, $tenant, 'PUT', ROLES."/{$hr}/permissions", ['permissions' => [['code' => 'department.view']]])
        ->assertUnprocessable()
        ->assertJsonPath('error.details.fields', ['permissions.0.data_scope' => ['This permission needs a data_scope (OWN, DEPARTMENT or TENANT).']]);
    roleCall($admin, $tenant, 'PUT', ROLES."/{$hr}/permissions", ['permissions' => [['code' => 'employee.view']]])
        ->assertUnprocessable()
        ->assertJsonPath('error.details.fields', ['permissions.0.data_scope' => ['This permission needs a data_scope (OWN, TEAM, DEPARTMENT or TENANT).']]);

    // Rejected, so nothing changed.
    expect(storedGrants($hr))->toBe(['employee.view' => 'TEAM']);
})->group('auth', 'rbac');

it('refuses a malformed list of permissions, changing nothing', function (mixed $permissions) {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);
    $hr = seededRole($tenant, 'hr', ['role.view' => 'TENANT']);

    roleCall($admin, $tenant, 'PUT', ROLES."/{$hr}/permissions", $permissions === 'missing' ? [] : ['permissions' => $permissions])
        ->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

    expect(storedGrants($hr))->toBe(['role.view' => 'TENANT']);
})->with([
    'missing' => ['missing'],
    'not a list' => ['role.view'],
    'unknown code' => [[['code' => 'role.everything']]],
    'wildcard' => [[['code' => '*']]],
    'twice' => [[['code' => 'role.view'], ['code' => 'role.view']]],
    'data permission without scope' => [[['code' => 'employee.view']]],
    'on/off permission with a scope' => [[['code' => 'role.view', 'data_scope' => 'TENANT']]],
    'scope not offered' => [[['code' => 'department.view', 'data_scope' => 'TEAM']]],
    'scope the permission does not offer' => [[['code' => 'employee.view', 'data_scope' => 'PARTICIPANT']]],
    'unknown scope' => [[['code' => 'employee.view', 'data_scope' => 'GALAXY']]],
    'extra key' => [[['code' => 'role.view', 'tenant_id' => '0198a1c2-0000-7000-8000-0000000000ff']]],
    'item not an object' => [['role.view']],
])->group('auth', 'rbac');

it('lets nobody grant what they do not hold, nor at a wider scope', function () {
    $tenant = roleWorkspace();
    [, $manager] = managerOf($tenant);
    $team = seededRole($tenant, 'team');

    roleCall($manager, $tenant, 'PUT', ROLES."/{$team}/permissions", ['permissions' => [['code' => 'employee.view', 'data_scope' => 'TENANT']]])
        ->assertForbidden()->assertJsonPath('error.details.permissions', ['employee.view']);
    roleCall($manager, $tenant, 'PUT', ROLES."/{$team}/permissions", ['permissions' => [['code' => 'employee.salary.view', 'data_scope' => 'OWN']]])
        ->assertForbidden();
    roleCall($manager, $tenant, 'PUT', ROLES."/{$team}/permissions", ['permissions' => [['code' => 'integration_token.manage']]])
        ->assertForbidden();
    expect(storedGrants($team))->toBe([]);

    roleCall($manager, $tenant, 'PUT', ROLES."/{$team}/permissions", ['permissions' => [['code' => 'employee.view', 'data_scope' => 'DEPARTMENT'], ['code' => 'role.view']]])->assertOk();
    roleCall($manager, $tenant, 'PUT', ROLES."/{$team}/permissions", ['permissions' => [['code' => 'employee.view', 'data_scope' => 'OWN']]])->assertOk();
    expect(storedGrants($team))->toBe(['employee.view' => 'OWN']);
})->group('auth', 'rbac', 'sec');

it('keeps the grants of deprecated permissions when the list is replaced', function () {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);
    $hr = seededRole($tenant, 'hr', ['audit.view' => 'TENANT', 'role.view' => 'TENANT']);
    $without = array_values(array_filter(PermissionCatalog::all(), fn (PermissionDefinition $d) => $d->code !== 'audit.view'));
    app(SyncPermissions::class)($without);

    roleCall($admin, $tenant, 'GET', ROLES."/{$hr}")->assertJsonPath('data.permissions', [['code' => 'role.view', 'data_scope' => 'TENANT']]);
    roleCall($admin, $tenant, 'PUT', ROLES."/{$hr}/permissions", ['permissions' => [['code' => 'member.view']]])->assertOk();

    expect(storedGrants($hr))->toBe(['audit.view' => 'TENANT', 'member.view' => 'TENANT']);
})->group('auth', 'rbac');

// --- Delete ----------------------------------------------------------------------------------------------------

it('deletes an unused custom role, but no built-in role and no role in use', function () {
    $tenant = roleWorkspace();
    [, $admin] = roleActor($tenant, ['admin']);
    [, $owner] = roleActor($tenant, owner: true);
    $unused = seededRole($tenant, 'unused', ['role.view' => 'TENANT']);
    $used = seededRole($tenant, 'used');
    roleActor($tenant, ['used']);

    roleCall($admin, $tenant, 'DELETE', ROLES."/{$unused}")->assertNoContent();
    roleCall($admin, $tenant, 'DELETE', ROLES."/{$used}")->assertStatus(409)->assertJsonPath('error.code', 'role_in_use');
    foreach (['owner', 'admin', 'member'] as $code) {
        roleCall($owner, $tenant, 'DELETE', ROLES.'/'.roleIdByCode($tenant, $code))->assertStatus(409)->assertJsonPath('error.code', 'system_role_protected');
    }

    expect(Fx::db()->table('roles')->where('tenant_id', $tenant)->orderBy('code')->pluck('code')->all())->toBe(['admin', 'member', 'owner', 'used'])
        ->and(Fx::db()->table('role_permissions')->where('role_id', $unused)->count())->toBe(0);
})->group('auth', 'rbac');

it('does not delete a role of another workspace', function () {
    $a = roleWorkspace();
    $b = roleWorkspace();
    [, $admin] = roleActor($a, ['admin']);
    $theirs = seededRole($b, 'theirs');

    roleCall($admin, $a, 'DELETE', ROLES."/{$theirs}")->assertNotFound();
    roleCall($admin, $a, 'PATCH', ROLES."/{$theirs}", ['name' => 'Mine'])->assertNotFound();
    roleCall($admin, $a, 'PUT', ROLES."/{$theirs}/permissions", ['permissions' => []])->assertNotFound();

    expect(Fx::db()->table('roles')->where('id', $theirs)->value('name'))->toBe('Role theirs');
})->group('auth', 'rbac', 'tenant', 'sec');

it('refuses integration tokens on the role API', function () {
    $tenant = roleWorkspace();
    [, $owner] = roleActor($tenant, owner: true);
    $secret = (string) roleCall($owner, $tenant, 'POST', '/api/v1/integration-tokens', ['name' => 'ERP', 'abilities' => ['*']])->json('data.token');

    Http::send('GET', ROLES, ['Authorization' => 'Bearer '.$secret])->assertForbidden();
    Http::send('POST', ROLES, ['Authorization' => 'Bearer '.$secret], ['name' => 'X', 'code' => 'x_role'])->assertForbidden();
})->group('auth', 'rbac', 'sec');

it('guards each endpoint with exactly its own permission', function (string $method, string $suffix, string $needed) {
    $tenant = roleWorkspace();
    $target = seededRole($tenant, 'target');
    $all = ['role.view', 'role.create', 'role.update', 'role.delete'];
    seededRole($tenant, 'without', array_fill_keys(array_values(array_diff($all, [$needed])), 'TENANT'));
    seededRole($tenant, 'only', [$needed => 'TENANT']);
    [, $without] = roleActor($tenant, ['without']);
    [, $only] = roleActor($tenant, ['only']);
    $uri = str_replace('{target}', $target, ROLES.$suffix);
    $body = match ($method) {
        'POST' => ['name' => 'New', 'code' => 'new_role'],
        'PATCH' => ['name' => 'Renamed'],
        'PUT' => ['permissions' => []],
        default => [],
    };

    roleCall($without, $tenant, $method, $uri, $body)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
    expect(roleCall($only, $tenant, $method, $uri, $body)->getStatusCode())->toBeIn([200, 201, 204]);
})->with([
    'list' => ['GET', '', 'role.view'],
    'show' => ['GET', '/{target}', 'role.view'],
    'create' => ['POST', '', 'role.create'],
    'rename' => ['PATCH', '/{target}', 'role.update'],
    'replace permissions' => ['PUT', '/{target}/permissions', 'role.update'],
    'delete' => ['DELETE', '/{target}', 'role.delete'],
])->group('auth', 'rbac', 'sec');
