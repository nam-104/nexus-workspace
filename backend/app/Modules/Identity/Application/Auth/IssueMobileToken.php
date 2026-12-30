<?php

namespace App\Modules\Identity\Application\Auth;

use App\Modules\Identity\Infrastructure\Persistence\Models\PersonalAccessToken;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\RealtimeAccess;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Signs a user in for a device that cannot use the cookie session (a mobile app) and hands out a Bearer token.
 *
 * The credentials go through AuthenticateUser, so the same protections apply as for the web sign-in: failures are
 * rate limited and look the same whatever is wrong, and a disabled account is refused. The token belongs to the
 * person, not to a workspace: the workspace is chosen with X-Tenant-ID on each request. It expires, one device has one
 * token (signing in again on a device replaces its token), and one user can hold only a limited number of tokens.
 */
final class IssueMobileToken
{
    public function __construct(
        private readonly AuthenticateUser $authenticate,
        private readonly AuditLogger $audit,
        private readonly RealtimeAccess $realtime,
    ) {}

    /**
     * @throws BusinessException invalid_credentials (422), account_disabled (403) or token_limit_reached (409)
     */
    public function __invoke(string $email, string $password, string $deviceName, string $ip): IssuedToken
    {
        $user = ($this->authenticate)($email, $password, $ip);
        $deviceName = trim($deviceName);

        // Expired tokens are useless and must not count against the limit; the same device starts over.
        $user->tokens()->where('expires_at', '<', now())->delete();
        if ($user->tokens()->where('name', $deviceName)->delete() > 0) {
            $this->realtime->disconnect($user->id);
        }

        if ($user->tokens()->count() >= (int) config('sanctum.max_tokens_per_user')) {
            throw new BusinessException('token_limit_reached', 'This account is signed in on too many devices. Sign out of one first.', 409);
        }

        $new = DB::transaction(function () use ($user, $deviceName) {
            $new = $user->createToken($deviceName, ['*'], now()->addMinutes((int) config('sanctum.expiration')));
            // A device token belongs to the person, not to a workspace: the entry has no tenant.
            $this->audit->record('device_token.created', 'personal_access_token', (string) $new->accessToken->getKey(), newValues: [
                'user_id' => $user->id, 'name' => $deviceName,
            ]);

            return $new;
        });
        $token = $new->accessToken;

        if (! $token instanceof PersonalAccessToken) {
            throw new LogicException('Sanctum is not using the application token model.');
        }

        return new IssuedToken((string) $token->getKey(), $token->name, $new->plainTextToken, $token->expires_at);
    }
}
