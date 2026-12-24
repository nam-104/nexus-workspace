<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectColumn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A column of the board of a project.
 *
 * @property ProjectColumn $resource
 */
class ProjectColumnResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $column = $this->resource;

        return [
            'id' => $column->id,
            'project_id' => $column->project_id,
            'name' => $column->name,
            'status' => $column->status,
            'position' => $column->position,
            'created_at' => $column->created_at->toIso8601String(),
            'updated_at' => $column->updated_at->toIso8601String(),
        ];
    }
}
