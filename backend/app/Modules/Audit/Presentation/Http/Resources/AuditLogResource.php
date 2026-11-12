<?php

namespace App\Modules\Audit\Presentation\Http\Resources;

use App\Modules\Audit\Infrastructure\Persistence\Models\AuditLog;
use App\Shared\Http\Resources\GuardedResource;
use Illuminate\Http\Request;

/**
 * An entry of the audit log. Whoever may read the log (audit.view, an on/off permission of the workspace) sees all of
 * it, address and browser included: that is what an investigation needs. Secrets never reach it, the logger hides them
 * when it writes. The person is named by id only; the client looks the name up among the members.
 *
 * @property AuditLog $resource
 */
class AuditLogResource extends GuardedResource
{
    protected function guardedFields(): array
    {
        return [];
    }

    protected function fields(Request $request): array
    {
        $entry = $this->resource;

        return [
            'id' => $entry->id,
            'action' => $entry->action,
            'actor_id' => $entry->actor_id,
            'resource_type' => $entry->resource_type,
            'resource_id' => $entry->resource_id,
            'old_values' => $entry->old_values,
            'new_values' => $entry->new_values,
            'ip_address' => $entry->ip_address,
            'user_agent' => $entry->user_agent,
            'created_at' => $entry->created_at->toIso8601String(),
        ];
    }
}
