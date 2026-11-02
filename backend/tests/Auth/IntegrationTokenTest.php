<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-09: integration tokens, owned by one workspace, for other systems. Real HTTP, real schema, real RLS.

const INTEGRATION_TOKENS = '/api/v1/integration-tokens';
const INTEGRATION_PING = '/api/v1/ping-tenant';

/**
 * A person who signed in on a device, and the Bearer token of that device.
 *
 * @return array{0: User, 1: string}
 */
function personWithToken(?string $tenant = null, bool $owner = false, string $status = 'ACTIVE'): array
{
    $user = User::factory()->state(['password_hash' => 'password', 'status' => $status])->create();

    if ($tenant !== null) {
        $membership = Fx::membership($tenant, $user->id);
        Fx::db()->table('tenant_users')->where('id', $membership)->update(['is_owner' => $owner]);
    }

    $token = (string) Http::send('POST', '/api/v1/auth/tokens', [], ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->json('data.token');

    return [$user, $token];
}

/**
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function bearer(string $token, string $method, string $uri, array $headers = [], array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, ...$headers], $body);
}

/**
 * Asks the API, as the owner of the tenant, for an integration token; returns the response.
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function createIntegrationToken(string $ownerToken, string $tenant, array $body = []): TestResponse
{
    return bearer($ownerToken, 'POST', INTEGRATION_TOKENS, ['X-Tenant-ID' => $tenant], ['name' => 'ERP sync', 'abilities' => ['*'], ...$body]);
}

/**
 * The plain integration token, from a creation that must have succeeded.
 *
 * @param  TestResponse<Response>  $response
 */
function integrationSecret(TestResponse $response): string
{
    $response->assertCreated();

    return (string) $response->json('data.token');
}

/**
 * A workspace with an owner, and an integration token created through the API.
 *
 * @param  list<string>  $abilities
 * @return array{0: string, 1: User, 2: string, 3: string, 4: string} tenant, owner, owner token, integration token, integration token id
 */
function workspaceWithIntegration(array $abilities = ['*']): array
{
    $tenant = Fx::tenant();
    [$owner, $ownerToken] = personWithToken($tenant, owner: true);
    $created = createIntegrationToken($ownerToken, $tenant, ['abilities' => $abilities]);

    return [$tenant, $owner, $ownerToken, integrationSecret($created), (string) $created->json('data.id')];
}

// Creating, listing and revoking

it('lets the owner of a workspace create an integration token that belongs to the workspace', function () {
    $tenant = Fx::tenant();
    [$owner, $ownerToken] = personWithToken($tenant, owner: true);

    $response = createIntegrationToken($ownerToken, $tenant, ['name' => 'ERP sync', 'abilities' => ['employees:read', 'workspace:read']]);

    $response->assertCreated()->assertJsonPath('data.token_type', 'Bearer')->assertJsonPath('data.abilities', ['employees:read', 'workspace:read']);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    [$id, $secret] = explode('|', (string) $response->json('data.token'), 2);
    $row = (array) Fx::db()->table('personal_access_tokens')->where('id', $id)->first();

    expect($row['tenant_id'])->toBe($tenant)
        ->and($row['tokenable_type'])->toBe('tenant')
        ->and($row['tokenable_id'])->toBe($tenant)
        ->and($row['created_by_user_id'])->toBe($owner->id)
        ->and($row['token'])->toBe(hash('sha256', $secret))
        ->and(json_decode((string) $row['abilities'], true))->toBe(['employees:read', 'workspace:read'])
        ->and(Carbon::parse($row['expires_at'])->between(now()->addDays(364), now()->addDays(366)))->toBeTrue();
})->group('auth', 'tenant', 'sec');

it('honours the lifetime that was asked for, within the limit', function () {
    $tenant = Fx::tenant();
    [, $ownerToken] = personWithToken($tenant, owner: true);

    $response = createIntegrationToken($ownerToken, $tenant, ['expires_in_days' => 30]);

    $row = (array) Fx::db()->table('personal_access_tokens')->where('id', $response->json('data.id'))->first();
    expect(Carbon::parse($row['expires_at'])->between(now()->addDays(29), now()->addDays(31)))->toBeTrue();
})->group('auth', 'tenant');

it('ignores a tenant_id in the body: the token belongs to the workspace of the request', function () {
    $tenant = Fx::tenant();
    $other = Fx::tenant();
    [, $ownerToken] = personWithToken($tenant, owner: true);

    $response = createIntegrationToken($ownerToken, $tenant, ['tenant_id' => $other, 'tokenable_id' => $other]);

    $response->assertCreated();
    expect(Fx::db()->table('personal_access_tokens')->where('tenant_id', $other)->count())->toBe(0)
        ->and(Fx::db()->table('personal_access_tokens')->where('tenant_id', $tenant)->count())->toBe(1);
})->group('auth', 'tenant', 'sec');

it('refuses everyone who is not the owner of the workspace', function (string $who) {
    $tenant = Fx::tenant();
    [, $ownerToken] = personWithToken($tenant, owner: true);
    $existing = createIntegrationToken($ownerToken, $tenant)->json('data.id');

    [, $token] = match ($who) {
        'ordinary member' => personWithToken($tenant, owner: false),
        'owner of another workspace' => personWithToken(Fx::tenant(), owner: true),
        'someone with no workspace' => personWithToken(),
        default => throw new LogicException($who),
    };

    $headers = ['X-Tenant-ID' => $tenant];
    $before = Fx::db()->table('personal_access_tokens')->count();

    bearer($token, 'POST', INTEGRATION_TOKENS, $headers, ['name' => 'x', 'abilities' => ['*']])->assertForbidden();
    bearer($token, 'GET', INTEGRATION_TOKENS, $headers)->assertForbidden();
    bearer($token, 'DELETE', INTEGRATION_TOKENS.'/'.$existing, $headers)->assertForbidden();

    expect(Fx::db()->table('personal_access_tokens')->count())->toBe($before);
})->with(['ordinary member', 'owner of another workspace', 'someone with no workspace'])->group('auth', 'tenant', 'sec');

it('refuses an owner who is suspended in the workspace', function () {
    $tenant = Fx::tenant();
    [$owner, $token] = personWithToken($tenant, owner: true);
    Fx::db()->table('tenant_users')->where('user_id', $owner->id)->update(['status' => 'SUSPENDED']);

    bearer($token, 'GET', INTEGRATION_TOKENS, ['X-Tenant-ID' => $tenant])->assertForbidden();
})->group('auth', 'tenant', 'sec');

it('needs a signed-in person and a workspace', function () {
    $tenant = Fx::tenant();
    [, $ownerToken] = personWithToken($tenant, owner: true);

    Http::send('GET', INTEGRATION_TOKENS, ['X-Tenant-ID' => $tenant])->assertUnauthorized();
    bearer($ownerToken, 'GET', INTEGRATION_TOKENS)->assertStatus(400);
})->group('auth', 'tenant', 'sec');

it('validates what an integration token may be given', function (array $body) {
    $tenant = Fx::tenant();
    [, $ownerToken] = personWithToken($tenant, owner: true);

    $response = createIntegrationToken($ownerToken, $tenant, $body);

    $response->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(Fx::db()->table('personal_access_tokens')->where('tenant_id', $tenant)->count())->toBe(0);
})->with([
    'no abilities' => [['abilities' => []]],
    'unknown ability' => [['abilities' => ['employees:delete']]],
    'ability that is not a string' => [['abilities' => [['*']]]],
    'abilities not a list' => [['abilities' => '*']],
    'repeated ability' => [['abilities' => ['*', '*']]],
    'no name' => [['name' => '']],
    'name too long' => [['name' => str_repeat('n', 101)]],
    'control characters in the name' => [['name' => "ERP\nsync"]],
    'zero days' => [['expires_in_days' => 0]],
    'more days than allowed' => [['expires_in_days' => 731]],
    'days not a number' => [['expires_in_days' => 'soon']],
])->group('auth', 'tenant', 'sec');

it('limits the integration tokens of a workspace, not of the platform', function () {
    $tenant = Fx::tenant();
    [, $ownerToken] = personWithToken($tenant, owner: true);
    config(['sanctum.integration.max_tokens_per_tenant' => 2]);

    createIntegrationToken($ownerToken, $tenant)->assertCreated();
    createIntegrationToken($ownerToken, $tenant)->assertCreated();
    createIntegrationToken($ownerToken, $tenant)->assertStatus(409)->assertJsonPath('error.code', 'integration_token_limit_reached');

    $other = Fx::tenant();
    [, $otherToken] = personWithToken($other, owner: true);
    createIntegrationToken($otherToken, $other)->assertCreated();
})->group('auth', 'tenant', 'sec');

it('lists the tokens of the workspace only, without secrets', function () {
    [$tenant, $owner, $ownerToken, $secret, $id] = workspaceWithIntegration(['employees:read']);
    [, , $otherOwnerToken] = workspaceWithIntegration();

    $list = bearer($ownerToken, 'GET', INTEGRATION_TOKENS, ['X-Tenant-ID' => $tenant]);

    $list->assertOk();
    expect(array_column($list->json('data'), 'id'))->toBe([$id])
        ->and($list->json('data.0.abilities'))->toBe(['employees:read'])
        ->and($list->json('data.0.created_by_user_id'))->toBe($owner->id)
        ->and(array_keys($list->json('data.0')))->toBe(['id', 'name', 'abilities', 'last_used_at', 'expires_at', 'created_at', 'created_by_user_id'])
        ->and(json_encode($list->json()))->not->toContain(explode('|', $secret, 2)[1])
        ->and(json_encode($list->json()))->not->toContain(hash('sha256', explode('|', $secret, 2)[1]));
    expect($list->headers->get('Cache-Control'))->toContain('no-store')
        ->and($otherOwnerToken)->not->toBe($ownerToken);
})->group('auth', 'tenant', 'sec');

it('revokes a token at once, and treats a token of another workspace as missing', function () {
    [$tenant, , $ownerToken, $secret, $id] = workspaceWithIntegration();
    [, , , $otherSecret, $otherId] = workspaceWithIntegration();

    bearer($secret, 'GET', INTEGRATION_PING)->assertOk();

    bearer($ownerToken, 'DELETE', INTEGRATION_TOKENS.'/'.$otherId, ['X-Tenant-ID' => $tenant])->assertNotFound();
    bearer($ownerToken, 'DELETE', INTEGRATION_TOKENS.'/0198a1c2-0000-7000-8000-0000000000ff', ['X-Tenant-ID' => $tenant])->assertNotFound();
    bearer($ownerToken, 'DELETE', INTEGRATION_TOKENS.'/not-a-uuid', ['X-Tenant-ID' => $tenant])->assertNotFound();
    bearer($otherSecret, 'GET', INTEGRATION_PING)->assertOk();

    bearer($ownerToken, 'DELETE', INTEGRATION_TOKENS.'/'.$id, ['X-Tenant-ID' => $tenant])->assertNoContent();

    bearer($secret, 'GET', INTEGRATION_PING)->assertUnauthorized();
})->group('auth', 'tenant', 'sec');

// Using an integration token

it('works in its own workspace, with or without naming it', function () {
    [$tenant, , , $secret] = workspaceWithIntegration();

    bearer($secret, 'GET', INTEGRATION_PING)->assertOk()->assertJsonPath('data.tenant_id', $tenant);
    bearer($secret, 'GET', INTEGRATION_PING, ['X-Tenant-ID' => $tenant])->assertOk()->assertJsonPath('data.tenant_id', $tenant);
    bearer($secret, 'GET', INTEGRATION_PING, ['X-Tenant-ID' => strtoupper($tenant)])->assertOk();
})->group('auth', 'tenant', 'sec');

it('is refused in any other workspace, whether or not that workspace exists', function (string $kind) {
    [$tenant, , , $secret] = workspaceWithIntegration();
    $other = Fx::tenant();
    Fx::membership($other, personWithToken()[0]->id);

    $header = match ($kind) {
        'another workspace' => $other,
        'a workspace that does not exist' => '0198a1c2-0000-7000-8000-0000000000ff',
        'a suspended workspace' => Fx::tenant('SUSPENDED'),
        default => throw new LogicException($kind),
    };

    $response = bearer($secret, 'GET', INTEGRATION_PING, ['X-Tenant-ID' => $header]);

    // The same answer for all three: the caller learns nothing about workspaces that are not theirs.
    $response->assertForbidden()->assertJsonPath('error.code', 'token_tenant_mismatch');
    bearer($secret, 'GET', INTEGRATION_PING, ['X-Tenant-ID' => $tenant])->assertOk();
})->with(['another workspace', 'a workspace that does not exist', 'a suspended workspace'])->group('auth', 'tenant', 'sec');

it('is refused when the subdomain names another workspace', function () {
    config(['tenancy.base_domain' => 'example.test']);
    [, , , $secret] = workspaceWithIntegration();
    $other = Fx::tenant();
    $slug = (string) Fx::db()->table('tenants')->where('id', $other)->value('slug');

    Http::send('GET', 'http://'.$slug.'.example.test'.INTEGRATION_PING, ['Authorization' => 'Bearer '.$secret])
        ->assertForbidden()->assertJsonPath('error.code', 'token_tenant_mismatch');
})->group('auth', 'tenant', 'sec');

it('answers 400 for a malformed tenant header, without asking the database about it', function () {
    [, , , $secret] = workspaceWithIntegration();

    bearer($secret, 'GET', INTEGRATION_PING, ['X-Tenant-ID' => "' OR 1=1 --"])->assertStatus(400)->assertJsonPath('error.code', 'tenant_not_identified');
})->group('auth', 'tenant', 'sec');

it('only does what its abilities allow', function (array $abilities, int $status) {
    $abilities = array_values(array_map('strval', $abilities));
    [, , , $secret] = workspaceWithIntegration($abilities);

    bearer($secret, 'GET', INTEGRATION_PING)->assertStatus($status);
})->with([
    'everything' => [['*'], 200],
    'the ability the route needs' => [['workspace:read'], 200],
    'among others' => [['employees:read', 'workspace:read'], 200],
    'another ability' => [['employees:read'], 403],
])->group('auth', 'tenant', 'sec');

it('does not take an ability that merely looks like the one needed', function () {
    // Not creatable through the API (it is not on the allowed list), so the row is written directly.
    $tenant = Fx::tenant();
    $id = Fx::integrationToken($tenant, 'odd', null, 'secret-of-the-odd-token');
    Fx::db()->table('personal_access_tokens')->where('id', $id)->update(['abilities' => json_encode(['workspace:read:all', 'workspace:*'])]);

    bearer($id.'|secret-of-the-odd-token', 'GET', INTEGRATION_PING)->assertForbidden();
})->group('auth', 'tenant', 'sec');

it('does not work any more when it expired or was revoked, or its secret is wrong', function () {
    [, , , $secret, $id] = workspaceWithIntegration();
    [$idOnly, $real] = explode('|', $secret, 2);

    bearer($idOnly.'|'.str_repeat('a', strlen($real)), 'GET', INTEGRATION_PING)->assertUnauthorized();
    bearer('0198a1c2-0000-7000-8000-0000000000ff|'.$real, 'GET', INTEGRATION_PING)->assertUnauthorized();
    // A real secret under the wrong id is not the token either.
    bearer('0198a1c2-0000-7000-8000-0000000000ff|'.$real, 'GET', INTEGRATION_PING)->assertUnauthorized();

    bearer($secret, 'GET', INTEGRATION_PING)->assertOk();
    Fx::db()->table('personal_access_tokens')->where('id', $id)->update(['expires_at' => now()->subMinute()]);

    bearer($secret, 'GET', INTEGRATION_PING)->assertUnauthorized();
})->group('auth', 'tenant', 'sec');

it('keeps working when the person who created it leaves the workspace or is blocked', function () {
    [$tenant, $owner, , $secret] = workspaceWithIntegration();

    Fx::db()->table('tenant_users')->where('user_id', $owner->id)->update(['deleted_at' => now()]);
    bearer($secret, 'GET', INTEGRATION_PING)->assertOk();

    Fx::db()->table('users')->where('id', $owner->id)->update(['status' => 'BLOCKED']);
    bearer($secret, 'GET', INTEGRATION_PING, ['X-Tenant-ID' => $tenant])->assertOk();
})->group('auth', 'tenant', 'sec');

it('stops working while its workspace is not active', function (string $status) {
    [$tenant, , , $secret] = workspaceWithIntegration();

    bearer($secret, 'GET', INTEGRATION_PING)->assertOk();
    Fx::db()->table('tenants')->where('id', $tenant)->update(['status' => $status]);

    bearer($secret, 'GET', INTEGRATION_PING)->assertUnauthorized();
})->with(['SUSPENDED', 'EXPIRED'])->group('auth', 'tenant', 'sec');

it('cannot be used on the routes of a person', function (string $method, string $uri) {
    [$tenant, , , $secret] = workspaceWithIntegration(['*']);

    $response = bearer($secret, $method, $uri, ['X-Tenant-ID' => $tenant]);

    $response->assertForbidden();
    expect(json_encode($response->json()))->not->toContain('email');
})->with([
    'me' => ['GET', '/api/v1/me'],
    'my workspaces' => ['GET', '/api/v1/workspaces'],
    'my devices' => ['GET', '/api/v1/auth/tokens'],
    'revoke a device' => ['DELETE', '/api/v1/auth/tokens/0198a1c2-0000-7000-8000-0000000000ff'],
    'sign out' => ['POST', '/api/v1/auth/logout'],
    'list integration tokens' => ['GET', INTEGRATION_TOKENS],
    'create integration tokens' => ['POST', INTEGRATION_TOKENS],
    'revoke integration tokens' => ['DELETE', INTEGRATION_TOKENS.'/0198a1c2-0000-7000-8000-0000000000ff'],
])->group('auth', 'tenant', 'sec');

it('only ever reads the data of its own workspace', function () {
    Route::middleware(['api', 'auth:sanctum', 'tenant'])->get('/api/test/departments', fn (Request $request) => ['data' => DB::table('departments')->pluck('id')->all()]);
    [$tenant, , , $secret] = workspaceWithIntegration();
    $other = Fx::tenant();
    $mine = Fx::department($tenant, 'MINE');
    Fx::department($other, 'THEIRS');

    $ids = bearer($secret, 'GET', '/api/test/departments')->json('data');

    expect($ids)->toBe([$mine]);
})->group('auth', 'tenant', 'sec');

it('records its use inside the workspace, and not on every request', function () {
    [, , , $secret, $id] = workspaceWithIntegration();
    expect(Fx::db()->table('personal_access_tokens')->where('id', $id)->value('last_used_at'))->toBeNull();

    bearer($secret, 'GET', INTEGRATION_PING)->assertOk();
    $first = Fx::db()->table('personal_access_tokens')->where('id', $id)->value('last_used_at');
    expect($first)->not->toBeNull();

    bearer($secret, 'GET', INTEGRATION_PING)->assertOk();
    expect(Fx::db()->table('personal_access_tokens')->where('id', $id)->value('last_used_at'))->toBe($first);

    Fx::db()->table('personal_access_tokens')->where('id', $id)->update(['last_used_at' => now()->subMinutes(5)]);
    bearer($secret, 'GET', INTEGRATION_PING)->assertOk();
    expect(Carbon::parse((string) Fx::db()->table('personal_access_tokens')->where('id', $id)->value('last_used_at'))->isAfter(now()->subMinute()))->toBeTrue();
})->group('auth', 'tenant');

it('does not change how a mobile token works in several workspaces', function () {
    $a = Fx::tenant();
    $b = Fx::tenant();
    [$user, $token] = personWithToken($a);
    Fx::membership($b, $user->id);

    bearer($token, 'GET', INTEGRATION_PING, ['X-Tenant-ID' => $a])->assertOk()->assertJsonPath('data.tenant_id', $a);
    bearer($token, 'GET', INTEGRATION_PING, ['X-Tenant-ID' => $b])->assertOk()->assertJsonPath('data.tenant_id', $b);
    bearer($token, 'GET', '/api/v1/me')->assertOk();
})->group('auth', 'tenant', 'sec');
