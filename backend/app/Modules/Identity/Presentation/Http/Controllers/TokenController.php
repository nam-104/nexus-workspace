<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Identity\Application\Auth\IssueMobileToken;
use App\Modules\Identity\Application\Auth\ManageTokens;
use App\Modules\Identity\Infrastructure\Persistence\Models\PersonalAccessToken;
use App\Modules\Identity\Infrastructure\Persistence\Models\User;
use App\Modules\Identity\Presentation\Http\Requests\IssueTokenRequest;
use App\Modules\Identity\Presentation\Http\Resources\TokenResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Authentication
 */
class TokenController
{
    /**
     * Sign in a device (mobile) and get a Bearer token
     *
     * For clients that cannot use the cookie session. Send the token as `Authorization: Bearer <token>` and pick the
     * workspace with `X-Tenant-ID` on each request. The token is shown **only in this answer**. It expires, and signing
     * in again on the same device replaces its token. Wrong credentials, disabled accounts and repeated failures are
     * answered as for `POST /api/v1/auth/login`. At most a limited number of devices per account (409
     * `token_limit_reached`).
     *
     * @unauthenticated
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000002", "name": "Jane's phone", "token": "0198a1c2-0000-7000-8000-000000000002|secret", "token_type": "Bearer", "expires_at": "2026-12-01T00:00:00+00:00"}}
     * @response 403 {"error": {"code": "account_disabled", "message": "This account is not active."}}
     * @response 409 {"error": {"code": "token_limit_reached", "message": "This account is signed in on too many devices. Sign out of one first."}}
     * @response 422 {"error": {"code": "invalid_credentials", "message": "These credentials do not match our records."}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function store(IssueTokenRequest $request, IssueMobileToken $issue): JsonResponse
    {
        $token = $issue(
            (string) $request->validated('email'),
            (string) $request->validated('password'),
            (string) $request->validated('device_name'),
            (string) $request->ip(),
        );

        return response()->json(['data' => [
            'id' => $token->id,
            'name' => $token->name,
            'token' => $token->plainText,
            'token_type' => 'Bearer',
            'expires_at' => $token->expiresAt?->toIso8601String(),
        ]], 201)->header('Cache-Control', 'no-store');
    }

    /**
     * List my signed-in devices
     *
     * The tokens of the signed-in user that have not expired, newest first. Never contains the secret of a token.
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000002", "name": "Jane's phone", "last_used_at": null, "expires_at": "2026-12-01T00:00:00+00:00", "created_at": "2026-11-01T00:00:00+00:00", "current": true}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     */
    public function index(Request $request, ManageTokens $tokens): JsonResponse
    {
        $user = $this->user($request);
        $currentId = $user->currentAccessToken() instanceof PersonalAccessToken ? $user->currentAccessToken()->getKey() : null;

        return response()->json([
            'data' => $tokens->list($user)->map(fn (PersonalAccessToken $token) => (new TokenResource($token, $currentId === null ? null : (string) $currentId))->resolve())->all(),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Sign a device out (revoke its token)
     *
     * Revokes one of my tokens by its id; a token of someone else is answered as if it did not exist. The token stops
     * working at once.
     *
     * @urlParam token string required The id of the token. Example: 0198a1c2-0000-7000-8000-000000000002
     *
     * @response 204 scenario="Token revoked"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function destroy(Request $request, ManageTokens $tokens, string $token): Response
    {
        abort_unless($tokens->revoke($this->user($request), $token), 404);

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
