<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use App\Modules\Project\Infrastructure\Persistence\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A project workspace. abilities is what the caller may do with it (WorkspaceAccess::tell, which every answer goes through).
 *
 * @property Workspace $resource
 */
class WorkspaceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $workspace = $this->resource;

        return [
            'id' => $workspace->id,
            'code' => $workspace->code,
            'name' => $workspace->name,
            'description' => $workspace->description,
            'created_by' => $workspace->created_by,
            'created_at' => $workspace->created_at->toIso8601String(),
            'updated_at' => $workspace->updated_at->toIso8601String(),
            'abilities' => $workspace->abilities,
        ];
    }
}
