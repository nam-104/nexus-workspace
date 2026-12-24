<?php

namespace App\Modules\Project\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A column of the Kanban board of one project. It stands for one status, which never changes (the tasks in it carry the
 * same one, held by the database); a status may have several columns. The name is unique in the project, ignoring case.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string $name
 * @property string $status
 * @property int $position
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ProjectColumn extends Model
{
    use BelongsToTenant, HasUuids;

    /** What a new project starts with: status => name, in the order of the board. */
    public const DEFAULTS = [
        'TODO' => 'Cần làm',
        'IN_PROGRESS' => 'Đang làm',
        'IN_REVIEW' => 'Đang duyệt',
        'DONE' => 'Hoàn thành',
        'CANCELLED' => 'Đã huỷ',
    ];

    /** The most columns one project has. */
    public const MAX_PER_PROJECT = 20;

    protected $table = 'project_columns';

    protected $fillable = ['project_id', 'name', 'status', 'position'];

    protected $casts = ['position' => 'integer'];
}
