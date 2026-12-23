<?php

namespace App\Modules\Organization\Infrastructure\Persistence\Models;

use App\Shared\Contracts\ScopedRecord;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A node of the department tree of one tenant.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $parent_id
 * @property string $name
 * @property string $code
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Department extends Model implements ScopedRecord
{
    use BelongsToTenant;

    /** @use HasFactory<DepartmentFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'departments';

    protected $fillable = ['name', 'code', 'parent_id'];

    /**
     * @return BelongsTo<Department, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Department, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function scopeEmployeeId(): ?string
    {
        return null;
    }

    public function scopeDepartmentId(): ?string
    {
        return $this->id;
    }

    public function scopeTeamId(): ?string
    {
        return null;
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

    protected static function newFactory(): DepartmentFactory
    {
        return DepartmentFactory::new();
    }
}
