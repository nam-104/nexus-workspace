<?php

namespace App\Modules\Work\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What somebody did in a project, or to a task of it (task_id). Rows are only added: the database refuses the rest.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string|null $task_id
 * @property string|null $batch_id the activity of the project that this one, of a single task, is part of
 * @property string|null $actor_id the user who did it; null when it was not a person
 * @property string $action
 * @property string $subject_type
 * @property string $subject_id
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property Carbon $occurred_at
 */
class Activity extends Model
{
    use BelongsToTenant, HasUuids;

    /** Filled when read for the API (ActivityReader): the name of the actor, the people the values name, and the task. */
    public ?string $actorName = null;

    /** @var list<array{id: string, full_name: string}> */
    public array $people = [];

    /** @var array{id: string, code: string, title: string}|null */
    public ?array $task = null;

    /** What can be acted on; the database holds the same list. */
    public const SUBJECTS = ['project', 'project_column', 'project_label', 'sprint', 'task', 'comment', 'attachment'];

    protected $table = 'activities';

    public $timestamps = false;

    /** occurred_at has microseconds, and the order of a timeline needs them. */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** Who did it and when are not mass assignable, nor is the tenant (BelongsToTenant). */
    protected $fillable = ['project_id', 'task_id', 'batch_id', 'action', 'subject_type', 'subject_id', 'old_values', 'new_values'];

    protected $casts = ['old_values' => 'array', 'new_values' => 'array', 'occurred_at' => 'datetime'];
}
