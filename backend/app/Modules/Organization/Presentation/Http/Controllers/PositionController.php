<?php

namespace App\Modules\Organization\Presentation\Http\Controllers;

use App\Modules\Organization\Application\Positions\ManagePositions;
use App\Modules\Organization\Infrastructure\Persistence\Models\Position;
use App\Modules\Organization\Presentation\Http\Requests\StorePositionRequest;
use App\Modules\Organization\Presentation\Http\Requests\UpdatePositionRequest;
use App\Modules\Organization\Presentation\Http\Resources\PositionResource;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Positions
 *
 * Positions (job titles) of the workspace named by `X-Tenant-ID`. Every endpoint needs a signed-in person holding the
 * matching `position.*` permission. These permissions are on or off: a position belongs to no department, so there is
 * no data scope, and whoever may view positions sees all of them.
 */
class PositionController
{
    /**
     * List the positions
     *
     * Filter with `filter[code]` (exact match), sort with `sort` (`name`, `code`, `level`, `created_at`, `-` in front
     * for descending; default `name`), page with `page` and `per_page` (20 by default, at most 100).
     *
     * @queryParam filter[code] string Only the position with this code. Example: DEV
     * @queryParam sort string Fields to sort by. Example: -level
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Positions per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000030", "name": "Developer", "code": "DEV", "level": 2, "created_at": "2026-11-04T00:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"sort": ["Sorting by [tenant_id] is not allowed. Allowed: name, code, level, created_at."]}}}}
     */
    public function index(Request $request): JsonResponse
    {
        $list = new ListQuery(
            sortable: ['name' => 'name', 'code' => 'code', 'level' => 'level', 'created_at' => 'created_at'],
            filterable: ['code' => 'code'],
            defaultSort: 'name',
        );

        return response()->json(ListResponse::of($list->paginate(Position::query(), $request->query()), PositionResource::class));
    }

    /**
     * Create a position
     *
     * @response 201 {"data": {"id": "0198a1c2-0000-7000-8000-000000000030", "name": "Senior developer", "code": "DEV-SR", "level": 5, "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 409 {"error": {"code": "position_code_taken", "message": "Another position already uses the code [DEV-SR]."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"code": ["The code field format is invalid."]}}}}
     */
    public function store(StorePositionRequest $request, ManagePositions $positions): JsonResponse
    {
        $level = $request->validated('level');

        $position = $positions->create((string) $request->validated('name'), (string) $request->validated('code'), $level === null ? 1 : (int) $level);

        return (new PositionResource($position))->response()->setStatusCode(201);
    }

    /**
     * Change a position
     *
     * Send `name`, `code`, `level` or any of them; what is left out stays.
     *
     * @urlParam position string required The position id. Example: 0198a1c2-0000-7000-8000-000000000030
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000030", "name": "Lead developer", "code": "DEV-LEAD", "level": 6, "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "position_code_taken", "message": "Another position already uses the code [DEV-LEAD]."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"name": ["The name field is required when none of code / level are present."], "code": ["The code field is required when none of name / level are present."], "level": ["The level field is required when none of name / code are present."]}}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"level": ["The level field must be between 1 and 99."]}}}}
     */
    public function update(UpdatePositionRequest $request, Position $position, ManagePositions $positions): JsonResponse
    {
        $name = $request->validated('name');
        $code = $request->validated('code');
        $level = $request->validated('level');

        $position = $positions->update($position, $name === null ? null : (string) $name, $code === null ? null : (string) $code, $level === null ? null : (int) $level);

        return (new PositionResource($position))->response();
    }

    /**
     * Delete a position
     *
     * Soft delete, and only when no employee holds it. Its code can be used again.
     *
     * @urlParam position string required The position id. Example: 0198a1c2-0000-7000-8000-000000000030
     *
     * @response 204 scenario="Deleted"
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     * @response 409 {"error": {"code": "position_in_use", "message": "People still hold this position. Give them another position first."}}
     */
    public function destroy(Position $position, ManagePositions $positions): Response
    {
        $positions->delete($position);

        return response()->noContent();
    }
}
