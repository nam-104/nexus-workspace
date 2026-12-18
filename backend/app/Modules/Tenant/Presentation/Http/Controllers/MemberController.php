<?php

namespace App\Modules\Tenant\Presentation\Http\Controllers;

use App\Modules\Tenant\Application\Members\ManageMemberEmployeeLink;
use App\Modules\Tenant\Application\Members\ManageMemberStatus;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Modules\Tenant\Infrastructure\Services\MemberQuery;
use App\Modules\Tenant\Presentation\Http\Resources\MemberResource;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Members
 *
 * The people of the workspace named by `X-Tenant-ID`. Listing them needs a signed-in person with the `member.view`
 * permission; linking a member to an employee record, and suspending or letting back a member, need `member.update`.
 */
class MemberController
{
    /**
     * List the members
     *
     * Invited, active and suspended members (not the ones who were removed). Narrow it with `filter[membership_status]`
     * (`ACTIVE`, `INVITED`, `SUSPENDED`), `filter[role_id]` (members who hold that role) and `search` (part of the name or
     * the e-mail address, at most 100 characters). Sort with `sort` (`created_at`, `-` in front for descending; default
     * `-created_at`), page with `page` and `per_page` (20 by default, at most 100). Only the workspace's own members are ever
     * listed. The owner holds no role: `is_owner` says so.
     *
     * `suspension_reason` is `EMPLOYEE_TERMINATED` for a member suspended because their employee left, and `null` for one suspended
     * by hand and for every member who is not suspended.
     *
     * @queryParam filter[membership_status] string Only members with this status. Example: ACTIVE
     * @queryParam filter[role_id] string Only members who hold this role. Example: 0198a1c2-0000-7000-8000-000000000010
     * @queryParam search string Part of the name or e-mail address. Example: binh
     * @queryParam sort string Field to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Members per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000020", "full_name": "Binh Tran", "email": "binh@example.com", "membership_status": "ACTIVE", "suspension_reason": null, "is_owner": false, "employee_id": "0198a1c2-0000-7000-8000-000000000030", "roles": [{"id": "0198a1c2-0000-7000-8000-000000000010", "name": "HR manager", "code": "hr_manager"}], "joined_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.role_id": ["The role must be a role id."]}}}}
     */
    public function index(Request $request, MemberQuery $members): JsonResponse
    {
        return response()->json(ListResponse::of($members->page($request->query()), MemberResource::class));
    }

    /**
     * Link a member to an employee
     *
     * Ties the member (`{user}` is the `id` of the member list) to one employee record of the workspace, on both sides at
     * once. A member has at most one employee and an employee at most one member. Needs `member.update`, and `employee.view`
     * over the employee: an employee outside what the caller may see answers like one that does not exist. The member must
     * have accepted their invitation. To change the employee of a member, remove the link first.
     *
     * @urlParam user string required The member's id, as in the member list. Example: 0198a1c2-0000-7000-8000-000000000020
     *
     * @bodyParam employee_id string required The employee to link. Example: 0198a1c2-0000-7000-8000-000000000030
     *
     * @response 200 {"data": {"user_id": "0198a1c2-0000-7000-8000-000000000020", "employee_id": "0198a1c2-0000-7000-8000-000000000030"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "member_not_active", "message": "This person has not accepted the invitation yet."}}
     * @response 409 {"error": {"code": "member_already_linked", "message": "This member is already linked to an employee. Unlink them first."}}
     * @response 409 {"error": {"code": "employee_already_linked", "message": "This employee is already linked to a member."}}
     * @response 422 {"error": {"code": "employee_not_found", "message": "The employee does not exist."}}
     * @response 422 {"error": {"code": "employee_terminated", "message": "This employee has left. A member cannot be linked to them."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"employee_id": ["The employee id field is required."]}}}}
     */
    public function linkEmployee(Request $request, string $user, ManageMemberEmployeeLink $links): JsonResponse
    {
        $member = $this->memberOf($user);
        $request->validate(['employee_id' => ['required', 'string', 'uuid']]);

        $linked = $links->link($request, $member, (string) $request->input('employee_id'));

        return response()->json(['data' => ['user_id' => $linked->user_id, 'employee_id' => $linked->employee_id]]);
    }

