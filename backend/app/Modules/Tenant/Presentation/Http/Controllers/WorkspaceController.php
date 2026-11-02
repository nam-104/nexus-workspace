<?php

namespace App\Modules\Tenant\Presentation\Http\Controllers;

use App\Modules\Tenant\Infrastructure\Services\WorkspaceQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Workspaces
 */
class WorkspaceController
{
    /**
     * List my workspaces
     *
     * The workspaces the signed-in user belongs to (invited or active members), for choosing which one to work in:
     * its `id` is what goes into the `X-Tenant-ID` header of later requests. Works with the cookie session and with a
     * Bearer token, and needs no `X-Tenant-ID`. A workspace the user does not belong to is never listed. `status` is
     * the status of the workspace; a client should not offer a workspace that is not `ACTIVE`, or one whose
     * `membership_status` is not `ACTIVE`.
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-00000000000a", "name": "Acme", "slug": "acme", "status": "ACTIVE", "membership_status": "ACTIVE", "is_owner": true}]}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     */
    public function index(Request $request, WorkspaceQuery $workspaces): JsonResponse
    {
        $user = $request->user();
        abort_if($user === null, 401);

        return response()->json(['data' => $workspaces->forUser((string) $user->getAuthIdentifier())])
            ->header('Cache-Control', 'no-store');
    }
}
