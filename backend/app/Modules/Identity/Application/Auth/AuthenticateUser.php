<?php

namespace App\Modules\Identity\Application\Auth;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Identity\Infrastructure\Services\LoginThrottle;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Checks an e-mail and password and returns the user, or says why not.
 *
 * - Unknown e-mail and wrong password give the same answer and take the same time (a password check always runs),
 *   so the response does not reveal which e-mail addresses exist.
 * - A disabled account is reported only after the right password was given, so that is not a way to probe either.
 * - Failures are rate limited; a success clears the counter and upgrades an old password hash.
 */
final class AuthenticateUser
{
    private static ?string $decoyHash = null;

    public function __construct(private readonly LoginThrottle $throttle) {}

    /**
     * @throws BusinessException invalid_credentials (422) or account_disabled (403)
     */
    public function __invoke(string $email, string $password, string $ip): User
    {
        $email = Str::lower(trim($email));
        $this->throttle->ensureNotLimited($email, $ip);

        $user = User::query()->where('email', $email)->first();

        if (! $this->passwordMatches($user, $password)) {
            $this->throttle->hit($email, $ip);

            throw new BusinessException('invalid_credentials', 'These credentials do not match our records.', 422);
        }

        if ($user === null || $user->status !== 'ACTIVE') {
            throw new BusinessException('account_disabled', 'This account is not active.', 403);
        }

        $this->throttle->clear($email, $ip);

        if (Hash::needsRehash($user->password_hash)) {
            // The model hashes with the current settings on assignment.
            $user->password_hash = $password;
            $user->save();
        }

        return $user;
    }

    private function passwordMatches(?User $user, string $password): bool
    {
        // Without a user a decoy hash is checked, so unknown addresses cost the same time.
        $hash = $user !== null ? $user->password_hash : self::decoyHash();

        try {
            $matches = Hash::check($password, $hash);
        } catch (RuntimeException) {
            // A stored hash that does not use the configured algorithm cannot be checked: treat as a mismatch.
            return false;
        }

        return $matches && $user !== null;
    }

    private static function decoyHash(): string
    {
        return self::$decoyHash ??= Hash::make(Str::random(32));
    }
}
