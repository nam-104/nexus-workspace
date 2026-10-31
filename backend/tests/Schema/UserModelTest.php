<?php

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// Task P1-04: the User model signs in with the password_hash column, never exposes it, and cannot be mass assigned.

it('stores a hash of the password, never the password', function () {
    $user = User::factory()->create(['password_hash' => 'correct horse']);

    $stored = (string) DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->value('password_hash');

    expect($stored)->not->toBe('correct horse')
        ->and(Hash::check('correct horse', $stored))->toBeTrue()
        ->and(Hash::check('wrong', $stored))->toBeFalse();
})->group('auth', 'sec');

it('uses password_hash as the authentication password', function () {
    $user = User::factory()->create();

    expect($user->getAuthPasswordName())->toBe('password_hash')
        ->and(Hash::check('password', $user->getAuthPassword()))->toBeTrue()
        ->and($user->getRememberTokenName())->toBe('')
        ->and($user->getRememberToken())->toBeNull();
})->group('auth');

it('is the user model of the authentication configuration and validates credentials', function () {
    $user = User::factory()->create(['email' => 'nam@example.test']);

    expect(config('auth.providers.users.model'))->toBe(User::class)
        ->and(Auth::validate(['email' => 'nam@example.test', 'password' => 'password']))->toBeTrue()
        ->and(Auth::validate(['email' => 'nam@example.test', 'password' => 'not-it']))->toBeFalse()
        ->and(Auth::validate(['email' => 'nobody@example.test', 'password' => 'password']))->toBeFalse();

    expect($user->exists)->toBeTrue();
})->group('auth');

it('never serializes the password hash', function () {
    $user = User::factory()->create();

    expect($user->toArray())->not->toHaveKey('password_hash')
        ->and($user->toJson())->not->toContain('password_hash');
})->group('auth', 'sec');

it('does not accept status or password through mass assignment', function () {
    $user = new User(['email' => 'x@example.test', 'full_name' => 'X', 'status' => 'ACTIVE', 'password_hash' => 'x']);

    expect($user->email)->toBe('x@example.test')
        ->and($user->status)->toBeNull()
        ->and($user->password_hash)->toBeNull();
})->group('auth', 'sec');
