<?php

namespace App\Modules\Audit\Presentation\Http\Controllers;

use App\Modules\Audit\Infrastructure\Persistence\Models\AuditLog;
use App\Modules\Audit\Presentation\Http\Resources\AuditLogResource;
use App\Shared\Database\Query\ListQuery;
use App\Shared\Database\Query\ListResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * @group Audit log
 *
 * The audit log of the workspace named by `X-Tenant-ID`: who did what, when, from where, with the values before and
 * after. It is read only (nobody can change or remove an entry) and needs a signed-in person with the `audit.view`
 * permission; an integration token cannot read it. Entries that belong to no workspace (a phone sign-in, a sign-in
 * lockout) are not in it. Reading the log leaves no entry.
 */
class AuditLogController
{
    /**
     * List the audit log
     *
     * Newest first. Filter with `filter[action]`, `filter[actor_id]`, `filter[resource_type]` or `filter[resource_id]`
     * (exact match) and with `from` / `to` (the time of the entry, both included, an ISO 8601 date or date and time),
     * sort with `sort` (`created_at`, `-` in front for descending; default `-created_at`), page with `page` and
     * `per_page` (20 by default, at most 100).
     *
     * @queryParam filter[action] string Only this action. Example: role.created
     * @queryParam filter[actor_id] string Only what this person did (a UUID). Example: 0198a1c2-0000-7000-8000-000000000010
     * @queryParam filter[resource_type] string Only entries about this kind of resource. Example: role
     * @queryParam filter[resource_id] string Only entries about this resource. Example: 0198a1c2-0000-7000-8000-000000000040
     * @queryParam from string Only entries from this moment on. Example: 2026-11-01
     * @queryParam to string Only entries up to this moment. A date alone means the end of that day. Example: 2026-11-12T23:59:59Z
     * @queryParam sort string Fields to sort by. Example: created_at
     * @queryParam page integer Page number. Example: 1
     * @queryParam per_page integer Entries per page, at most 100. Example: 20
     *
     * @response 200 {"data": [{"id": "0198a1c2-0000-7000-8000-000000000050", "action": "role.renamed", "actor_id": "0198a1c2-0000-7000-8000-000000000010", "resource_type": "role", "resource_id": "0198a1c2-0000-7000-8000-000000000040", "old_values": {"name": "HR"}, "new_values": {"name": "People"}, "ip_address": "203.0.113.9", "user_agent": "Mozilla/5.0", "created_at": "2026-11-12T08:00:00+00:00"}], "meta": {"current_page": 1, "per_page": 20, "total": 1}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"from": ["The from field must be a valid date."]}}}}
     */
    public function index(Request $request): JsonResponse
    {
        $input = $request->query();
        Validator::make($input, [
            'filter.actor_id' => ['uuid'],
            'from' => ['string', 'date'],
            'to' => ['string', 'date', 'after_or_equal:from'],
        ])->validate();

        $list = new ListQuery(
            sortable: ['created_at' => 'created_at'],
            filterable: ['action' => 'action', 'actor_id' => 'actor_id', 'resource_type' => 'resource_type', 'resource_id' => 'resource_id'],
            defaultSort: '-created_at',
        );

        $query = AuditLog::query();
        if (is_string($input['from'] ?? null)) {
            $query->where('created_at', '>=', $input['from']);
        }
        if (is_string($input['to'] ?? null)) {
            // A date alone is midnight: it means the end of that day, not its start.
            $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $input['to']) === 1 ? $input['to'].' 23:59:59.999999' : $input['to'];
            $query->where('created_at', '<=', $to);
        }

        return response()->json(ListResponse::of($list->paginate($query, $input), AuditLogResource::class));
    }
}
