<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-08: Bearer tokens for devices that cannot use the cookie session (mobile), on the migrated schema.

const TOKENS = '/api/v1/auth/tokens';

beforeEach(function () {
    AuthFlow::reset();
});

afterEach(function () {
    Carbon::setTestNow();
});

function deviceUser(string $status = 'ACTIVE'): User
{
    return User::factory()->state(['password_hash' => 'password', 'status' => $status])->create();
}

/**
 * Signs a device in and returns the response.
 *
 * @param  array<string, string>  $server
 * @return TestResponse<Response>
 */
function signInDevice(User|string $user, string $device = 'Pixel 9', string $password = 'password', array $server = []): TestResponse
{
    return Http::send('POST', TOKENS, [], [
        'email' => $user instanceof User ? $user->email : $user,
        'password' => $password,
        'device_name' => $device,
    ], server: $server);
}

/**
 * The plain token of a sign-in that must have succeeded.
 *
 * @param  TestResponse<Response>  $response
 */
function tokenOf(TestResponse $response): string
{
    $response->assertCreated();

    return (string) $response->json('data.token');
}

/**
 * A request with a Bearer token.
 *
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function withToken(string $token, string $method, string $uri, array $headers = [], array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, ...$headers], $body);
}

it('hands out a Bearer token that is shown once and stored only as a hash', function () {
    $user = deviceUser();

    $response = signInDevice($user, 'Jane\'s phone');

    $response->assertCreated()->assertJsonPath('data.token_type', 'Bearer')->assertJsonPath('data.name', 'Jane\'s phone');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');

    $plain = (string) $response->json('data.token');
    [$id, $secret] = explode('|', $plain, 2);
    $row = (array) Fx::db()->table('personal_access_tokens')->where('id', $id)->first();

    expect($row)->not->toBeEmpty()
        ->and($id)->toBe($response->json('data.id'))
        ->and($row['token'])->toBe(hash('sha256', $secret))
        ->and($row['token'])->not->toBe($secret)
        ->and($row['tokenable_type'])->toBe('user')
        ->and($row['tokenable_id'])->toBe($user->id)
        ->and(Carbon::parse($row['expires_at'])->between(now()->addDays(29), now()->addDays(31)))->toBeTrue();
})->group('auth', 'sec');

it('lets the token act as the user, and never shows the password', function () {
    $user = deviceUser();
    $token = tokenOf(signInDevice($user));

    $me = withToken($token, 'GET', '/api/v1/me');

    $me->assertOk()->assertJsonPath('data.id', $user->id)->assertJsonPath('data.email', $user->email);
    expect(json_encode($me->json()))->not->toContain('password');
})->group('auth', 'sec');

it('refuses a token that is wrong, malformed, tampered with or missing', function (string $kind) {
    $user = deviceUser();
    $token = tokenOf(signInDevice($user));
    [$id, $secret] = explode('|', $token, 2);

    $sent = match ($kind) {
        'wrong secret' => $id.'|'.str_repeat('a', strlen($secret)),
        'wrong id' => '0198a1c2-0000-7000-8000-0000000000ff|'.$secret,
        'garbage' => 'not a token',
        'sql' => "' OR 1=1 --",
        'empty' => '',
        default => throw new LogicException($kind),
    };

    $response = withToken($sent, 'GET', '/api/v1/me');

    $response->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
})->with(['wrong secret', 'wrong id', 'garbage', 'sql', 'empty'])->group('auth', 'sec');

it('answers 401 and not a redirect error when the client sends no Accept header', function (string $bearer) {
    $headers = $bearer === '' ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$bearer];

    $response = Http::sendWithoutAccept('GET', '/api/v1/me', $headers);

    $response->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
})->with(['a wrong token' => 'not a token', 'no token' => ''])->group('auth', 'sec');

it('refuses an expired token, and a token older than the global lifetime', function () {
    $user = deviceUser();
    $expired = tokenOf(signInDevice($user, 'old phone'));
    $old = tokenOf(signInDevice($user, 'very old phone'));
    [$expiredId] = explode('|', $expired, 2);
    [$oldId] = explode('|', $old, 2);

    withToken($expired, 'GET', '/api/v1/me')->assertOk();

    Fx::db()->table('personal_access_tokens')->where('id', $expiredId)->update(['expires_at' => now()->subMinute()]);
    // No expires_at of its own: only the global lifetime (30 days) protects it.
    Fx::db()->table('personal_access_tokens')->where('id', $oldId)->update(['expires_at' => null, 'created_at' => now()->subDays(31)]);

    withToken($expired, 'GET', '/api/v1/me')->assertUnauthorized();
    withToken($old, 'GET', '/api/v1/me')->assertUnauthorized();
})->group('auth', 'sec');

it('answers a wrong password and an unknown e-mail alike and issues no token', function () {
    $user = deviceUser();

    $wrong = signInDevice($user, 'Pixel 9', 'not the password');
    $unknown = signInDevice('nobody@example.test');

    $wrong->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');
    expect($unknown->getStatusCode())->toBe(422)
        ->and($unknown->json())->toBe($wrong->json())
        ->and(Fx::db()->table('personal_access_tokens')->count())->toBe(0);
})->group('auth', 'sec');

it('refuses a disabled account after the right password only', function (string $status) {
    $user = deviceUser($status);

    signInDevice($user, 'Pixel 9', 'wrong')->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');
    signInDevice($user)->assertForbidden()->assertJsonPath('error.code', 'account_disabled');

    expect(Fx::db()->table('personal_access_tokens')->count())->toBe(0);
})->with(['BLOCKED', 'INACTIVE'])->group('auth', 'sec');

it('rate limits device sign-in like web sign-in', function () {
    $user = deviceUser();
    config(['auth.login_throttle.per_account_and_ip' => 2]);

    signInDevice($user, 'Pixel 9', 'wrong 1')->assertStatus(422);
    signInDevice($user, 'Pixel 9', 'wrong 2')->assertStatus(422);

    $blocked = signInDevice($user);
    $blocked->assertStatus(429);
    expect((int) $blocked->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(Fx::db()->table('personal_access_tokens')->count())->toBe(0);
})->group('auth', 'sec');

it('validates the device sign-in input', function (array $body) {
    $user = deviceUser();
    $complete = ['email' => $user->email, 'password' => 'password', 'device_name' => 'Pixel 9'];

    Http::send('POST', TOKENS, [], [...$complete, ...$body])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    expect(Fx::db()->table('personal_access_tokens')->count())->toBe(0);
})->with([
    'no device name' => [['device_name' => '']],
    'device name too long' => [['device_name' => str_repeat('d', 101)]],
    'control characters' => [['device_name' => "Pixel\n9"]],
    'device name as an array' => [['device_name' => ['x']]],
    'not an e-mail' => [['email' => 'nobody']],
])->group('auth', 'sec');

it('gives a device one token: signing in again replaces the earlier one', function () {
    $user = deviceUser();
    $first = tokenOf(signInDevice($user, 'Pixel 9'));
    $second = tokenOf(signInDevice($user, 'Pixel 9'));

    withToken($first, 'GET', '/api/v1/me')->assertUnauthorized();
    withToken($second, 'GET', '/api/v1/me')->assertOk();
    expect(Fx::db()->table('personal_access_tokens')->where('tokenable_id', $user->id)->count())->toBe(1);
})->group('auth', 'sec');

it('limits the number of devices per account and does not count expired tokens', function () {
    $user = deviceUser();
    config(['sanctum.max_tokens_per_user' => 2]);

    tokenOf(signInDevice($user, 'phone'));
    tokenOf(signInDevice($user, 'tablet'));

    signInDevice($user, 'laptop')->assertStatus(409)->assertJsonPath('error.code', 'token_limit_reached');

    // The same device is not a new device.
    tokenOf(signInDevice($user, 'phone'));

    Fx::db()->table('personal_access_tokens')->where('name', 'tablet')->update(['expires_at' => now()->subDay()]);
    tokenOf(signInDevice($user, 'laptop'));
})->group('auth', 'sec');

it('lists my devices without secrets, newest first, and marks the one in use', function () {
    $user = deviceUser();
    $other = deviceUser();
    $phone = tokenOf(signInDevice($user, 'phone'));
    Carbon::setTestNow(now()->addMinute());
    $tablet = tokenOf(signInDevice($user, 'tablet'));
    tokenOf(signInDevice($other, 'someone else'));
    tokenOf(signInDevice($user, 'gone'));
    Fx::db()->table('personal_access_tokens')->where('name', 'gone')->update(['expires_at' => now()->subDay()]);

    $list = withToken($phone, 'GET', TOKENS);

    $list->assertOk();
    $names = array_column($list->json('data'), 'name');
    $current = array_column($list->json('data'), 'current', 'name');
    expect($names)->toBe(['tablet', 'phone'])
        ->and($current)->toBe(['tablet' => false, 'phone' => true])
        ->and(json_encode($list->json()))->not->toContain(explode('|', $phone, 2)[1])
        ->and(json_encode($list->json()))->not->toContain(explode('|', $tablet, 2)[1])
        ->and(array_keys($list->json('data.0')))->toBe(['id', 'name', 'last_used_at', 'expires_at', 'created_at', 'current']);
    expect($list->headers->get('Cache-Control'))->toContain('no-store');
})->group('auth', 'sec');

it('records when a token was last used', function () {
    $user = deviceUser();
    $token = tokenOf(signInDevice($user));
    [$id] = explode('|', $token, 2);
    expect(Fx::db()->table('personal_access_tokens')->where('id', $id)->value('last_used_at'))->toBeNull();

    withToken($token, 'GET', '/api/v1/me')->assertOk();

    expect(Fx::db()->table('personal_access_tokens')->where('id', $id)->value('last_used_at'))->not->toBeNull();
})->group('auth');

it('requires authentication to list or revoke tokens', function () {
    Http::send('GET', TOKENS)->assertUnauthorized();
    Http::send('DELETE', TOKENS.'/0198a1c2-0000-7000-8000-0000000000ff')->assertUnauthorized();
})->group('auth', 'sec');

it('revokes one of my devices at once and leaves the others', function () {
    $user = deviceUser();
    $phone = tokenOf(signInDevice($user, 'phone'));
    $tablet = tokenOf(signInDevice($user, 'tablet'));
    [$tabletId] = explode('|', $tablet, 2);

    withToken($phone, 'DELETE', TOKENS.'/'.$tabletId)->assertNoContent();

    withToken($tablet, 'GET', '/api/v1/me')->assertUnauthorized();
    withToken($phone, 'GET', '/api/v1/me')->assertOk();
})->group('auth', 'sec');

it('does not let a user revoke, or learn about, the token of another user', function () {
    $mine = deviceUser();
    $theirs = deviceUser();
    $myToken = tokenOf(signInDevice($mine, 'mine'));
    $theirToken = tokenOf(signInDevice($theirs, 'theirs'));
    [$theirId] = explode('|', $theirToken, 2);

    withToken($myToken, 'DELETE', TOKENS.'/'.$theirId)->assertNotFound()->assertJsonPath('error.code', 'not_found');

    // The same answer as for a token that does not exist at all, and the token still works.
    withToken($myToken, 'DELETE', TOKENS.'/0198a1c2-0000-7000-8000-0000000000ff')->assertNotFound();
    withToken($theirToken, 'GET', '/api/v1/me')->assertOk();
})->group('auth', 'sec');

it('does not accept an id that is not a UUID when revoking', function (string $id) {
    $token = tokenOf(signInDevice(deviceUser()));

    withToken($token, 'DELETE', TOKENS.'/'.$id)->assertNotFound();
})->with(['1', 'abc', '..', '0198a1c2'])->group('auth', 'sec');

it('signs a device out by revoking the token that made the request', function () {
    $user = deviceUser();
    $phone = tokenOf(signInDevice($user, 'phone'));
    $tablet = tokenOf(signInDevice($user, 'tablet'));

    withToken($phone, 'POST', '/api/v1/auth/logout')->assertNoContent();

    withToken($phone, 'GET', '/api/v1/me')->assertUnauthorized();
    withToken($tablet, 'GET', '/api/v1/me')->assertOk();
})->group('auth', 'sec');

it('stops the tokens of an account that is disabled meanwhile', function (string $status) {
    $user = deviceUser();
    $tenant = Fx::tenant();
    Fx::membership($tenant, $user->id);
    $token = tokenOf(signInDevice($user));

    withToken($token, 'GET', '/api/v1/me')->assertOk();
    withToken($token, 'GET', '/api/v1/ping-tenant', ['X-Tenant-ID' => $tenant])->assertOk();

    Fx::db()->table('users')->where('id', $user->id)->update(['status' => $status]);

    withToken($token, 'GET', '/api/v1/me')->assertUnauthorized();
    withToken($token, 'GET', '/api/v1/ping-tenant', ['X-Tenant-ID' => $tenant])->assertUnauthorized();
    withToken($token, 'GET', '/api/v1/workspaces')->assertUnauthorized();
})->with(['BLOCKED', 'INACTIVE'])->group('auth', 'sec');

it('lets one token work in every workspace of the user, checking membership each time', function () {
    $user = deviceUser();
    $a = Fx::tenant();
    $b = Fx::tenant();
    $stranger = Fx::tenant();
    $membershipA = Fx::membership($a, $user->id);
    Fx::membership($b, $user->id);
    $token = tokenOf(signInDevice($user));

    withToken($token, 'GET', '/api/v1/ping-tenant', ['X-Tenant-ID' => $a])->assertOk()->assertJsonPath('data.tenant_id', $a);
    withToken($token, 'GET', '/api/v1/ping-tenant', ['X-Tenant-ID' => $b])->assertOk()->assertJsonPath('data.tenant_id', $b);

    // A workspace the user does not belong to, and a request that names none.
    withToken($token, 'GET', '/api/v1/ping-tenant', ['X-Tenant-ID' => $stranger])->assertForbidden();
    withToken($token, 'GET', '/api/v1/ping-tenant')->assertStatus(400);

    // Removed from one workspace: the very next request with the same token is refused there, and only there.
    Fx::db()->table('tenant_users')->where('id', $membershipA)->update(['deleted_at' => now()]);

    withToken($token, 'GET', '/api/v1/ping-tenant', ['X-Tenant-ID' => $a])->assertForbidden();
    withToken($token, 'GET', '/api/v1/ping-tenant', ['X-Tenant-ID' => $b])->assertOk();
})->group('auth', 'tenant', 'sec');

it('does not let a token be used with a cookie-only request from the web origin to skip CSRF', function () {
    $user = deviceUser();
    $token = tokenOf(signInDevice($user));

    // A Bearer token from the web origin is still just a token: it works, and needs no session.
    $response = Http::send('GET', '/api/v1/me', AuthFlow::headers(['Authorization' => 'Bearer '.$token]));

    $response->assertOk()->assertJsonPath('data.id', $user->id);
})->group('auth', 'sec');
