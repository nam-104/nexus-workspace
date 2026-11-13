<?php

namespace App\Modules\Tenant\Presentation\Http\Controllers;

use App\Modules\Tenant\Application\Tenants\CreateTenant;
use App\Modules\Tenant\Infrastructure\Admin\AdminTenantQuery;
use App\Modules\Tenant\Presentation\Http\Requests\CreateTenantRequest;
use App\Modules\Tenant\Presentation\Http\Resources\AdminTenantResource;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Platform administration
 *
 * For platform administrators only (people made so with `php artisan platform-admin:grant`). Anyone else, an integration
 * token included, gets `404 not_found`. No `X-Tenant-ID`: these endpoints look across workspaces.
 */
class AdminTenantController
{
    /**
     * List the tenants
     *
     * Every workspace of the platform, newest first. Filter with `filter[status]` or `filter[plan_code]` (exact match),
     * sort with `sort` (`name`, `slug`, `created_at`, `-` in front for descending; default `-created_at`), page with
     * `page` and `per_page` (20 by default, at most 100).
     *
     * @queryParam filter[status] string Only the tenants with this status. Example: ACTIVE
     * @queryParam filter[plan_code] string Only the tenants on this plan. Example: STARTER
     * @queryParam sort string Fields to sort by. Example: name
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Tenants per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000001", "name": "Acme", "slug": "acme", "status": "ACTIVE", "plan_code": "STARTER", "member_count": 12, "created_at": "2026-11-12T08:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 404 {"error": {"code": "not_found", "message": "The requested resource was not found."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [plan] is not allowed. Allowed: name, slug, created_at."]}}}}
     */
    public function index(Request $request, AdminTenantQuery $tenants): JsonResponse
    {
        return response()->json(ListResponse::of($tenants->page($request->query()), AdminTenantResource::class));
    }

    /**
     * Create a tenant
     *
     * Creates the workspace, its built-in roles (Owner, Admin, Member) and its first owner, all or nothing. If the email
     * belongs to an active account, that person becomes the owner and gets a notice by mail. Otherwise an account is
     * created for the email and gets a link (valid 72 hours) to choose a password at `POST /auth/reset-password`;
     * nobody, the administrator included, ever sees or sets that password. The mail goes out after the response.
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000001", "name": "Acme Corp", "slug": "acme", "status": "ACTIVE", "plan_code": "STARTER", "created_at": "2026-11-12T08:00:00+00:00", "owner": {"email": "owner@acme.test", "is_new_account": true}}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 404 {"error": {"code": "not_found", "message": "The requested resource was not found."}}
     * @response 409 {"error": {"code": "slug_taken", "message": "The slug [acme] is already used by another workspace."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"slug": ["The slug is reserved for the platform."]}}}}
     * @response 422 {"error": {"code": "owner_not_active", "message": "The account with this email is not active, so it cannot own a workspace."}}
     */
    public function store(CreateTenantRequest $request, CreateTenant $create): JsonResponse
    {
        $tenant = $create(
            (string) $request->validated('name'),
            (string) $request->validated('slug'),
            (string) $request->validated('owner_email'),
            (string) $request->validated('owner_name'),
        );

        return response()->json(['data' => [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'status' => $tenant->status,
            'plan_code' => $tenant->planCode,
            'created_at' => $tenant->createdAt,
            'owner' => ['email' => $tenant->ownerEmail, 'is_new_account' => $tenant->ownerIsNew],
        ]], 201);
    }
}
