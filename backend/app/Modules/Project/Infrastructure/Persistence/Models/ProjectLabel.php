<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\ProjectLabelFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A label of one project, given to its tasks. The name is unique in the project, ignoring case; the color is "#RRGGBB"
 * in upper case. Hard-deleted, taking its place on tasks with it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string $name
 * @property string $color
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ProjectLabel extends Model
{
    /** @use HasFactory<ProjectLabelFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $table = 'project_labels';

    protected $fillable = ['project_id', 'name', 'color'];

    protected static function newFactory(): ProjectLabelFactory
    {
        return ProjectLabelFactory::new();
    }
}
