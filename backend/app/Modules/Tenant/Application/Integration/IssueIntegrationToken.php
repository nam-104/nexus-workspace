<?php

namespace App\Modules\Tenant\Application\Integration;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Makes an integration token for the current workspace.
 *
 * The token belongs to the tenant, not to the person who asked for it: it keeps working when that person leaves, as
 * long as the workspace is active. The tenant is the one of the running context (the caller never names it), the
 * abilities were checked against the allowed list by the request, and the number of tokens per workspace is limited.
 */
final class IssueIntegrationToken
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<string>  $abilities
     *
     * @throws BusinessException integration_token_limit_reached (409)
     */
    public function __invoke(string $tenantId, string $createdByUserId, string $name, array $abilities, ?int $days): IssuedIntegrationToken
    {
        $tenant = Tenant::query()->findOrFail($tenantId);

        if ($tenant->tokens()->count() >= (int) config('sanctum.integration.max_tokens_per_tenant')) {
            throw new BusinessException('integration_token_limit_reached', 'This workspace has reached its limit of integration tokens. Revoke one first.', 409);
        }

        $days ??= (int) config('sanctum.integration.default_days');
        $secret = Str::random(40);
        $expiresAt = now()->addDays($days);

        $token = $tenant->tokens()->make([
            'name' => $name,
            'token' => hash('sha256', $secret),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
        ]);

        DB::transaction(function () use ($token, $tenant, $createdByUserId, $name, $abilities, $expiresAt): void {
            // tenant_id is not mass assignable (it is never taken from a request); it is the tenant of the context.
            $token->forceFill(['tenant_id' => $tenant->id, 'created_by_user_id' => $createdByUserId])->save();
            $this->audit->record('integration_token.created', 'personal_access_token', (string) $token->getKey(), newValues: [
                'name' => $name, 'abilities' => $abilities, 'expires_at' => $expiresAt->toIso8601String(),
            ]);
        });

        return new IssuedIntegrationToken((string) $token->getKey(), $name, $token->getKey().'|'.$secret, $abilities, $expiresAt);
    }
}
