<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use App\Modules\Project\Infrastructure\Persistence\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A project. status_before_archive is set only while the project is ARCHIVED: the status restoring goes back to.
 * abilities is what the caller may do with it (ProjectAccess::tell, which every answer goes through).
 *
 * @property Project $resource
 */
class ProjectResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $project = $this->resource;

        return [
            'id' => $project->id,
            'workspace_id' => $project->workspace_id,
            'code' => $project->code,
            'name' => $project->name,
            'description' => $project->description,
            'status' => $project->status,
            'status_before_archive' => $project->status_before_archive,
            'created_by' => $project->created_by,
            'created_at' => $project->created_at->toIso8601String(),
            'updated_at' => $project->updated_at->toIso8601String(),
            'abilities' => $project->abilities,
        ];
    }
}
