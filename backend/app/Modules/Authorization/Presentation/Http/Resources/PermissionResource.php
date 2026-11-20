<?php

namespace App\Modules\Authorization\Presentation\Http\Resources;

use App\Modules\Authorization\Domain\PermissionCatalog;
use App\Modules\Authorization\Infrastructure\Persistence\Models\Permission;
use App\Shared\Contracts\DataScope;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One permission of the catalog, for drawing the permission by scope matrix of a role: its code, the group it belongs
 * to, whether it reaches business data (and so can be given at a scope), and the scopes it can be given at.
 *
 * @property Permission $resource
 */
class PermissionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $permission = $this->resource;
        // The rows are a copy of the catalog, so every active one has its definition; a row the catalog no longer has is
        // shown as the plain on/off permission it was stored as.
        $definition = PermissionCatalog::find($permission->action);
        $scopes = $definition === null ? [DataScope::Tenant] : $definition->allowedScopes();

        return [
            'code' => $permission->action,
            'module' => $permission->module,
            'description' => $definition === null ? $permission->description : $definition->description,
            'scoped' => $definition !== null && $definition->scoped,
            'allowed_scopes' => array_map(fn (DataScope $scope) => $scope->value, $scopes),
        ];
    }
}
