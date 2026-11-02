<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-08: GET /api/v1/workspaces, on the migrated schema (list_user_tenants runs for real).

const WORKSPACES = '/api/v1/workspaces';

beforeEach(function () {
    AuthFlow::reset();
});

/** A tenant with a given name, status and the user as member. */
function workspaceFor(User $user, string $name, string $tenantStatus = 'ACTIVE', string $membership = 'ACTIVE', bool $deleted = false): string
{
    $tenant = Fx::tenant($tenantStatus);
    Fx::db()->table('tenants')->where('id', $tenant)->update(['name' => $name]);
    Fx::membership($tenant, $user->id, $membership, null, $deleted);

    return $tenant;
}

function workspaceUser(): User
{
    return User::factory()->state(['password_hash' => 'password'])->create();
}

/** A Bearer token of the user, from a real device sign-in. */
function bearerOf(User $user): string
{
    return (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');
}

it('lists the workspaces of the user by name, with what a client needs to choose one', function () {
    $user = workspaceUser();
    $zeta = workspaceFor($user, 'Zeta');
    $acme = workspaceFor($user, 'Acme');
    Fx::db()->table('tenant_users')->where('tenant_id', $acme)->update(['is_owner' => true]);

    $response = Http::send('GET', WORKSPACES, ['Authorization' => 'Bearer '.bearerOf($user)]);

    $response->assertOk();
    expect($response->json('data'))->toBe([
        ['id' => $acme, 'name' => 'Acme', 'slug' => Fx::db()->table('tenants')->where('id', $acme)->value('slug'), 'status' => 'ACTIVE', 'membership_status' => 'ACTIVE', 'is_owner' => true],
        ['id' => $zeta, 'name' => 'Zeta', 'slug' => Fx::db()->table('tenants')->where('id', $zeta)->value('slug'), 'status' => 'ACTIVE', 'membership_status' => 'ACTIVE', 'is_owner' => false],
    ]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
})->group('auth', 'tenant', 'sec');

it('never lists a workspace the user does not belong to', function () {
    $user = workspaceUser();
    $other = workspaceUser();
    $mine = workspaceFor($user, 'Mine');
    workspaceFor($other, 'Theirs');
    Fx::tenant();

    $ids = array_column(Http::send('GET', WORKSPACES, ['Authorization' => 'Bearer '.bearerOf($user)])->json('data'), 'id');

    expect($ids)->toBe([$mine]);
})->group('auth', 'tenant', 'sec');

it('leaves out memberships that were suspended or removed, and keeps invitations and suspended workspaces visible as such', function () {
    $user = workspaceUser();
    $active = workspaceFor($user, 'Active');
    $invited = workspaceFor($user, 'Invited', 'ACTIVE', 'INVITED');
    $closed = workspaceFor($user, 'Closed', 'SUSPENDED');
    workspaceFor($user, 'Suspended member', 'ACTIVE', 'SUSPENDED');
    workspaceFor($user, 'Removed', 'ACTIVE', 'ACTIVE', true);

    $data = Http::send('GET', WORKSPACES, ['Authorization' => 'Bearer '.bearerOf($user)])->json('data');

    expect(array_column($data, 'id'))->toEqualCanonicalizing([$active, $invited, $closed])
        ->and(array_column($data, 'membership_status', 'id')[$invited])->toBe('INVITED')
        ->and(array_column($data, 'status', 'id')[$closed])->toBe('SUSPENDED');
})->group('auth', 'tenant', 'sec');

it('answers an empty list for a user without any workspace', function () {
    $response = Http::send('GET', WORKSPACES, ['Authorization' => 'Bearer '.bearerOf(workspaceUser())]);

    $response->assertOk();
    expect($response->json('data'))->toBe([]);
})->group('auth', 'tenant');

it('works with the cookie session as well, and needs no tenant header', function () {
    $user = workspaceUser();
    $tenant = workspaceFor($user, 'Acme');
    AuthFlow::login($user)->assertOk();

    $response = AuthFlow::send('GET', WORKSPACES);

    $response->assertOk();
    expect(array_column($response->json('data'), 'id'))->toBe([$tenant]);
})->group('auth', 'tenant');

it('ignores a tenant header it is sent', function () {
    $user = workspaceUser();
    $mine = workspaceFor($user, 'Mine');
    $other = Fx::tenant();

    $response = Http::send('GET', WORKSPACES, ['Authorization' => 'Bearer '.bearerOf($user), 'X-Tenant-ID' => $other]);

    $response->assertOk();
    expect(array_column($response->json('data'), 'id'))->toBe([$mine]);
})->group('auth', 'tenant', 'sec');

it('requires authentication', function () {
    Http::send('GET', WORKSPACES)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
})->group('auth', 'tenant', 'sec');

it('does not let the list function be used for another user from the application role', function () {
    // The function answers for the id it is given; the endpoint only ever gives it the id of the signed-in user.
    $user = workspaceUser();
    $other = workspaceUser();
    workspaceFor($other, 'Not for the first user');
    $token = bearerOf($user);

    $ids = array_column(Http::send('GET', WORKSPACES, ['Authorization' => 'Bearer '.$token, 'X-User-ID' => $other->id], ['user_id' => $other->id])->json('data'), 'id');

    expect($ids)->toBe([]);
})->group('auth', 'tenant', 'sec');
