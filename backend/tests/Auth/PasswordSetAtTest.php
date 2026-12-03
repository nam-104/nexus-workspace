<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Identity\Infrastructure\Services\PasswordResetTokens;
use App\Shared\Contracts\UserDirectory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\Support\AuthFlow;
use Tests\Support\Http;

// Task P2-05, step 5.1: users.password_set_at says whether the person chose a password. An account made for an invitation
// has none (NULL) until its person chooses one; a reset, which is a choice, fills it. Nothing else may.

beforeEach(function () {
    AuthFlow::reset();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('leaves it empty for an account made through the user directory, and fills it for an ordinary one', function () {
    $made = app(UserDirectory::class)->register('Invited@Example.test', 'Invited Person');

    expect(User::query()->findOrFail($made['id'])->password_set_at)->toBeNull()
        ->and(User::query()->findOrFail($made['id'])->email)->toBe('invited@example.test')
        ->and(User::factory()->create()->password_set_at)->not->toBeNull()
        ->and(User::factory()->withoutPassword()->create()->password_set_at)->toBeNull();
})->group('auth');

it('fills it when a reset chooses the password of an account that had none, and keeps the password chosen', function () {
    $made = app(UserDirectory::class)->register('waiting@example.test', 'Waiting Person');
    // The clock is set first: the token lives for a while from the moment it is made.
    Carbon::setTestNow('2026-12-03 09:00:00');
    $token = app(PasswordResetTokens::class)->issue($made['id']);

    Http::send('POST', '/api/v1/auth/reset-password', [], [
        'email' => 'waiting@example.test', 'token' => $token, 'password' => 'a chosen password', 'password_confirmation' => 'a chosen password',
    ])->assertSuccessful();

    $user = User::query()->findOrFail($made['id']);
    expect($user->password_set_at)->not->toBeNull()
        ->and($user->password_set_at?->toDateTimeString())->toBe('2026-12-03 09:00:00')
        ->and(Hash::check('a chosen password', $user->password_hash))->toBeTrue();
})->group('auth', 'sec');

it('leaves it empty when a reset is refused', function () {
    $made = app(UserDirectory::class)->register('still-waiting@example.test', 'Still Waiting');

    Http::send('POST', '/api/v1/auth/reset-password', [], [
        'email' => 'still-waiting@example.test', 'token' => str_repeat('a', 64), 'password' => 'a chosen password', 'password_confirmation' => 'a chosen password',
    ])->assertStatus(422);

    expect(User::query()->findOrFail($made['id'])->password_set_at)->toBeNull();
})->group('auth', 'sec');
