<?php

namespace App\Modules\Tenant\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A role an invitation will give when it is accepted (invitation_roles). The key is (tenant_id, invitation_id, role_id).
 * The role itself belongs to another module, so only its id is kept here.
 *
 * @property string $tenant_id
 * @property string $invitation_id
 * @property string $role_id
 */
class InvitationRole extends Model
{
    use BelongsToTenant;

    protected $table = 'invitation_roles';

    public $incrementing = false;

    public $timestamps = false;

    /** tenant_id comes from the current tenant (BelongsToTenant), never from input. */
    protected $fillable = ['invitation_id', 'role_id'];

    /**
     * Updates and deletes address the row by its whole composite key (Eloquent knows a single key only).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        foreach (['tenant_id', 'invitation_id', 'role_id'] as $column) {
            $query->where($column, $this->getOriginal($column) ?? $this->getAttribute($column));
        }

        return $query;
    }
}
