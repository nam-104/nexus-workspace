<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P1-13 (step 13.6): GET /me/permissions, what the signed-in person may do in the chosen workspace, so the
// frontend can show or hide buttons. It never grants anything: every endpoint checks again.

const MY_PERMISSIONS = '/api/v1/me/permissions';

/** A workspace with its built-in roles. */
function myPermissionsWorkspace(): string
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());

    return $tenant;
}

/**
 * A member of the workspace holding the given built-in roles.
 *
 * @param  list<string>  $roles
 */
function myPermissionsMember(string $tenant, array $roles = [], bool $owner = false): User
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

    return $user;
}

function myPermissionsToken(User $user): string
{
    return (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');
}

/** @return TestResponse<Response> */
function myPermissionsAs(User $user, string $tenant): TestResponse
{
    return Http::send('GET', MY_PERMISSIONS, ['Authorization' => 'Bearer '.myPermissionsToken($user), 'X-Tenant-ID' => $tenant]);
}

it('gives the owner every permission of the catalog at the widest scope, and says so', function () {
    $tenant = myPermissionsWorkspace();
    $owner = myPermissionsMember($tenant, [], true);

    $response = myPermissionsAs($owner, $tenant)->assertOk();

    expect($response->json('data.is_owner'))->toBeTrue()
        ->and(array_keys($response->json('data.permissions')))->toEqualCanonicalizing(PermissionCatalog::codes())
        ->and(array_values(array_unique($response->json('data.permissions'))))->toBe(['TENANT']);
})->group('auth', 'rbac', 'tenant');

it('gives a member the permissions of their roles with the widest scope, and not being owner', function () {
    $tenant = myPermissionsWorkspace();
    $admin = myPermissionsMember($tenant, ['admin']);
    $member = myPermissionsMember($tenant, ['member']);

    $adminAnswer = myPermissionsAs($admin, $tenant)->assertOk();
    $memberAnswer = myPermissionsAs($member, $tenant)->assertOk();

    expect($adminAnswer->json('data.is_owner'))->toBeFalse()
        ->and($adminAnswer->json('data.permissions'))->toHaveKey('role.view')
        ->and($memberAnswer->json('data.is_owner'))->toBeFalse()
        ->and($memberAnswer->json('data.permissions'))->not->toHaveKey('role.view')
        ->and(count($memberAnswer->json('data.permissions')))->toBeLessThan(count($adminAnswer->json('data.permissions')));
})->group('auth', 'rbac', 'tenant');

it('says yes exactly when the real endpoint lets the person in', function (string $role) {
    $tenant = myPermissionsWorkspace();
    $person = myPermissionsMember($tenant, $role === '' ? [] : [$role]);
    $headers = ['Authorization' => 'Bearer '.myPermissionsToken($person), 'X-Tenant-ID' => $tenant];
    $listed = Http::send('GET', MY_PERMISSIONS, $headers)->json('data.permissions');

    // An empty body fails validation (422) only after the permission passed; without it the answer is 403.
    $canView = Http::send('GET', '/api/v1/roles', $headers)->status() === 200;
    $canCreate = Http::send('POST', '/api/v1/roles', $headers, [])->status() === 422;

    expect(isset($listed['role.view']))->toBe($canView)
        ->and(isset($listed['role.create']))->toBe($canCreate);
})->with(['admin' => ['admin'], 'member' => ['member'], 'no role' => ['']])->group('auth', 'rbac', 'tenant');

it('answers an empty object, not a list, for a member without roles', function () {
    $tenant = myPermissionsWorkspace();
    $nobody = myPermissionsMember($tenant);

    $response = myPermissionsAs($nobody, $tenant)->assertOk();

    expect($response->getContent())->toContain('"permissions":{}')
        ->and($response->json('data.is_owner'))->toBeFalse();
})->group('auth', 'rbac', 'tenant');

it('adds up the permissions of several roles', function () {
    $tenant = myPermissionsWorkspace();
    $both = myPermissionsMember($tenant, ['member', 'admin']);
    $adminOnly = myPermissionsMember($tenant, ['admin']);

    expect(myPermissionsAs($both, $tenant)->json('data.permissions'))->toBe(myPermissionsAs($adminOnly, $tenant)->json('data.permissions'));
})->group('auth', 'rbac', 'tenant');

it('shows a change of roles at the next call', function () {
    $tenant = myPermissionsWorkspace();
    $owner = myPermissionsMember($tenant, [], true);
    $person = myPermissionsMember($tenant, ['admin']);
    expect(myPermissionsAs($person, $tenant)->json('data.permissions'))->toHaveKey('role.view');

    Http::send('PUT', "/api/v1/members/{$person->id}/roles", ['Authorization' => 'Bearer '.myPermissionsToken($owner), 'X-Tenant-ID' => $tenant], ['roles' => []])->assertSuccessful();

    expect(myPermissionsAs($person, $tenant)->json('data.permissions'))->not->toHaveKey('role.view');
})->group('auth', 'rbac', 'tenant');

it('is read from the workspace of the header only', function () {
    $mine = myPermissionsWorkspace();
    $other = myPermissionsWorkspace();
    $person = myPermissionsMember($mine, ['admin']);
    Fx::membership($other, $person->id);

    expect(myPermissionsAs($person, $mine)->json('data.permissions'))->toHaveKey('role.view')
        ->and(myPermissionsAs($person, $other)->json('data.permissions'))->not->toHaveKey('role.view');
})->group('auth', 'rbac', 'tenant', 'sec');

it('refuses someone who is not a member of the workspace', function () {
    $tenant = myPermissionsWorkspace();
    $stranger = User::factory()->state(['password_hash' => 'password'])->create();

    myPermissionsAs($stranger, $tenant)->assertForbidden()->assertJsonPath('error.code', 'not_a_member');
})->group('auth', 'tenant', 'sec');

it('refuses a request without a workspace', function () {
    $tenant = myPermissionsWorkspace();
    $person = myPermissionsMember($tenant, ['admin']);

    Http::send('GET', MY_PERMISSIONS, ['Authorization' => 'Bearer '.myPermissionsToken($person)])->assertStatus(400)->assertJsonPath('error.code', 'tenant_not_identified');
})->group('auth', 'tenant');

it('requires authentication', function () {
    $tenant = myPermissionsWorkspace();

    Http::send('GET', MY_PERMISSIONS, ['X-Tenant-ID' => $tenant])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
})->group('auth', 'tenant');

it('is a route of a person: a workspace integration token cannot read it', function () {
    $tenant = myPermissionsWorkspace();
    $owner = myPermissionsMember($tenant, [], true);
    $created = Http::send('POST', '/api/v1/integration-tokens', ['Authorization' => 'Bearer '.myPermissionsToken($owner), 'X-Tenant-ID' => $tenant], ['name' => 'erp', 'abilities' => ['*']])->assertCreated();

    Http::send('GET', MY_PERMISSIONS, ['Authorization' => 'Bearer '.$created->json('data.token'), 'X-Tenant-ID' => $tenant])->assertForbidden();
})->group('auth', 'tenant', 'sec');

it('works with the cookie session of the web application', function () {
    $tenant = myPermissionsWorkspace();
    $person = myPermissionsMember($tenant, ['admin']);
    AuthFlow::login($person)->assertOk();

    $response = AuthFlow::send('GET', MY_PERMISSIONS, [], ['X-Tenant-ID' => $tenant])->assertOk();

    expect($response->json('data.permissions'))->toHaveKey('role.view');
})->group('auth', 'tenant');

it('is not cached by the browser or a proxy', function () {
    $tenant = myPermissionsWorkspace();
    $person = myPermissionsMember($tenant, ['member']);

    expect((string) myPermissionsAs($person, $tenant)->headers->get('Cache-Control'))->toContain('no-store');
})->group('auth', 'tenant', 'sec');
