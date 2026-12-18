<?php

namespace App\Modules\Tenant\Presentation\Http\Resources;

use App\Modules\Tenant\Infrastructure\Services\MemberRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A member of the workspace as the member list shows them: who they are, whether they own the workspace, their status
 * (and, for a suspended member, whether it is their employee leaving that suspended them) and their roles, and the employee record they are linked to (its id only; the profile is HR's). Nothing else about the person is here (phone, ID number and the like belong to the HR profile).
 *
 * @property MemberRow $resource
 */
class MemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $member = $this->resource;

        return [
            'id' => $member->userId,
            'full_name' => $member->fullName,
            'email' => $member->email,
            'membership_status' => $member->membershipStatus,
            'suspension_reason' => $member->suspensionReason,
            'is_owner' => $member->isOwner,
            'employee_id' => $member->employeeId,
            'roles' => $member->roles,
            'joined_at' => $member->joinedAt->toIso8601String(),
        ];
    }
}
