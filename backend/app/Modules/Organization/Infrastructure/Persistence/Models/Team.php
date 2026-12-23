<?php

namespace App\Modules\Organization\Infrastructure\Persistence\Models;

use App\Shared\Contracts\ScopedRecord;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A team of one tenant: it belongs to one department for good (the department is where it is managed from), and people
 * of any department can be in it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $department_id
 * @property string $name
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Team extends Model implements ScopedRecord
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $table = 'teams';

    /** department_id is set when the team is made and never changed after. */
    protected $fillable = ['name', 'department_id'];

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function scopeEmployeeId(): ?string
    {
        return null;
    }

    public function scopeDepartmentId(): ?string
    {
        return $this->department_id;
    }

    public function scopeTeamId(): ?string
    {
        return $this->id;
    }

    public function scopeWorkspaceId(): ?string
    {
        return null;
    }

    public function scopeProjectId(): ?string
    {
        return null;
    }

    public function scopeOwners(): ?array
    {
        return null;
    }
}
