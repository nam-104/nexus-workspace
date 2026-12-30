<?php

namespace App\Modules\Identity\Application\Auth;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Identity\Infrastructure\Services\PasswordResetThrottle;
use App\Modules\Identity\Infrastructure\Services\PasswordResetTokens;
use App\Shared\Contracts\RealtimeAccess;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Support\Str;

/**
 * Sets a new password from a reset token.
 *
 * Every way the token can be wrong (no such address, someone else's token, expired, used, malformed, account not
 * active) gets the same answer. A token works once. Changing the password ends the other sessions of the user (the
 * session middleware compares the password hash each session saw with the current one).
 */
final class ResetPassword
{
    public function __construct(
        private readonly PasswordResetTokens $tokens,
        private readonly PasswordResetThrottle $throttle,
        private readonly RealtimeAccess $realtime,
    ) {}

    /**
     * @throws BusinessException invalid_reset_token (422)
     */
    public function __invoke(string $email, string $token, string $newPassword, string $ip): void
    {
        $this->throttle->ensureAddressNotLimited('reset', $ip);

        $email = Str::lower(trim($email));
        $user = User::query()->where('email', $email)->first();
        $issuedTo = $this->tokens->userIdOf($token);

        if ($user === null || $issuedTo === null || ! hash_equals($issuedTo, $user->id) || $user->status !== 'ACTIVE') {
            throw new BusinessException('invalid_reset_token', 'This password reset link is invalid or has expired.', 422);
        }

        // The model hashes with the current settings on assignment.
        $user->password_hash = $newPassword;
        // The person chose it, so an account that was made for an invitation is no longer waiting for a first password.
        $user->password_set_at = now();
        $user->save();

        $this->tokens->consume($user->id);
        $this->realtime->disconnect($user->id);
    }
}
