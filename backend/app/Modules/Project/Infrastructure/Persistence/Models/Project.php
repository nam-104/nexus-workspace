<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\Contracts\ScopedRecord;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A project of one project workspace. Its code is unique in the tenant among live projects. Archiving is a status:
 * status_before_archive holds what restoring goes back to, and only an archived project has one (a CHECK holds to it).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $workspace_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $status
 * @property string|null $status_before_archive
 * @property int $next_task_number the number the next task of the project takes (never given twice)
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Project extends Model implements ScopedRecord
{
    /** @use HasFactory<ProjectFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    public const STATUSES = ['PLANNED', 'ACTIVE', 'ON_HOLD', 'COMPLETED', 'ARCHIVED'];

    protected $table = 'projects';

    /** @var array<string, bool>|null what the caller may do with it: set by ProjectAccess::tell(), not a column */
    public ?array $abilities = null;

    /** The status, what it goes back to and the creator are set by the use cases, never from input. */
    protected $fillable = ['workspace_id', 'code', 'name', 'description'];

    protected $casts = ['next_task_number' => 'integer'];

    public function scopeEmployeeId(): ?string
    {
        return null;
    }

    public function scopeDepartmentId(): ?string
    {
        return null;
    }

    public function scopeTeamId(): ?string
    {
        return null;
    }

    /** Known, but PARTICIPANT looks at the project itself (scopeProjectId) and never at it. */
    public function scopeWorkspaceId(): ?string
    {
        return $this->workspace_id;
    }

    public function scopeProjectId(): ?string
    {
        return $this->id;
    }

    public function scopeOwners(): ?array
    {
        return null;
    }

    protected static function newFactory(): ProjectFactory
    {
        return ProjectFactory::new();
    }
}
