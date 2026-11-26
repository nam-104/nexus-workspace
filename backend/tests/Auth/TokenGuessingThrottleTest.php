<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;

// Task P1-16 (step 16.4): a Bearer token that is refused counts against the address that sent it; past the limit the
// address is answered 429 until the window ends. Only refused tokens count (ThrottleTokenGuessing).

const GUESS_LIMIT = 3;

beforeEach(function () {
    config(['auth.token_throttle.per_ip' => GUESS_LIMIT, 'auth.token_throttle.decay_seconds' => 60]);
});

/** @return array<string, string> the headers of a request that carries the given token */
function guessHeaders(string $token): array
{
    return ['Authorization' => 'Bearer '.$token];
}

/**
 * Sends a request that carries a token nobody has, from an address.
 *
 * @return TestResponse<Response>
 */
function guess(string $ip = '203.0.113.7'): TestResponse
{
    return Http::send('GET', '/api/v1/me', guessHeaders('0198a1c2-0000-7000-8000-0000000000ff|'.str_repeat('a', 40)), server: ['REMOTE_ADDR' => $ip]);
}

/** A person of a workspace and the token of their phone. */
function guessPerson(): User
{
    return ScopeFixtures::person(Fx::tenant(), null, []);
}

it('answers 429 with Retry-After after too many refused tokens from one address', function () {
    foreach (range(1, GUESS_LIMIT) as $_) {
        guess()->assertUnauthorized();
    }

    $blocked = guess();

    $blocked->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
    expect((int) $blocked->headers->get('Retry-After'))->toBeBetween(1, 60);
})->group('sec', 'auth');

it('refuses even a valid token from the address while it is blocked, and accepts it from another address', function () {
    $user = guessPerson();
    $valid = ScopeFixtures::token($user);
    foreach (range(1, GUESS_LIMIT) as $_) {
        guess('203.0.113.8');
    }

    Http::send('GET', '/api/v1/me', ['Authorization' => 'Bearer '.$valid], server: ['REMOTE_ADDR' => '203.0.113.8'])->assertStatus(429);
    Http::send('GET', '/api/v1/me', ['Authorization' => 'Bearer '.$valid], server: ['REMOTE_ADDR' => '198.51.100.8'])->assertOk();
    guess('198.51.100.9')->assertUnauthorized();
})->group('sec', 'auth');

it('counts only refused tokens: valid tokens and requests without a token never block an address', function () {
    $valid = ScopeFixtures::token(guessPerson());

    foreach (range(1, GUESS_LIMIT * 3) as $_) {
        Http::send('GET', '/api/v1/me', ['Authorization' => 'Bearer '.$valid], server: ['REMOTE_ADDR' => '203.0.113.9'])->assertOk();
        Http::send('GET', '/api/v1/me', [], server: ['REMOTE_ADDR' => '203.0.113.9'])->assertUnauthorized();
    }

    guess('203.0.113.9')->assertUnauthorized();
})->group('sec', 'auth');

it('lets the address try again when the window is over', function () {
    foreach (range(1, GUESS_LIMIT) as $_) {
        guess();
    }
    guess()->assertStatus(429);

    Carbon::setTestNow(Carbon::now()->addSeconds(61));

    guess()->assertUnauthorized();
})->group('sec', 'auth')->after(fn () => Carbon::setTestNow());

it('leaves one audit entry when the limit is reached, not one for each refused request after it', function () {
    $count = fn () => Fx::db()->table('audit_logs')->where('action', 'auth.token_lockout')->count();
    $before = $count();

    foreach (range(1, GUESS_LIMIT + 5) as $_) {
        guess();
    }

    expect($count() - $before)->toBe(1);
})->group('sec', 'auth');
