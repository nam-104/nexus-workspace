<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\Contracts\ScopedRecord;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\WorkspaceFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A project workspace of one tenant: a group of projects with its own members. Not the tenant, which the rest of the
 * code calls a workspace as well.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Workspace extends Model implements ScopedRecord
{
    /** @use HasFactory<WorkspaceFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'workspaces';

    /** @var array<string, bool>|null what the caller may do with it: set by WorkspaceAccess::tell(), not a column */
    public ?array $abilities = null;

    protected $fillable = ['code', 'name', 'description'];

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

    public function scopeWorkspaceId(): ?string
    {
        return $this->id;
    }

    public function scopeProjectId(): ?string
    {
        return null;
    }

    public function scopeOwners(): ?array
    {
        return null;
    }

    protected static function newFactory(): WorkspaceFactory
    {
        return WorkspaceFactory::new();
    }
}
