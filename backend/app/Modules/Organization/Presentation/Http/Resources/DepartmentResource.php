<?php

namespace App\Modules\Organization\Presentation\Http\Resources;

use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A department of the tree.
 *
 * @property Department $resource
 */
class DepartmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $department = $this->resource;

        return [
            'id' => $department->id,
            'parent_id' => $department->parent_id,
            'name' => $department->name,
            'code' => $department->code,
            'created_at' => $department->created_at->toIso8601String(),
        ];
    }
}
