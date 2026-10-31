<?php

use App\Shared\Exceptions\BusinessException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\getJson;

// Convention: docs/architecture/api-conventions.md. Every error is { "error": { "code", "message", "details"? } }.

it('renders errors in the unified shape', function (Closure $thrower, int $status, string $code) {
    Route::get('/api/v1/_test/error', $thrower);

    getJson('/api/v1/_test/error')
        ->assertStatus($status)
        ->assertJsonPath('error.code', $code)
        ->assertJsonStructure(['error' => ['code', 'message']]);
})->with([
    'validation' => [fn () => throw ValidationException::withMessages(['email' => 'Required.']), 422, 'validation_failed'],
    'unauthenticated' => [fn () => throw new AuthenticationException, 401, 'unauthenticated'],
    'forbidden' => [fn () => throw new AuthorizationException, 403, 'forbidden'],
    'model not found' => [fn () => throw new ModelNotFoundException, 404, 'not_found'],
    'throttled' => [fn () => throw new ThrottleRequestsException, 429, 'too_many_requests'],
    'business rule' => [fn () => throw new BusinessException('seat_limit_reached', 'No seats left.', 409), 409, 'seat_limit_reached'],
])->group('smoke');

it('lists the invalid fields under error.details.fields', function () {
    Route::get('/api/v1/_test/validation', fn () => throw ValidationException::withMessages(['email' => 'Required.']));

    getJson('/api/v1/_test/validation')
        ->assertJsonPath('error.details.fields.email.0', 'Required.');
});

it('returns 404 in the same shape for an unknown route', function () {
    getJson('/api/v1/does-not-exist')
        ->assertNotFound()
        ->assertJsonPath('error.code', 'not_found');
});

it('hides internal messages of unexpected errors outside debug mode', function () {
    config(['app.debug' => false]);
    Route::get('/api/v1/_test/boom', fn () => throw new RuntimeException('secret detail'));

    getJson('/api/v1/_test/boom')
        ->assertStatus(500)
        ->assertJsonPath('error.code', 'server_error')
        ->assertJsonMissing(['message' => 'secret detail']);
});
