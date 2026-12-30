<?php

namespace App\Modules\Identity\Application\Auth;

use App\Modules\Identity\Infrastructure\Persistence\Models\PersonalAccessToken;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\RealtimeAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The tokens of one user, and only theirs: listing and revoking never reach another user's tokens.
 */
final class ManageTokens
{
    public function __construct(private readonly AuditLogger $audit, private readonly RealtimeAccess $realtime) {}

    /**
     * The user's tokens that have not expired, newest first.
     *
     * @return Collection<int, PersonalAccessToken>
     */
    public function list(User $user): Collection
    {
        /** @var Collection<int, PersonalAccessToken> */
        return PersonalAccessToken::query()
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $user->id)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Revokes one of the user's tokens. False when the user has no such token (also when it is someone else's).
     */
    public function revoke(User $user, string $tokenId): bool
    {
        return DB::transaction(function () use ($user, $tokenId): bool {
            $revoked = PersonalAccessToken::query()
                ->where('tokenable_type', $user->getMorphClass())
                ->where('tokenable_id', $user->id)
                ->where('id', $tokenId)
                ->delete() > 0;
            if ($revoked) {
                $this->audit->record('device_token.revoked', 'personal_access_token', $tokenId, ['user_id' => $user->id]);
                $this->realtime->disconnect($user->id);
            }

            return $revoked;
        });
    }
}
