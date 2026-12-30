<?php

namespace App\Modules\Project\Presentation\Http\Resources;

use App\Modules\Project\Infrastructure\Persistence\Models\WorkspaceMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A person in a project workspace, as WorkspaceRoster reads them: status is that of their tenant membership (a member
 * who is not ACTIVE holds nothing in the workspace until they are again).
 *
 * @property WorkspaceMember $resource
 */
class WorkspaceMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $member = $this->resource;

        return [
            'workspace_id' => $member->workspace_id,
            'user_id' => $member->user_id,
            'full_name' => $member->fullName,
            'role' => $member->role,
            'status' => $member->status,
            'created_at' => $member->created_at->toIso8601String(),
        ];
    }
}
