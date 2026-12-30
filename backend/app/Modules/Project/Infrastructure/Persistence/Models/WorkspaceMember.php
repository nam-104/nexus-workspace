<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\WorkspaceMemberFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A person in a project workspace (workspace_members), by their tenant membership. The key is
 * (tenant_id, workspace_id, tenant_user_id). The member list reads user_id and status of tenant_users along with it.
 *
 * @property string $tenant_id
 * @property string $workspace_id
 * @property string $tenant_user_id
 * @property string $role
 * @property Carbon $created_at
 * @property string|null $user_id read from tenant_users by the member queries
 * @property string|null $status read from tenant_users by the member queries
 */
class WorkspaceMember extends Model
{
    /** @use HasFactory<WorkspaceMemberFactory> */
    use BelongsToTenant, HasFactory;

    public const OWNER = 'OWNER';

    public const ROLES = ['OWNER', 'MEMBER', 'VIEWER'];

    protected $table = 'workspace_members';

    /** The name of the person, from Identity: set by MemberNames, not a column. */
    public ?string $fullName = null;

    public $incrementing = false;

    public $timestamps = false;

    /** tenant_id comes from the current tenant (BelongsToTenant), never from input. */
    protected $fillable = ['workspace_id', 'tenant_user_id', 'role'];

    protected $casts = ['created_at' => 'datetime'];

    /**
     * Updates and deletes address the row by its whole composite key (Eloquent knows a single key only).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        foreach (['tenant_id', 'workspace_id', 'tenant_user_id'] as $column) {
            $query->where($column, $this->getOriginal($column) ?? $this->getAttribute($column));
        }

        return $query;
    }

    protected static function newFactory(): WorkspaceMemberFactory
    {
        return WorkspaceMemberFactory::new();
    }
}
