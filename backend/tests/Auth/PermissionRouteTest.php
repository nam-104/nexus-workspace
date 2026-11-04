<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Infrastructure\Persistence\Models\UserRole;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-10 (step 10.3): routes guarded by permission:<code> and the Gate, over real HTTP, for the three kinds of
// client (cookie session, mobile Bearer token, integration token).

const ROLE_VIEW_PROBE = '/api/test/rbac/role-view';

beforeEach(function () {
    Route::middleware(['api', 'auth:sanctum', 'tenant', 'permission:role.view'])
        ->get(ROLE_VIEW_PROBE, fn () => ['data' => 'ok']);
    Route::middleware(['api', 'auth:sanctum', 'tenant', 'permission:role.view', 'permission:audit.view'])
        ->get('/api/test/rbac/two', fn () => ['data' => 'ok']);
    Route::middleware(['api', 'auth:sanctum', 'tenant'])
        ->get('/api/test/rbac/gate', fn () => ['data' => Gate::allows('role.view')]);
    // Listed before the tenant middleware on purpose: the priority list still runs it inside the tenant context.
    // No api group either, whose route-binding middleware would pull the tenant middleware forward by itself.
    Route::middleware(['auth:sanctum', 'permission:role.view', 'tenant'])
        ->get('/api/test/rbac/listed-first', fn () => ['data' => 'ok']);
});

/** A workspace with its built-in roles. */
function workspaceWithRoles(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());

    return $tenant;
}

/**
 * A member of the workspace holding the given built-in roles, and the Bearer token of their phone.
 *
 * @param  list<string>  $roles
 * @return array{0: User, 1: string}
 */
function rolePerson(string $tenant, array $roles = [], bool $owner = false): array
{
    $user = User::factory()->state(['password_hash' => 'password'])->create();
    $membership = Fx::membership($tenant, $user->id);
    Fx::db()->table('tenant_users')->where('id', $membership)->update(['is_owner' => $owner]);
    foreach ($roles as $code) {
        Fx::db()->table('user_roles')->insert([
            'tenant_id' => $tenant, 'user_id' => $user->id,
            'role_id' => Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', $code)->value('id'),
        ]);
    }
    $token = (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');

    return [$user, $token];
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function asPhone(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

it('lets a route through only for people who hold its permission', function (string $roles, bool $owner, int $status) {
    $tenant = workspaceWithRoles();
    [, $token] = rolePerson($tenant, array_values(array_filter(explode(',', $roles))), $owner);

    asPhone($token, $tenant, 'GET', ROLE_VIEW_PROBE)->assertStatus($status);
})->with([
    'owner' => ['', true, 200],
    'admin' => ['admin', false, 200],
    'member' => ['member', false, 403],
    'no role' => ['', false, 403],
    'member and admin' => ['member,admin', false, 200],
])->group('auth', 'rbac', 'tenant', 'sec');

it('answers 403 in the error format, without running the route', function () {
    $tenant = workspaceWithRoles();
    [, $token] = rolePerson($tenant, ['member']);

    asPhone($token, $tenant, 'GET', ROLE_VIEW_PROBE)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'forbidden')
        ->assertJsonMissingPath('data');
})->group('auth', 'rbac', 'sec');

it('needs every permission when a route lists several', function () {
    $tenant = workspaceWithRoles();
    [$user, $token] = rolePerson($tenant);
    $role = Fx::role($tenant, 'viewer');
    Fx::db()->table('role_permissions')->insert(['tenant_id' => $tenant, 'role_id' => $role, 'data_scope' => 'TENANT', 'permission_id' => Fx::db()->table('permissions')->where('action', 'role.view')->value('id')]);
    TenantRun::as($tenant, fn () => UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role]));

    asPhone($token, $tenant, 'GET', ROLE_VIEW_PROBE)->assertOk();
    asPhone($token, $tenant, 'GET', '/api/test/rbac/two')->assertForbidden();
})->group('auth', 'rbac', 'sec');

it('follows a change of roles on the very next request', function () {
    $tenant = workspaceWithRoles();
    [$user, $token] = rolePerson($tenant, ['member']);
    asPhone($token, $tenant, 'GET', ROLE_VIEW_PROBE)->assertForbidden();

    TenantRun::as($tenant, fn () => UserRole::query()->create(['user_id' => $user->id, 'role_id' => Fx::db()->table('roles')->where('tenant_id', $tenant)->where('code', 'admin')->value('id')]));
    asPhone($token, $tenant, 'GET', ROLE_VIEW_PROBE)->assertOk();

    TenantRun::as($tenant, fn () => UserRole::query()->where('user_id', $user->id)->get()->each->delete());
    asPhone($token, $tenant, 'GET', ROLE_VIEW_PROBE)->assertForbidden();
})->group('auth', 'rbac', 'sec');

