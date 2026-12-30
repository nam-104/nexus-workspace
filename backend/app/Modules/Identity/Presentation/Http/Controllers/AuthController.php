<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Identity\Application\Auth\AuthenticateUser;
use App\Modules\Identity\Infrastructure\Persistence\Models\PersonalAccessToken;
use App\Modules\Identity\Presentation\Http\Requests\LoginRequest;
use App\Modules\Identity\Presentation\Http\Resources\UserResource;
use App\Shared\Contracts\RealtimeAccess;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * @group Authentication
 */
class AuthController
{
    /**
     * Sign in (web application)
     *
     * Cookie sign-in of the web application: call `GET /sanctum/csrf-cookie` first and send the `XSRF-TOKEN` cookie
     * back in the `X-XSRF-TOKEN` header. The request must come from an origin listed in `SANCTUM_STATEFUL_DOMAINS`
     * (anything else gets 403 `stateful_origin_required`; other clients use tokens). A wrong password and an unknown
     * e-mail give the same 422 answer. A blocked or inactive account gets 403 `account_disabled`, only after the right
     * password. Repeated failures get 429 with `Retry-After`.
     *
     * @unauthenticated
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000001", "email": "user@example.com", "full_name": "Jane Doe", "avatar_url": null, "status": "ACTIVE"}}
     * @response 403 {"error": {"code": "account_disabled", "message": "This account is not active."}}
     * @response 422 {"error": {"code": "invalid_credentials", "message": "These credentials do not match our records."}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function login(LoginRequest $request, AuthenticateUser $authenticate): JsonResponse
    {
        if (! $request->hasSession()) {
            throw new BusinessException('stateful_origin_required', 'Cookie sign-in is only available to the web application.', 403);
        }

        $user = $authenticate((string) $request->validated('email'), (string) $request->validated('password'), (string) $request->ip());

        Auth::guard('web')->login($user);
        // A new session id after sign-in: an id known before login must not become a signed-in session.
        $request->session()->regenerate();

        return (new UserResource($user))->response()->header('Cache-Control', 'no-store');
    }

    /**
     * Sign out
     *
     * Ends the session of the cookie (needs the CSRF header), or revokes the Bearer token that made the request.
     *
     * @response 204 scenario="Signed out"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     */
    public function logout(Request $request, RealtimeAccess $realtime): Response
    {
        // Of every device: the realtime server knows the person, not the device. The others connect again by themselves.
        $userId = (string) $request->user()?->getAuthIdentifier();

        // A device signed in with a token: revoke that token. A cookie session is ended below.
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
            $realtime->disconnect($userId);

            return response()->noContent();
        }

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        $realtime->disconnect($userId);

        return response()->noContent();
    }

    /**
     * Who am I
     *
     * The signed-in user. Never contains the password hash. Does not depend on a tenant.
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000001", "email": "user@example.com", "full_name": "Jane Doe", "avatar_url": null, "status": "ACTIVE"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     */
    public function me(Request $request): JsonResponse
    {
        return (new UserResource($request->user()))->response()->header('Cache-Control', 'no-store');
    }
}
