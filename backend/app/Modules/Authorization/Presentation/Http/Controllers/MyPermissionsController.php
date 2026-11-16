<?php

namespace App\Modules\Authorization\Presentation\Http\Controllers;

use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Permissions
 */
class MyPermissionsController
{
    /**
     * My permissions
     *
     * What the signed-in person may do in the workspace named by `X-Tenant-ID`: every permission code they hold with its
     * data scope (`OWN`, `PARTICIPANT`, `TEAM`, `DEPARTMENT` or `TENANT`), and whether they own the workspace (an owner
     * holds every permission at `TENANT`). Meant for a client to show or hide buttons and menus; it never grants
     * anything, because each endpoint checks the permission again on every request. Any active member may read their
     * own permissions, so there is no `permission:` rule. `permissions` is an empty object for a member without roles.
     * Not cached by the browser: a change of roles shows at the next call.
     *
     * @response 200 {"data": {"permissions": {"employee.view": "DEPARTMENT", "role.view": "TENANT"}, "is_owner": false}}
     * @response 400 {"error": {"code": "tenant_not_identified", "message": "The workspace could not be identified."}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "not_a_member", "message": "You are not a member of this workspace."}}
     */
    public function show(Request $request, PermissionChecker $permissions, MembershipVerifier $memberships, TenantContext $context): JsonResponse
    {
        $user = $request->user();
        $tenantId = $context->current();
        abort_if($user === null || $tenantId === null, 401);

        $userId = (string) $user->getAuthIdentifier();
        $granted = array_map(fn ($scope) => $scope->value, $permissions->effective($userId));
        ksort($granted);

        return response()->json([
            'data' => [
                // An object even when empty: a client reads it as a map, and [] would be a list.
                'permissions' => (object) $granted,
                'is_owner' => $memberships->isActiveOwner($tenantId, $userId),
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
