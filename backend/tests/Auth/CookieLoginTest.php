<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\Support\AuthFlow;
use Tests\Support\CountingHasher;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-07.2: cookie sign-in, sign-out and /me for the web application (Sanctum SPA), on the migrated schema.

beforeEach(function () {
    AuthFlow::reset();
});

function userWithPassword(string $password = 'password', string $status = 'ACTIVE'): User
{
    return User::factory()->state(['password_hash' => $password, 'status' => $status])->create();
}

/** True when no key anywhere in the array looks like a password. */
function hasNoPasswordKey(mixed $data): bool
{
    if (! is_array($data)) {
        return true;
    }

    foreach ($data as $key => $value) {
        if (is_string($key) && str_contains(strtolower($key), 'password')) {
            return false;
        }

        if (! hasNoPasswordKey($value)) {
            return false;
        }
    }

    return true;
}

it('signs in with the right credentials and returns the user without any password', function () {
    $user = userWithPassword();

    $response = AuthFlow::login($user);

    $response->assertOk()->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.email', $user->email);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(hasNoPasswordKey($response->json()))->toBeTrue()
        ->and(json_encode($response->json()))->not->toContain('$argon2');
})->group('auth', 'sec');

it('sets a session cookie that scripts cannot read, with SameSite and no shared domain', function () {
    AuthFlow::login(userWithPassword());

    $cookies = [];
    // Headers of the sign-in response itself (the jar keeps only values).
    $login = AuthFlow::send('GET', '/api/v1/me');
    foreach ($login->baseResponse->headers->getCookies() as $cookie) {
        $cookies[$cookie->getName()] = $cookie;
    }
    // The cookie is re-issued on every request of a session, so /me carries it.
    $session = $cookies[AuthFlow::sessionCookieName()] ?? null;

    expect($session)->not->toBeNull()
        ->and($session?->isHttpOnly())->toBeTrue()
        ->and($session?->getSameSite())->toBe('lax')
        ->and($session?->getPath())->toBe('/')
        ->and($session?->getDomain())->toBeNull();
})->group('auth', 'sec');

it('marks the session cookie Secure when configured, as it is in production', function () {
    config(['session.secure' => true]);
    $user = userWithPassword();

    $response = Http::send('GET', 'https://localhost/sanctum/csrf-cookie', AuthFlow::headers());
    $session = collect($response->baseResponse->headers->getCookies())->first(fn ($c) => $c->getName() === AuthFlow::sessionCookieName());

    expect($session?->isSecure())->toBeTrue();
})->group('auth', 'sec');

it('gives a new session id when signing in, so an id known before sign-in is worthless', function () {
    $user = userWithPassword();
    AuthFlow::csrfCookie();
    $before = AuthFlow::sessionCookie();

    AuthFlow::login($user)->assertOk();

    expect($before)->not->toBeNull()
        ->and(AuthFlow::sessionCookie())->not->toBeNull()
        ->and(AuthFlow::sessionCookie())->not->toBe($before);

    // The old id no longer leads to a signed-in session.
    AuthFlow::$jar[AuthFlow::sessionCookieName()] = (string) $before;
    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized();
})->group('auth', 'sec');

it('answers /me for a signed-in session and 401 otherwise', function () {
    $user = userWithPassword();

    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');

    AuthFlow::login($user)->assertOk();

    $me = AuthFlow::send('GET', '/api/v1/me');
    $me->assertOk()->assertJsonPath('data.email', $user->email)->assertJsonPath('data.full_name', $user->full_name);
    expect(hasNoPasswordKey($me->json()))->toBeTrue();
})->group('auth', 'sec');

it('ends the session when signing out', function () {
    AuthFlow::login(userWithPassword())->assertOk();
    $signedIn = AuthFlow::$jar;
    $sessionId = AuthFlow::sessionId();
    expect(app('session.store')->getHandler()->read($sessionId))->not->toBe('');

    AuthFlow::send('POST', '/api/v1/auth/logout')->assertNoContent();

    // The stored session itself is gone, not only the sign-in inside it.
    expect(app('session.store')->getHandler()->read($sessionId))->toBe('');
    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized();

    // The cookie the browser had while signed in leads nowhere any more.
    AuthFlow::$jar = $signedIn;
    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized();
})->group('auth', 'sec');

