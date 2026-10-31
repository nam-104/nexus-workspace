<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\Mailbox;
use Tests\Support\SchemaFixtures as Fx;

// Task P1-07.3: forgot and reset password, on the migrated schema with the array mailer and cache.

const FORGOT = '/api/v1/auth/forgot-password';
const RESET = '/api/v1/auth/reset-password';
const NEW_PASSWORD = 'a brand new password';

beforeEach(function () {
    AuthFlow::reset();
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Asks for a reset as any client may (no session needed).
 *
 * @param  array<string, string>  $server
 * @return TestResponse<Response>
 */
function askReset(string $email, array $server = []): TestResponse
{
    return Http::send('POST', FORGOT, [], ['email' => $email], server: $server);
}

/**
 * @param  array<string, string>  $server
 * @return TestResponse<Response>
 */
function doReset(string $email, string $token, string $password = NEW_PASSWORD, ?string $confirmation = null, array $server = []): TestResponse
{
    return Http::send('POST', RESET, [], ['email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $confirmation ?? $password], server: $server);
}

function accountWith(string $status = 'ACTIVE'): User
{
    return User::factory()->state(['password_hash' => 'the old password', 'status' => $status])->create();
}

it('mails a link to an active account and answers 202', function () {
    $user = accountWith();

    askReset($user->email)->assertStatus(202)->assertJsonPath('message', 'If the address belongs to an account, a reset link has been sent.');

    $mails = Mailbox::sent();
    expect($mails)->toHaveCount(1)
        ->and(Mailbox::recipient($mails[0]))->toBe($user->email)
        ->and(Mailbox::body($mails[0]))->toContain(config('app.frontend_url').'/reset-password?token=')
        ->and(Mailbox::body($mails[0]))->toContain('email='.rawurlencode($user->email))
        ->and(Mailbox::body($mails[0]))->toContain('30 minutes');
})->group('auth', 'sec');

it('answers the same for an address without an account, and sends nothing', function () {
    $user = accountWith();
    $known = askReset($user->email);
    $unknown = askReset('nobody@example.test');

    expect($unknown->getStatusCode())->toBe($known->getStatusCode())
        ->and($unknown->json())->toBe($known->json())
        ->and(Mailbox::sent())->toHaveCount(1);
})->group('auth', 'sec');

it('sends nothing for an account that is not active, and answers the same', function (string $status) {
    $user = accountWith($status);

    askReset($user->email)->assertStatus(202);

    expect(Mailbox::sent())->toBe([]);
})->with(['BLOCKED', 'INACTIVE'])->group('auth', 'sec');

it('treats the address case-insensitively', function () {
    $user = accountWith();

    askReset(strtoupper($user->email))->assertStatus(202);

    expect(Mailbox::sent())->toHaveCount(1);
})->group('auth');

it('validates the e-mail of a reset request', function (array $body) {
    Http::send('POST', FORGOT, [], $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->with([
    'nothing' => [[]],
    'not an e-mail' => [['email' => 'nobody']],
    'an array' => [['email' => ['a@example.test']]],
])->group('auth', 'sec');

it('stops mailing one address from one place after a few requests, without saying so', function () {
    $user = accountWith();
    config(['auth.password_reset.per_account_and_ip' => 2]);

    foreach (range(1, 4) as $n) {
        askReset($user->email)->assertStatus(202);
    }

    // The fourth looks the same to the caller, but only two mails went out.
    expect(Mailbox::sent())->toHaveCount(2);
})->group('auth', 'sec');

it('refuses an address that asks too often with 429 and Retry-After', function () {
    config(['auth.password_reset.per_ip' => 3]);

    foreach (range(1, 3) as $n) {
        askReset("nobody{$n}@example.test", ['REMOTE_ADDR' => '203.0.113.50'])->assertStatus(202);
    }

    $blocked = askReset('nobody4@example.test', ['REMOTE_ADDR' => '203.0.113.50']);
    $blocked->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
    expect((int) $blocked->headers->get('Retry-After'))->toBeGreaterThan(0);

    askReset('nobody5@example.test', ['REMOTE_ADDR' => '203.0.113.51'])->assertStatus(202);
})->group('auth', 'sec');

it('sets a new password with the token, once', function () {
    $user = accountWith();
    askReset($user->email);
    $token = Mailbox::onlyToken();

    doReset($user->email, $token)->assertNoContent();

    $stored = (string) Fx::db()->table('users')->where('id', $user->id)->value('password_hash');
    expect(password_get_info($stored)['algoName'])->toBe('argon2id')
        ->and(Hash::check(NEW_PASSWORD, $stored))->toBeTrue()
        ->and(Hash::check('the old password', $stored))->toBeFalse();

    // The new password signs in, the old one does not, and the token is spent.
    AuthFlow::login($user->email, NEW_PASSWORD)->assertOk();
    AuthFlow::reset();
    AuthFlow::login($user->email, 'the old password')->assertStatus(422);
    doReset($user->email, $token, 'yet another long password')->assertStatus(422)->assertJsonPath('error.code', 'invalid_reset_token');
})->group('auth', 'sec');

it('does not sign anyone in by resetting', function () {
    $user = accountWith();
    askReset($user->email);

    $response = doReset($user->email, Mailbox::onlyToken());

    expect(Http::cookiesOf($response))->not->toHaveKey(AuthFlow::sessionCookieName());
    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized();
})->group('auth', 'sec');

it('gives every wrong token the same answer', function (string $case) {
    $user = accountWith();
    $other = accountWith();
    askReset($user->email);
    $token = Mailbox::onlyToken();

    [$email, $sent] = match ($case) {
        'wrong token' => [$user->email, str_repeat('0', 64)],
        'malformed token' => [$user->email, 'not-a-token'],
        'uppercase token' => [$user->email, strtoupper($token)],
        'token of another account' => [$other->email, $token],
        'unknown address' => ['nobody@example.test', $token],
        default => throw new LogicException($case),
    };

    $response = doReset($email, $sent);

    $response->assertStatus(422)->assertJsonPath('error.code', 'invalid_reset_token');
    expect($response->json('error.message'))->toBe('This password reset link is invalid or has expired.')
        // The right token still works afterwards: a wrong attempt does not spend it.
        ->and(doReset($user->email, $token)->getStatusCode())->toBe(204);
})->with(['wrong token', 'malformed token', 'uppercase token', 'token of another account', 'unknown address'])->group('auth', 'sec');

it('refuses an expired token', function () {
    $user = accountWith();
    askReset($user->email);
    $token = Mailbox::onlyToken();

    Carbon::setTestNow(now()->addMinutes(31));

    doReset($user->email, $token)->assertStatus(422)->assertJsonPath('error.code', 'invalid_reset_token');
})->group('auth', 'sec');

it('accepts a token just before it expires', function () {
    $user = accountWith();
    askReset($user->email);
    $token = Mailbox::onlyToken();

    Carbon::setTestNow(now()->addMinutes(29));

    doReset($user->email, $token)->assertNoContent();
})->group('auth');

it('refuses a token for an account that was disabled after asking', function () {
    $user = accountWith();
    askReset($user->email);
    $token = Mailbox::onlyToken();
    Fx::db()->table('users')->where('id', $user->id)->update(['status' => 'BLOCKED']);

    doReset($user->email, $token)->assertStatus(422)->assertJsonPath('error.code', 'invalid_reset_token');
})->group('auth', 'sec');

it('replaces the earlier token when a new one is asked for', function () {
    $user = accountWith();
    askReset($user->email);
    $first = Mailbox::onlyToken();
    askReset($user->email);

    $mails = Mailbox::sent();
    $second = Mailbox::token(Mailbox::body($mails[1]));

    expect($second)->not->toBe($first);
    doReset($user->email, $first)->assertStatus(422);
    doReset($user->email, $second)->assertNoContent();
})->group('auth', 'sec');

it('keeps only a hash of the token in the cache', function () {
    $user = accountWith();
    askReset($user->email);
    $token = Mailbox::onlyToken();

    $store = app('cache')->store()->getStore();
    $property = new ReflectionProperty($store, 'storage');
    $property->setAccessible(true);
    $dump = json_encode($property->getValue($store));

    expect($dump)->not->toContain($token)
        ->and($dump)->toContain('pwd_reset:'.hash('sha256', $token));
})->group('auth', 'sec');

it('ends the other sessions of the account when the password changes', function () {
    $user = accountWith();
    $other = accountWith();

    AuthFlow::login($user->email, 'the old password')->assertOk();
    AuthFlow::send('GET', '/api/v1/me')->assertOk();
    $browser = AuthFlow::$jar;

    AuthFlow::reset();
    AuthFlow::login($other->email, 'the old password')->assertOk();
    $otherBrowser = AuthFlow::$jar;

    askReset($user->email);
    doReset($user->email, Mailbox::onlyToken())->assertNoContent();

    AuthFlow::$jar = $browser;
    AuthFlow::send('GET', '/api/v1/me')->assertUnauthorized();

    // Someone else's session is untouched.
    AuthFlow::$jar = $otherBrowser;
    AuthFlow::send('GET', '/api/v1/me')->assertOk();
})->group('auth', 'sec');

it('checks the new password before it uses the token', function (string $password, ?string $confirmation) {
    $user = accountWith();
    askReset($user->email);
    $token = Mailbox::onlyToken();

    doReset($user->email, $token, $password, $confirmation)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    // The token was not spent by the rejected attempt.
    doReset($user->email, $token)->assertNoContent();
})->with([
    'too short' => ['short pass', null],
    'confirmation differs' => [NEW_PASSWORD, 'something else entirely'],
    'too long' => [str_repeat('a', 1025), null],
])->group('auth', 'sec');

it('limits how often reset tokens are tried from one address', function () {
    config(['auth.password_reset.per_ip' => 3]);
    $user = accountWith();

    foreach (range(1, 3) as $n) {
        doReset($user->email, str_repeat('1', 64), NEW_PASSWORD, null, ['REMOTE_ADDR' => '203.0.113.60'])->assertStatus(422);
    }

    doReset($user->email, str_repeat('1', 64), NEW_PASSWORD, null, ['REMOTE_ADDR' => '203.0.113.60'])->assertStatus(429);
})->group('auth', 'sec');

it('is protected by CSRF when called from the web application, and open to other clients', function () {
    $user = accountWith();
    AuthFlow::enforceCsrf();
    AuthFlow::csrfCookie();

    expect(AuthFlow::send('POST', FORGOT, ['email' => $user->email], withCsrf: false)->getStatusCode())->toBe(419);
    AuthFlow::send('POST', FORGOT, ['email' => $user->email])->assertStatus(202);

    // A client that is not the web application has no session and so no CSRF token to send.
    Http::send('POST', FORGOT, [], ['email' => $user->email])->assertStatus(202);
})->group('auth', 'sec');
