<?php

namespace App\Modules\Identity\Application\Auth;

use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Identity\Infrastructure\Services\PasswordResetThrottle;
use App\Modules\Identity\Infrastructure\Services\PasswordResetTokens;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * Starts a password reset: if the address belongs to an active account, mails a link with a one-time token.
 *
 * It never tells the caller whether the address has an account: the same thing happens in both cases from the
 * caller's side (nothing is returned), and the mail is sent after the response has gone, so the time taken does not
 * differ either.
 */
final class RequestPasswordReset
{
    public function __construct(
        private readonly PasswordResetTokens $tokens,
        private readonly PasswordResetThrottle $throttle,
    ) {}

    public function __invoke(string $email, string $ip): void
    {
        $email = Str::lower(trim($email));

        $this->throttle->ensureAddressNotLimited('request', $ip);
        $mayMail = $this->throttle->allowsMail($email, $ip);

        $user = User::query()->where('email', $email)->first();

        if ($user === null || $user->status !== 'ACTIVE' || ! $mayMail) {
            return;
        }

        $token = $this->tokens->issue($user->id);
        $link = rtrim((string) config('app.frontend_url'), '/').'/reset-password?'.http_build_query(['token' => $token, 'email' => $email]);
        $minutes = (int) config('auth.password_reset.expire_minutes');

        defer(function () use ($email, $link, $minutes): void {
            Mail::raw(
                "You asked to reset your password.\n\nOpen this link within {$minutes} minutes to choose a new one:\n{$link}\n\nIf you did not ask for this, ignore this message: your password has not changed.\n",
                fn ($message) => $message->to($email)->subject('Reset your password'),
            );
        });
    }
}
