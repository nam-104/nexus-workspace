<?php

namespace App\Modules\Tenant\Presentation\Http\Controllers;

use App\Modules\Tenant\Infrastructure\Services\MemberQuery;
use App\Modules\Tenant\Presentation\Http\Resources\MemberResource;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Members
 *
 * The people of the workspace named by `X-Tenant-ID`. Needs a signed-in person with the `member.view` permission.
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
     * @queryParam filter[membership_status] string Only members with this status. Example: ACTIVE
     * @queryParam filter[role_id] string Only members who hold this role. Example: 0198a1c2-0000-7000-8000-000000000010
     * @queryParam search string Part of the name or e-mail address. Example: binh
     * @queryParam sort string Field to sort by. Example: -created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Members per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000020", "full_name": "Binh Tran", "email": "binh@example.com", "membership_status": "ACTIVE", "is_owner": false, "roles": [{"id": "0198a1c2-0000-7000-8000-000000000010", "name": "HR manager", "code": "hr_manager"}], "joined_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"filter.role_id": ["The role must be a role id."]}}}}
     */
    public function index(Request $request, MemberQuery $members): JsonResponse
    {
        return response()->json(ListResponse::of($members->page($request->query()), MemberResource::class));
    }
}