it('refuses sign-out of nobody', function () {
    AuthFlow::send('POST', '/api/v1/auth/logout')->assertUnauthorized();
})->group('auth');

it('answers a wrong password and an unknown e-mail identically, and still checks a password for the unknown one', function () {
    $user = userWithPassword();
    $wrong = AuthFlow::login($user, 'not the password');

    AuthFlow::reset();
    $hasher = new CountingHasher(app());
    Hash::swap($hasher);
    $unknown = AuthFlow::login('nobody@example.test', 'whatever it is');

    $wrong->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');
    $unknown->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');
    expect($unknown->json())->toBe($wrong->json())
        ->and($hasher->checks)->toBe(1);
})->group('auth', 'sec');

it('treats the e-mail case-insensitively and ignores surrounding spaces', function () {
    $user = userWithPassword();

    AuthFlow::login('  '.strtoupper($user->email).' ')->assertOk()->assertJsonPath('data.id', $user->id);
})->group('auth');

it('refuses a disabled account after the right password, and says nothing special after a wrong one', function (string $status) {
    $user = userWithPassword('password', $status);

    AuthFlow::login($user, 'wrong password')->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');

    AuthFlow::reset();
    AuthFlow::login($user)->assertForbidden()->assertJsonPath('error.code', 'account_disabled');
    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized();
})->with(['BLOCKED', 'INACTIVE'])->group('auth', 'sec');

it('refuses the next request of a session whose account was disabled meanwhile', function (string $status) {
    $user = userWithPassword();
    AuthFlow::login($user)->assertOk();
    AuthFlow::send('GET', '/api/v1/me')->assertOk();

    Fx::db()->table('users')->where('id', $user->id)->update(['status' => $status]);

    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized();
})->with(['BLOCKED', 'INACTIVE'])->group('auth', 'sec');

it('lets the tenant kernel see the user of the cookie session', function () {
    $user = userWithPassword();
    $tenant = Fx::tenant();
    Fx::membership($tenant, $user->id);
    AuthFlow::login($user)->assertOk();

    AuthFlow::send('GET', '/api/v1/ping-tenant', headers: ['X-Tenant-ID' => $tenant])
        ->assertOk()->assertJsonPath('data.tenant_id', $tenant);

    // Not a member of another tenant, still signed in.
    AuthFlow::send('GET', '/api/v1/ping-tenant', headers: ['X-Tenant-ID' => Fx::tenant()])->assertForbidden();

    Fx::db()->table('users')->where('id', $user->id)->update(['status' => 'BLOCKED']);
    AuthFlow::send('GET', '/api/v1/ping-tenant', headers: ['X-Tenant-ID' => $tenant])->assertUnauthorized();
})->group('auth', 'tenant', 'sec');

it('only signs in through the web application', function (array $headers) {
    $user = userWithPassword();

    $response = Http::send('POST', '/api/v1/auth/login', $headers, ['email' => $user->email, 'password' => 'password']);

    $response->assertForbidden()->assertJsonPath('error.code', 'stateful_origin_required');
})->with([
    'no origin (a script)' => [[]],
    'other origin' => [['Origin' => 'https://evil.example', 'Referer' => 'https://evil.example/']],
])->group('auth', 'sec');

