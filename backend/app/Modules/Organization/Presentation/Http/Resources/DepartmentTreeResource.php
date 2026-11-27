<?php

namespace App\Modules\Organization\Presentation\Http\Resources;

use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A node of the department tree with its sub-departments. The children are already loaded on the model.
 *
 * @property Department $resource
 */
class DepartmentTreeResource extends JsonResource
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
            'children' => self::collection($department->children)->resolve($request),
        ];
    }
}
