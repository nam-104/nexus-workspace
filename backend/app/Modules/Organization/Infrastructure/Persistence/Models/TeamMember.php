<?php

namespace App\Modules\Organization\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An employee in a team (team_members). The key is (tenant_id, team_id, employee_id).
 *
 * @property string $tenant_id
 * @property string $team_id
 * @property string $employee_id
 * @property Carbon $created_at
 */
class TeamMember extends Model
{
    use BelongsToTenant;

    protected $table = 'team_members';

    public $incrementing = false;

    public $timestamps = false;

    /** tenant_id comes from the current tenant (BelongsToTenant), never from input. */
    protected $fillable = ['team_id', 'employee_id'];

    protected $casts = ['created_at' => 'datetime'];

    /**
     * Updates and deletes address the row by its whole composite key (Eloquent knows a single key only).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        foreach (['tenant_id', 'team_id', 'employee_id'] as $column) {
            $query->where($column, $this->getOriginal($column) ?? $this->getAttribute($column));
        }

        return $query;
    }
}
