<?php

namespace App\Modules\Identity\Presentation\Http\Controllers;

use App\Modules\Identity\Application\Auth\RequestPasswordReset;
use App\Modules\Identity\Application\Auth\ResetPassword;
use App\Modules\Identity\Presentation\Http\Requests\ForgotPasswordRequest;
use App\Modules\Identity\Presentation\Http\Requests\ResetPasswordRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * @group Authentication
 */
class PasswordResetController
{
    /**
     * Ask for a password reset link
     *
     * Always answers 202, whether or not the address has an account, so the answer does not reveal which addresses
     * exist. When it does, a link valid for a limited time is e-mailed.
     *
     * @unauthenticated
     *
     * @response 202 {"message": "If the address belongs to an account, a reset link has been sent."}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function forgot(ForgotPasswordRequest $request, RequestPasswordReset $requestReset): JsonResponse
    {
        $requestReset((string) $request->validated('email'), (string) $request->ip());

        return response()->json(['message' => 'If the address belongs to an account, a reset link has been sent.'], 202);
    }

    /**
     * Choose a new password with a reset token
     *
     * The token works once. Every other session of the account ends. All the ways the token can be wrong give the
     * same answer.
     *
     * @unauthenticated
     *
     * @response 204 scenario="Password changed"
     * @response 422 {"error": {"code": "invalid_reset_token", "message": "This password reset link is invalid or has expired."}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function reset(ResetPasswordRequest $request, ResetPassword $resetPassword): Response
    {
        $resetPassword(
            (string) $request->validated('email'),
            (string) $request->validated('token'),
            (string) $request->validated('password'),
            (string) $request->ip(),
        );

        return response()->noContent();
    }
}
