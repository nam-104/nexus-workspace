<?php

namespace App\Modules\Tenant\Application\Integration;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Shared\Contracts\AuditLogger;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The integration tokens of the current workspace. Row-level security already hides every other workspace's tokens;
 * the relation limits the query to this tenant as well.
 */
final class ManageIntegrationTokens
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return list<array{id: string, name: string, abilities: list<string>, last_used_at: string|null, expires_at: string|null, created_at: string|null, created_by_user_id: string|null}>
     */
    public function list(string $tenantId): array
    {
        $rows = [];

        foreach (Tenant::query()->findOrFail($tenantId)->tokens()->orderByDesc('created_at')->get() as $token) {
            $rows[] = [
                'id' => (string) $token->getKey(),
                'name' => (string) $token->getAttribute('name'),
                'abilities' => array_values(array_map('strval', (array) $token->getAttribute('abilities'))),
                'last_used_at' => $this->iso($token->getAttribute('last_used_at')),
                'expires_at' => $this->iso($token->getAttribute('expires_at')),
                'created_at' => $this->iso($token->getAttribute('created_at')),
                'created_by_user_id' => is_string($by = $token->getAttribute('created_by_user_id')) ? $by : null,
            ];
        }

        return $rows;
    }

    /**
     * Revokes a token of this workspace. False when the workspace has no such token.
     */
    public function revoke(string $tenantId, string $tokenId): bool
    {
        return DB::transaction(function () use ($tenantId, $tokenId): bool {
            $token = Tenant::query()->findOrFail($tenantId)->tokens()->whereKey($tokenId)->first();
            if ($token === null) {
                return false;
            }

            $token->delete();
            $this->audit->record('integration_token.revoked', 'personal_access_token', $tokenId, ['name' => $token->getAttribute('name')]);

            return true;
        });
    }

    private function iso(mixed $date): ?string
    {
        return $date instanceof DateTimeInterface ? $date->format(DateTimeInterface::ATOM) : null;
    }
}