    /**
     * Unlink a member from their employee
     *
     * Ends the link on both sides. The account, the member and the employee record are all left as they are. Works for a
     * member in any status, and for an employee who has left. Needs `member.update`.
     *
     * @urlParam user string required The member's id, as in the member list. Example: 0198a1c2-0000-7000-8000-000000000020
     *
     * @response 204
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "member_not_linked", "message": "This member is not linked to an employee."}}
     */
    public function unlinkEmployee(string $user, ManageMemberEmployeeLink $links): Response
    {
        $links->unlink($this->memberOf($user));

        return response()->noContent();
    }

    /**
     * Suspend a member
     *
     * Takes an active member out of the workspace at once: every request they make here is refused (`not_a_member`) and the
     * integration tokens they made are revoked, like when their employee leaves. Their account, their phone tokens and their
     * other workspaces are not touched. The suspension carries no `suspension_reason` (it is not an employee leaving), so it
     * lasts until somebody lets the member back. Needs `member.update`. The owner of the workspace and the person asking cannot be
     * suspended.
     *
     * @urlParam user string required The member's id, as in the member list. Example: 0198a1c2-0000-7000-8000-000000000020
     *
     * @bodyParam reason string A note for the audit log, at most 500 characters. Example: Away without notice
     *
     * @response 200 {"data": {"user_id": "0198a1c2-0000-7000-8000-000000000020", "membership_status": "SUSPENDED", "suspension_reason": null}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "owner_cannot_be_suspended", "message": "The owner of the workspace cannot be suspended. Hand the workspace over first."}}
     * @response 409 {"error": {"code": "cannot_suspend_yourself", "message": "You cannot suspend yourself."}}
     * @response 409 {"error": {"code": "member_not_active", "message": "This person has not accepted the invitation yet."}}
     * @response 409 {"error": {"code": "member_already_suspended", "message": "This member is suspended already."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"reason": ["The reason field must not be greater than 500 characters."]}}}}
     */
    public function suspend(Request $request, string $user, ManageMemberStatus $statuses): JsonResponse
    {
        $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $member = $statuses->suspend($request, $this->memberOf($user), $request->filled('reason') ? (string) $request->input('reason') : null);

        return response()->json(['data' => ['user_id' => $member->user_id, 'membership_status' => $member->status, 'suspension_reason' => $member->suspension_reason]]);
    }

    /**
     * Let a suspended member back
     *
     * Makes a suspended member active again: they are let into the workspace with the roles they held. The integration tokens
     * that were revoked when they were suspended stay revoked; new ones have to be made. A member suspended because their employee
     * left (`suspension_reason` `EMPLOYEE_TERMINATED`) is let back by hand only when their link to the employee has ended or the
     * employee is back; while the employee they are linked to has left it is refused (`409`). Needs `member.update`.
     *
     * @urlParam user string required The member's id, as in the member list. Example: 0198a1c2-0000-7000-8000-000000000020
     *
     * @response 200 {"data": {"user_id": "0198a1c2-0000-7000-8000-000000000020", "membership_status": "ACTIVE", "suspension_reason": null}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "member_not_suspended", "message": "This member is not suspended."}}
     * @response 409 {"error": {"code": "member_employee_terminated", "message": "The employee this member is linked to has left. Change the status of the employee, or unlink the member, first."}}
     */
    public function reactivate(string $user, ManageMemberStatus $statuses): JsonResponse
    {
        $member = $statuses->reactivate($this->memberOf($user));

        return response()->json(['data' => ['user_id' => $member->user_id, 'membership_status' => $member->status, 'suspension_reason' => $member->suspension_reason]]);
    }

    /** The member of the workspace with this user id (not removed); 404 for anyone else, also for another workspace's. */
    private function memberOf(string $userId): TenantUser
    {
        return TenantUser::query()->where('user_id', $userId)->firstOrFail();
    }
}
