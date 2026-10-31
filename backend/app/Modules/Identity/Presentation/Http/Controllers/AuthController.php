<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Identity\Application\Auth\AuthenticateUser;
use App\Modules\Identity\Presentation\Http\Requests\LoginRequest;
use App\Modules\Identity\Presentation\Http\Resources\UserResource;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class AuthController
{
    /**
     * Cookie login of the web application. The request must come from a stateful origin (config/sanctum.php),
     * which is what gives it a session; every other client uses tokens.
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

    public function logout(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->noContent();
    }

    public function me(Request $request): JsonResponse
    {
        return (new UserResource($request->user()))->response()->header('Cache-Control', 'no-store');
    }
}
