<?php

namespace App\Modules\Tenant\Presentation\Http\Controllers;

use App\Modules\Tenant\Application\Integration\IssueIntegrationToken;
use App\Modules\Tenant\Application\Integration\ManageIntegrationTokens;
use App\Modules\Tenant\Presentation\Http\Requests\IssueIntegrationTokenRequest;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * @group Integration tokens
 */
class IntegrationTokenController
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * Create an integration token
     *
     * For another system (ERP, a script) to call this workspace's API. Needs `X-Tenant-ID` and a signed-in person who
     * holds the `integration_token.manage` permission (the owner, or a role with it). The token belongs to the workspace, not to
     * you: it keeps working if you lose a role or are removed from the workspace, while the workspace is active. The one
     * exception is leaving the company: when the employee record you are linked to becomes `TERMINATED`, the tokens you made
     * in this workspace are revoked (other people's tokens are not). It works only in this workspace and only
     * for the `abilities` given. The token is shown **only in this answer**.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000003", "name": "ERP sync", "token": "0198a1c2-0000-7000-8000-000000000003|secret", "token_type": "Bearer", "abilities": ["employees:read"], "expires_at": "2027-11-01T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 409 {"error": {"code": "integration_token_limit_reached", "message": "This workspace has reached its limit of integration tokens. Revoke one first."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"abilities.0": ["The selected abilities.0 is invalid."]}}}}
     */
    public function store(IssueIntegrationTokenRequest $request, IssueIntegrationToken $issue): JsonResponse
    {
        Gate::authorize('integration_token.manage');

        $days = $request->validated('expires_in_days');
        $token = $issue(
            $this->tenantId(),
            (string) $request->user()?->getAuthIdentifier(),
            (string) $request->validated('name'),
            array_values(array_unique(array_map('strval', (array) $request->validated('abilities')))),
            $days === null ? null : (int) $days,
        );

        return response()->json(['data' => [
            'id' => $token->id,
            'name' => $token->name,
            'token' => $token->plainText,
            'token_type' => 'Bearer',
            'abilities' => $token->abilities,
            'expires_at' => $token->expiresAt->toIso8601String(),
        ]], 201)->header('Cache-Control', 'no-store');
    }

    /**
     * List the integration tokens of this workspace
     *
     * Never contains the secret of a token.
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000003", "name": "ERP sync", "abilities": ["employees:read"], "last_used_at": null, "expires_at": "2027-11-01T00:00:00+00:00", "created_at": "2026-11-02T00:00:00+00:00", "created_by_user_id": "0198a1c2-0000-7000-8000-000000000001"}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     */
    public function index(ManageIntegrationTokens $tokens): JsonResponse
    {
        Gate::authorize('integration_token.manage');

        return response()->json([
            'data' => $tokens->list($this->tenantId()),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Revoke an integration token
     *
     * The token stops working at once. A token of another workspace is answered as if it did not exist.
     *
     * @urlParam token string required The id of the token. Example: 0198a1c2-0000-7000-8000-000000000003
     *
     * @response 204 scenario="Token revoked"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function destroy(Request $request, ManageIntegrationTokens $tokens, string $token): Response
    {
        Gate::authorize('integration_token.manage');

        abort_unless($tokens->revoke($this->tenantId(), $token), 404);

        return response()->noContent();
    }

    private function tenantId(): string
    {
        return $this->context->current() ?? throw new AuthorizationException('No workspace was chosen.');
    }
}
