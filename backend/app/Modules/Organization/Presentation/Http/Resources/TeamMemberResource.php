<?php

namespace App\Modules\Organization\Presentation\Http\Resources;

use App\Modules\Organization\Infrastructure\Persistence\Models\TeamMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An employee in a team: the employee is named by id; the employee list answers for the rest.
 *
 * @property TeamMember $resource
 */
class TeamMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $member = $this->resource;

        return [
            'team_id' => $member->team_id,
            'employee_id' => $member->employee_id,
            'created_at' => $member->created_at->toIso8601String(),
        ];
    }
}
