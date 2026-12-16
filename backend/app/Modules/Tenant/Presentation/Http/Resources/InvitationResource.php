<?php

namespace App\Modules\Tenant\Presentation\Http\Resources;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;
use App\Modules\Tenant\Infrastructure\Persistence\Models\InvitationRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An invitation as the people who send them see it. The token and its hash are never in it.
 *
 * @property Invitation $resource
 */
class InvitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $invitation = $this->resource;

        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'status' => $invitation->statusAt(now()),
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'invited_by_user_id' => $invitation->invited_by_user_id,
            'role_ids' => $invitation->roles->map(fn (InvitationRole $role) => $role->role_id)->sort()->values()->all(),
            'link_employee_by_email' => (bool) $invitation->link_employee_by_email,
            'created_at' => $invitation->created_at->toIso8601String(),
        ];
    }
}