it('validates the sign-in input', function (array $body) {
    AuthFlow::csrfCookie();

    AuthFlow::send('POST', '/api/v1/auth/login', $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->with([
    'nothing' => [[]],
    'no password' => [['email' => 'a@example.test']],
    'no email' => [['password' => 'x']],
    'not an e-mail' => [['email' => 'nobody', 'password' => 'x']],
    'array instead of a string' => [['email' => ['a@example.test'], 'password' => 'x']],
    'huge password' => [['email' => 'a@example.test', 'password' => str_repeat('a', 1025)]],
])->group('auth', 'sec');

// CSRF

it('rejects a state-changing request without a valid CSRF token', function () {
    $user = userWithPassword();
    AuthFlow::enforceCsrf();
    AuthFlow::csrfCookie();

    $missing = AuthFlow::send('POST', '/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'], withCsrf: false);
    $wrong = AuthFlow::send('POST', '/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'], ['X-XSRF-TOKEN' => 'not-the-token'], withCsrf: false);

    expect($missing->getStatusCode())->toBe(419)
        ->and($wrong->getStatusCode())->toBe(419);
    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized();
})->group('auth', 'sec');

it('accepts the sign-in once the CSRF token from the cookie is sent back', function () {
    $user = userWithPassword();
    AuthFlow::enforceCsrf();
    AuthFlow::csrfCookie();

    AuthFlow::send('POST', '/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    AuthFlow::send('GET', '/api/v1/me')->assertOk();
})->group('auth', 'sec');

it('also protects sign-out with the CSRF token', function () {
    $user = userWithPassword();
    AuthFlow::enforceCsrf();
    AuthFlow::csrfCookie();
    AuthFlow::send('POST', '/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();

    expect(AuthFlow::send('POST', '/api/v1/auth/logout', withCsrf: false)->getStatusCode())->toBe(419);
    AuthFlow::send('GET', '/api/v1/me')->assertOk();

    AuthFlow::send('POST', '/api/v1/auth/logout')->assertNoContent();
})->group('auth', 'sec');

// Rate limit

it('answers 429 with Retry-After after too many failures for one account from one address', function () {
    $user = userWithPassword();
    config(['auth.login_throttle.per_account_and_ip' => 3]);

    foreach (range(1, 3) as $attempt) {
        AuthFlow::login($user, 'wrong '.$attempt)->assertStatus(422);
    }

    $blocked = AuthFlow::login($user, 'wrong again');
    $blocked->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
    expect((int) $blocked->headers->get('Retry-After'))->toBeGreaterThan(0);

    // While locked out even the right password is not tried.
    AuthFlow::login($user)->assertStatus(429);
    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized();
})->group('auth', 'sec');

it('does not let someone elsewhere lock an account out', function () {
    $user = userWithPassword();
    config(['auth.login_throttle.per_account_and_ip' => 2]);

    foreach (range(1, 3) as $attempt) {
        AuthFlow::login($user, 'wrong '.$attempt, ['REMOTE_ADDR' => '203.0.113.9']);
    }
    AuthFlow::reset();

    AuthFlow::login($user, 'password', ['REMOTE_ADDR' => '198.51.100.7'])->assertOk();
})->group('auth', 'sec');

it('limits one address that tries many accounts', function () {
    config(['auth.login_throttle.per_ip' => 3]);

    foreach (range(1, 3) as $n) {
        AuthFlow::login("nobody{$n}@example.test", 'x', ['REMOTE_ADDR' => '203.0.113.20'])->assertStatus(422);
    }

    AuthFlow::login('nobody4@example.test', 'x', ['REMOTE_ADDR' => '203.0.113.20'])->assertStatus(429);
    AuthFlow::login('nobody5@example.test', 'x', ['REMOTE_ADDR' => '203.0.113.21'])->assertStatus(422);
})->group('auth', 'sec');

it('clears the counter of an account after a successful sign-in', function () {
    $user = userWithPassword();
    config(['auth.login_throttle.per_account_and_ip' => 3]);

    foreach (range(1, 2) as $attempt) {
        AuthFlow::login($user, 'wrong '.$attempt)->assertStatus(422);
    }
    AuthFlow::login($user)->assertOk();
    AuthFlow::reset();

    foreach (range(1, 2) as $attempt) {
        AuthFlow::login($user, 'wrong '.$attempt)->assertStatus(422);
    }
})->group('auth', 'sec');

// Password hashes

it('upgrades an Argon2id hash that uses older settings when the user signs in', function () {
    $user = userWithPassword();
    $weak = password_hash('password', PASSWORD_ARGON2ID, ['memory_cost' => 512, 'time_cost' => 1, 'threads' => 1]);
    Fx::db()->table('users')->where('id', $user->id)->update(['password_hash' => $weak]);
    expect(Hash::needsRehash($weak))->toBeTrue();

    AuthFlow::login($user)->assertOk();

    $stored = (string) Fx::db()->table('users')->where('id', $user->id)->value('password_hash');
    expect($stored)->not->toBe($weak)
        ->and(Hash::needsRehash($stored))->toBeFalse()
        ->and(Hash::check('password', $stored))->toBeTrue();
})->group('auth', 'sec');

it('does not accept a hash made with another algorithm, and does not crash on it', function () {
    $user = userWithPassword();
    Fx::db()->table('users')->where('id', $user->id)->update(['password_hash' => password_hash('password', PASSWORD_BCRYPT)]);

    AuthFlow::login($user)->assertStatus(422)->assertJsonPath('error.code', 'invalid_credentials');
})->group('auth', 'sec');
