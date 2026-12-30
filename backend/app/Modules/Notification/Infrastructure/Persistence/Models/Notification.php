<?php

namespace App\Modules\Notification\Infrastructure\Persistence\Models;

use App\Modules\Notification\Domain\NotificationType;
use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something one member of the tenant is told, in the app, by email or both. Holds ids only: titles and names are read when
 * it is shown, with the rights the person has then.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $tenant_user_id whom it is for
 * @property NotificationType $type
 * @property string $project_id
 * @property string|null $task_id null for a comment on the project itself
 * @property string|null $comment_id
 * @property Carbon|null $due_date the date that was near, which the task may have left since
 * @property string|null $actor_id the user who did it; null when nobody did (a due date) or it was not a person
 * @property bool $in_app
 * @property bool $by_email
 * @property Carbon|null $read_at
 * @property Carbon|null $email_taken_at when it was taken for an email, which comes before sending it, or left out of one
 * @property Carbon $created_at
 */
class Notification extends Model
{
    use BelongsToTenant, HasUuids;

    /** Filled when read for the API (NotificationReader): the task, or the project when it is about that, and who did it. */
    public ?string $actorName = null;

    /** @var array{id: string, code: string, title: string}|null */
    public ?array $task = null;

    /** @var array{id: string, code: string, name: string}|null */
    public ?array $project = null;

    protected $table = 'notifications';

    /** The database writes created_at. */
    public $timestamps = false;

    /** The order of the list needs the microseconds. */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** Nothing here ever comes from input. */
    protected $fillable = [];

    protected $casts = [
        'type' => NotificationType::class, 'due_date' => 'date:Y-m-d', 'in_app' => 'boolean', 'by_email' => 'boolean',
        'read_at' => 'datetime', 'email_taken_at' => 'datetime', 'created_at' => 'datetime',
    ];
}
