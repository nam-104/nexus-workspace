<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use App\Modules\Project\Infrastructure\Persistence\Models\ProjectLabel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A label of a project.
 *
 * @property ProjectLabel $resource
 */
class ProjectLabelResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $label = $this->resource;

        return [
            'id' => $label->id,
            'project_id' => $label->project_id,
            'name' => $label->name,
            'color' => $label->color,
            'created_at' => $label->created_at->toIso8601String(),
            'updated_at' => $label->updated_at->toIso8601String(),
        ];
    }
}
