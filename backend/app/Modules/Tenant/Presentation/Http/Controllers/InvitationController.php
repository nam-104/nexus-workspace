<?php

namespace App\Modules\Tenant\Presentation\Http\Controllers;

use App\Modules\Tenant\Application\Invitations\ManageInvitations;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;
use App\Modules\Tenant\Infrastructure\Services\InvitationSendThrottle;
use App\Modules\Tenant\Presentation\Http\Requests\StoreInvitationRequest;
use App\Modules\Tenant\Presentation\Http\Resources\InvitationResource;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @group Invitations
 *
 * Invitations to the workspace named by `X-Tenant-ID`. Every endpoint needs a signed-in person with the
 * `member.invite` permission. An invitation holds a one-time token that is only ever sent to the person, never shown
 * here; it can be accepted until it expires, which is `INVITATION_EXPIRE_DAYS` (7 by default) after it was sent.
 */
class InvitationController
{
    /**
     * List the invitations
     *
     * Newest first by default. Narrow it with `filter[status]`: `open` (can still be accepted), `expired` (could be, but
     * the time is over), `accepted` or `revoked`. Sort with `sort` (`created_at`, `expires_at`, `email`, `-` in front for
     * descending; default `-created_at`), page with `page` and `per_page` (20 by default, at most 100).
     *
     * @queryParam filter[status] string Only invitations in this state: open, expired, accepted or revoked. Example: open
     * @queryParam sort string Field to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Invitations per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000050", "email": "binh@example.com", "status": "open", "expires_at": "2026-11-11T00:00:00+00:00", "invited_by_user_id": "0198a1c2-0000-7000-8000-000000000001", "role_ids": ["0198a1c2-0000-7000-8000-000000000010"], "link_employee_by_email": false, "created_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.status": ["The selected filter.status is invalid."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [nope] is not allowed. Allowed: created_at, expires_at, email."]}}}}
     */
    public function index(Request $request): JsonResponse
    {
        $input = $request->query();
        Validator::make($input, ['filter.status' => ['sometimes', 'string', Rule::in(['open', 'expired', 'accepted', 'revoked'])]])->validate();

        // The status is worked out from three columns, so it is filtered here and not by the list helper's equality filters.
        $status = is_array($input['filter'] ?? null) ? ($input['filter']['status'] ?? null) : null;
        if (is_array($input['filter'] ?? null)) {
            unset($input['filter']['status']);
            if ($input['filter'] === []) {
                unset($input['filter']);
            }
        }

        $query = Invitation::query()->with('roles');
        $now = now();
        match ($status) {
            'open' => $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', $now),
            'expired' => $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '<=', $now),
            'accepted' => $query->whereNotNull('accepted_at'),
            'revoked' => $query->whereNotNull('revoked_at'),
            default => null,
        };

        $list = new ListQuery(
            sortable: ['created_at' => 'created_at', 'expires_at' => 'expires_at', 'email' => 'email'],
            defaultSort: '-created_at',
        );

