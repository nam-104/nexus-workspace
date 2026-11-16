<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Support\Http;

// Task P1-07.1: the basics every response and every browser call depends on: security headers, CORS, hashing.

const SPA_ORIGIN = 'http://localhost:5173';

it('adds the security headers to every kind of response', function (string $method, string $uri, int $status) {
    $response = Http::send($method, $uri);

    $response->assertStatus($status)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer');
})->with([
    'unknown route (404)' => ['GET', '/api/v1/does-not-exist', 404],
    'unauthenticated (401)' => ['GET', '/api/v1/ping-tenant', 401],
    'wrong method (405)' => ['DELETE', '/api/v1/ping-tenant', 405],
    'outside the API' => ['GET', '/nothing-here', 404],
])->group('sec');

it('does not overwrite a security header the application set on purpose', function () {
    Route::get('/api/test/own-headers', fn () => response('x')->header('X-Frame-Options', 'SAMEORIGIN'));

    Http::send('GET', '/api/test/own-headers')->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
})->group('sec');

it('sends Strict-Transport-Security only over HTTPS', function () {
    Http::send('GET', 'https://localhost/api/v1/ping-tenant')->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    expect(Http::send('GET', 'http://localhost/api/v1/ping-tenant')->headers->has('Strict-Transport-Security'))->toBeFalse();
})->group('sec');

it('answers a preflight from the SPA origin with credentials and the headers the API reads', function () {
    $response = Http::preflight('/api/v1/ping-tenant', SPA_ORIGIN);

    $response->assertSuccessful()
        ->assertHeader('Access-Control-Allow-Origin', SPA_ORIGIN)
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
    expect(strtolower((string) $response->headers->get('Access-Control-Allow-Headers')))->toContain('x-tenant-id')
        ->and($response->headers->get('Access-Control-Allow-Origin'))->not->toBe('*');
})->group('sec');

it('gives no CORS permission to an origin that is not on the allowlist', function (string $origin) {
    $response = Http::preflight('/api/v1/ping-tenant', $origin);

    expect($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse()
        ->and($response->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();
})->with([
    'other site' => ['https://evil.example'],
    'same host, other port' => ['http://localhost:9999'],
    'allowed host as a suffix' => ['http://localhost:5173.evil.example'],
    'null origin' => ['null'],
])->group('sec');

it('lets the browser read the request id of a cross-origin answer', function () {
    $response = Http::send('GET', '/api/v1/ping-tenant', ['Origin' => SPA_ORIGIN]);

    expect((string) $response->headers->get('Access-Control-Expose-Headers'))->toContain('X-Request-ID');
})->group('sec');

it('lets the browser read how long to wait after a rate-limited cross-origin answer', function () {
    $response = Http::send('GET', '/api/v1/ping-tenant', ['Origin' => SPA_ORIGIN]);

    expect((string) $response->headers->get('Access-Control-Expose-Headers'))->toContain('Retry-After');
})->group('sec');

it('hashes passwords with Argon2id by default, and only that', function () {
    $hash = Hash::make('correct horse battery staple');

    expect(Hash::getDefaultDriver())->toBe('argon2id')
        ->and(password_get_info($hash)['algoName'])->toBe('argon2id')
        ->and(Hash::check('correct horse battery staple', $hash))->toBeTrue()
        ->and(Hash::check('another password', $hash))->toBeFalse()
        // An old bcrypt hash is recognised as needing a new hash (and is refused by verify).
        ->and(Hash::needsRehash(password_hash('x', PASSWORD_BCRYPT)))->toBeTrue()
        ->and(Hash::needsRehash($hash))->toBeFalse();
})->group('sec', 'auth');

it('stores a user password as an Argon2id hash through the model cast', function () {
    $user = new User;
    $user->password_hash = 'a long enough password';

    expect(password_get_info((string) $user->getAttributes()['password_hash'])['algoName'])->toBe('argon2id');
})->group('sec', 'auth');

it('keeps the production Argon2id cost in the configuration, below the cheaper cost used only in tests', function () {
    $source = (string) file_get_contents(config_path('hashing.php'));

    expect($source)->toContain("env('ARGON_MEMORY', 65536)")
        ->and($source)->toContain("env('ARGON_TIME', 4)")
        ->and($source)->toContain("env('HASH_DRIVER', 'argon2id')");
})->group('sec', 'auth');
