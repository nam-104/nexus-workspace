<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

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
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    public const STATUSES = ['PLANNED', 'ACTIVE', 'ON_HOLD', 'COMPLETED', 'ARCHIVED'];

    protected $table = 'projects';

    /** The status, what it goes back to and the creator are set by the use cases, never from input. */
    protected $fillable = ['workspace_id', 'code', 'name', 'description'];

    protected static function newFactory(): ProjectFactory
    {
        return ProjectFactory::new();
    }
}