        return response()->json(ListResponse::of($list->paginate($query, $input), InvitationResource::class));
    }

    /**
     * Invite a person
     *
     * Makes the person a member that is waiting (`INVITED`) and sends the invitation. An address with no account gets one
     * made for the invitation; its person chooses a password when they accept. Naming `role_ids` needs `role.assign` too,
     * and the rules of the role screens apply (nobody gives a role that reaches further than their own permissions; only
     * the owner gives the admin role). The roles are given when the invitation is accepted. At most 100 invitations
     * can be open at once (`INVITATION_MAX_OPEN`); one that has expired does not count, and a person whose invitation
     * expired can be invited again. With `link_employee_by_email` the person is linked, when they accept, to the employee
     * who has the same e-mail address (needs `member.update` and `employee.view` besides `member.invite`); if there is none,
     * or they cannot be linked then, the invitation is accepted all the same.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000050", "email": "binh@example.com", "status": "open", "expires_at": "2026-11-11T00:00:00+00:00", "invited_by_user_id": "0198a1c2-0000-7000-8000-000000000001", "role_ids": ["0198a1c2-0000-7000-8000-000000000010"], "link_employee_by_email": false, "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 403 {"error": {"code": "role_exceeds_your_permissions", "message": "This role reaches further than your own permissions.", "details": {"permissions": ["employee.salary.view"]}}}
     * @response 403 {"error": {"code": "role_owner_only", "message": "Only the owner of the workspace can give or take the admin role."}}
     * @response 409 {"error": {"code": "already_member", "message": "This person is already a member of the workspace."}}
     * @response 409 {"error": {"code": "invitation_exists", "message": "This person already has an open invitation. Send it again instead."}}
     * @response 409 {"error": {"code": "invitation_limit_reached", "message": "The workspace has as many open invitations as it may have. Withdraw some, or wait for them to lapse."}}
     * @response 422 {"error": {"code": "invitation_not_possible", "message": "This address cannot be invited."}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     * @response 422 {"error": {"code": "owner_role_not_assignable", "message": "The owner role is not given through roles: ownership is transferred instead."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"email": ["The email field must be a valid email address."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"role_ids": ["These roles do not exist in this workspace: 0198a1c2-0000-7000-8000-0000000000ff."]}}}}
     */
    public function store(StoreInvitationRequest $request, ManageInvitations $invitations, InvitationSendThrottle $throttle, TenantContext $context): JsonResponse
    {
        $actor = (string) $request->user()?->getAuthIdentifier();
        $throttle->beforeInviting($actor, (string) $context->current());

        $invitation = $invitations->invite(
            $actor,
            (string) $request->validated('email'),
            (string) $request->validated('full_name'),
            array_values(array_map('strval', (array) $request->validated('role_ids', []))),
            $request->boolean('link_employee_by_email'),
        );

        return (new InvitationResource($invitation))->response()->setStatusCode(201);
    }

    /**
     * Send an invitation again
     *
     * Makes a new token and a new expiry, so the earlier link stops working, and sends it. Works for an invitation that is
     * open or has expired; one that was accepted or withdrawn answers 409.
     *
     * @urlParam invitation string required The invitation id. Example: 0198a1c2-0000-7000-8000-000000000050
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000050", "email": "binh@example.com", "status": "open", "expires_at": "2026-11-18T00:00:00+00:00", "invited_by_user_id": "0198a1c2-0000-7000-8000-000000000001", "role_ids": [], "link_employee_by_email": false, "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "invitation_not_open", "message": "This invitation was already accepted or withdrawn."}}
     * @response 409 {"error": {"code": "invitation_limit_reached", "message": "The workspace has as many open invitations as it may have. Withdraw some, or wait for them to lapse."}}
     * @response 429 {"error": {"code": "too_many_requests", "message": "Too many requests."}}
     */
    public function resend(Request $request, Invitation $invitation, ManageInvitations $invitations, InvitationSendThrottle $throttle, TenantContext $context): JsonResponse
    {
        $actor = (string) $request->user()?->getAuthIdentifier();
        $throttle->beforeResending($actor, (string) $context->current(), $invitation->id);

        return (new InvitationResource($invitations->resend($actor, $invitation)))->response();
    }

    /**
     * Withdraw an invitation
     *
     * The token stops working and the person is no longer a waiting member of the workspace. The account made for them, if
     * any, stays. Works for an invitation that is open or has expired.
     *
     * @urlParam invitation string required The invitation id. Example: 0198a1c2-0000-7000-8000-000000000050
     *
     * @response 204 scenario="Withdrawn"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "invitation_not_open", "message": "This invitation was already accepted or withdrawn."}}
     */
    public function destroy(Request $request, Invitation $invitation, ManageInvitations $invitations): Response
    {
        $invitations->revoke((string) $request->user()?->getAuthIdentifier(), $invitation);

        return response()->noContent();
    }
}
