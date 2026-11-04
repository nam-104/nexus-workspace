<?php

namespace App\Modules\Authorization\Presentation\Http\Resources;

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Domain\SystemRole;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Role;
use App\Shared\Contracts\DataScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A role and its permissions. The Owner role has no stored grants: it shows every permission of the catalog at the
 * TENANT scope, which is what the owner flag gives, and is never editable. Load "permissions" (active ones) first.
 *
 * @property Role $resource
 */
class RoleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $this->resource;
        $owner = $role->systemRole() === SystemRole::Owner;

        if ($owner) {
            $permissions = array_map(fn (string $code) => ['code' => $code, 'data_scope' => DataScope::Tenant->value], PermissionCatalog::codes());
        } else {
            $permissions = $role->permissions
                ->map(fn (Permission $p) => ['code' => $p->action, 'data_scope' => $p->grant->data_scope->value])
                ->values()
                ->all();
        }
        usort($permissions, fn (array $a, array $b) => strcmp($a['code'], $b['code']));

        return [
            'id' => $role->id,
            'name' => $role->name,
            'code' => $role->code,
            'is_system' => $role->is_system,
            'editable' => ! $owner,
            'permissions' => $permissions,
            'created_at' => $role->created_at->toIso8601String(),
            'updated_at' => $role->updated_at->toIso8601String(),
        ];
    }
}
