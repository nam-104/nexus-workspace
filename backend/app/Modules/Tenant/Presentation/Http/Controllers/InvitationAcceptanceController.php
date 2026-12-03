<?php

namespace App\Modules\Tenant\Presentation\Http\Controllers;

use App\Modules\Tenant\Application\Invitations\AcceptInvitation;
use App\Modules\Tenant\Infrastructure\Services\InvitationThrottle;
use App\Modules\Tenant\Presentation\Http\Requests\AcceptInvitationRequest;
use App\Modules\Tenant\Presentation\Http\Requests\InspectInvitationRequest;
use App\Shared\Http\Middleware\RequireHumanUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

/**
 * @group Invitations
 *
 * The two routes of a person who was invited. They need no sign-in and no `X-Tenant-ID`: the token of the invitation is the
 * key. Every wrong token (malformed, unknown, expired, already used, withdrawn) gets the same 404, and the name of the
 * workspace is told only after the invitation was accepted. One address may call them a limited number of times a minute.
 */
class InvitationAcceptanceController
{
    /**
     * Look at an invitation
     *
     * Tells a screen what to ask: whether the person has to choose a password (`needs_password`: true for an account that was
     * made for this invitation) and until when the invitation can be accepted. Nothing else is told: not the workspace, not
     * the address.
     *
     * @unauthenticated
     *
     * @response 200 {"data": {"needs_password": true, "expires_at": "2026-11-11T00:00:00+00:00"}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"token": ["The token field is required."]}}}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function inspect(InspectInvitationRequest $request, InvitationThrottle $throttle, AcceptInvitation $invitations): JsonResponse
    {
        $throttle->hit((string) $request->ip());

        return response()->json(['data' => $invitations->inspect((string) $request->validated('token'))]);
    }

    /**
     * Accept an invitation
     *
     * Makes the person an active member of the workspace and gives the roles the invitation named, as far as the person who
     * invited them may still give them (a role they may no longer give is left out; the acceptance still succeeds). An account that
     * was made for the invitation has no password yet and must send one with `password` and `password_confirmation`; an account that
     * has one must not (422): a password somebody chose is never replaced here. If the person is signed in, they must be the
     * person who was invited. The token works once. Nobody is signed in by this: the person signs in as usual afterwards.
     *
     * @unauthenticated
     *
     * @response 200 {"data": {"tenant_id": "0198a1c2-0000-7000-8000-000000000001", "name": "Acme", "slug": "acme"}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 422 {"error": {"code": "invitation_wrong_account", "message": "You are signed in as someone else. Sign out, or sign in as the person who was invited."}}
     * @response 422 {"error": {"code": "invitation_password_not_needed", "message": "This account already has a password: accept the invitation without one."}}
     * @response 422 {"error": {"code": "invitation_not_possible", "message": "This invitation cannot be accepted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"password": ["Choose a password to accept this invitation."]}}}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function accept(AcceptInvitationRequest $request, InvitationThrottle $throttle, AcceptInvitation $invitations): JsonResponse
    {
        $throttle->hit((string) $request->ip());

        // Optional: a person who is signed in (cookie or phone token) is the one the invitation must be for.
        $caller = $request->user('sanctum');
        if ($caller !== null && ! RequireHumanUser::isPerson($caller)) {
            throw new AuthorizationException('This route is for people, not for integration tokens.');
        }

        $password = $request->validated('password');
        $joined = $invitations->accept(
            (string) $request->validated('token'),
            $password === null ? null : (string) $password,
            $caller === null ? null : (string) $caller->getAuthIdentifier(),
        );

        return response()->json(['data' => ['tenant_id' => $joined->tenantId, 'name' => $joined->name, 'slug' => $joined->slug]]);
    }
}
