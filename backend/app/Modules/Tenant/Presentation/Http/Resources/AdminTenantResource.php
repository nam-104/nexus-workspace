<?php

namespace App\Modules\Tenant\Presentation\Http\Resources;

use App\Shared\Http\Resources\GuardedResource;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use stdClass;

/**
 * A tenant as the platform administrator sees it: the company, its state and plan, and how many members it has. Nothing
 * of its data.
 *
 * @property stdClass $resource
 */
class AdminTenantResource extends GuardedResource
{
    protected function guardedFields(): array
    {
        return [];
    }

    protected function fields(Request $request): array
    {
        $tenant = $this->resource;

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'status' => $tenant->status,
            'plan_code' => $tenant->plan_code,
            'member_count' => (int) $tenant->member_count,
            'created_at' => Carbon::parse($tenant->created_at)->toIso8601String(),
        ];
    }
}