it('uses the roles of the workspace named by the request, not of another one', function () {
    $a = workspaceWithRoles();
    $b = workspaceWithRoles();
    [$user, $token] = rolePerson($a, ['admin']);
    Fx::membership($b, $user->id);

    asPhone($token, $a, 'GET', ROLE_VIEW_PROBE)->assertOk();
    asPhone($token, $b, 'GET', ROLE_VIEW_PROBE)->assertForbidden();
})->group('auth', 'rbac', 'tenant', 'sec');

it('stops an owner or admin whose membership was suspended', function (bool $owner) {
    $tenant = workspaceWithRoles();
    [$user, $token] = rolePerson($tenant, $owner ? [] : ['admin'], $owner);
    asPhone($token, $tenant, 'GET', ROLE_VIEW_PROBE)->assertOk();

    Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->update(['status' => 'SUSPENDED']);

    asPhone($token, $tenant, 'GET', ROLE_VIEW_PROBE)->assertForbidden();
})->with(['owner' => true, 'admin' => false])->group('auth', 'rbac', 'tenant', 'sec');

it('checks the cookie session of the web app the same way', function () {
    $tenant = workspaceWithRoles();
    [$admin] = rolePerson($tenant, ['admin']);
    [$member] = rolePerson($tenant, ['member']);
    AuthFlow::reset();

    AuthFlow::login($admin)->assertOk();
    AuthFlow::send('GET', ROLE_VIEW_PROBE, headers: ['X-Tenant-ID' => $tenant])->assertOk();

    AuthFlow::reset();
    AuthFlow::login($member)->assertOk();
    AuthFlow::send('GET', ROLE_VIEW_PROBE, headers: ['X-Tenant-ID' => $tenant])->assertForbidden();
})->group('auth', 'rbac', 'sec');

it('refuses integration tokens on permission routes, even with every ability, and the Gate says no', function () {
    $tenant = workspaceWithRoles();
    [, $ownerToken] = rolePerson($tenant, owner: true);
    $secret = (string) asPhone($ownerToken, $tenant, 'POST', '/api/v1/integration-tokens', ['name' => 'ERP', 'abilities' => ['*']])->assertCreated()->json('data.token');

    Http::send('GET', ROLE_VIEW_PROBE, ['Authorization' => 'Bearer '.$secret])->assertForbidden();
    Http::send('GET', '/api/test/rbac/gate', ['Authorization' => 'Bearer '.$secret])->assertOk()->assertJsonPath('data', false);
    asPhone($ownerToken, $tenant, 'GET', '/api/test/rbac/gate')->assertOk()->assertJsonPath('data', true);
})->group('auth', 'rbac', 'sec');

it('checks the permission inside the tenant context whatever order a route lists its middleware in', function () {
    $tenant = workspaceWithRoles();
    [, $admin] = rolePerson($tenant, ['admin']);
    [, $member] = rolePerson($tenant, ['member']);

    asPhone($admin, $tenant, 'GET', '/api/test/rbac/listed-first')->assertOk();
    asPhone($member, $tenant, 'GET', '/api/test/rbac/listed-first')->assertForbidden();
})->group('auth', 'rbac', 'sec');

it('needs a signed-in person and a workspace', function () {
    $tenant = workspaceWithRoles();
    [, $token] = rolePerson($tenant, ['admin']);

    Http::send('GET', ROLE_VIEW_PROBE, ['X-Tenant-ID' => $tenant])->assertUnauthorized();
    Http::send('GET', ROLE_VIEW_PROBE, ['Authorization' => 'Bearer '.$token])->assertStatus(400);
})->group('auth', 'rbac', 'sec');

it('lets whoever holds integration_token.manage manage integration tokens, and nobody else', function (string $roles, bool $owner, int $status) {
    $tenant = workspaceWithRoles();
    [, $token] = rolePerson($tenant, array_values(array_filter(explode(',', $roles))), $owner);

    asPhone($token, $tenant, 'POST', '/api/v1/integration-tokens', ['name' => 'ERP', 'abilities' => ['*']])->assertStatus($status);
    asPhone($token, $tenant, 'GET', '/api/v1/integration-tokens')->assertStatus($status === 201 ? 200 : 403);
})->with([
    'owner' => ['', true, 201],
    'admin' => ['admin', false, 201],
    'member' => ['member', false, 403],
])->group('auth', 'rbac', 'tenant', 'sec');

it('names only catalog permissions on the application routes', function () {
    $unknown = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'permission:') && PermissionCatalog::find(substr($middleware, 11)) === null) {
                $unknown[] = $route->uri().' '.$middleware;
            }
        }
    }

    expect($unknown)->toBe([]);
})->group('rbac', 'arch');

it('defines a Gate ability for every catalog permission', function () {
    foreach (PermissionCatalog::codes() as $code) {
        expect(Gate::has($code))->toBeTrue($code);
    }
    expect(Gate::has('manage-integration-tokens'))->toBeFalse('the temporary owner-only rule is gone');
})->group('rbac');
