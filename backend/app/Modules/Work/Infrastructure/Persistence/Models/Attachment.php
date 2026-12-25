<?php

namespace App\Modules\Work\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\AttachmentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A file attached to a project itself, to a task, or to a comment on either (then task_id is that of the comment).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string|null $task_id
 * @property string|null $comment_id
 * @property string $original_name what the person called the file; only shown, never a path
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $storage_path where TenantStorage keeps the file
 * @property string|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 */
class Attachment extends Model
{
    /** @use HasFactory<AttachmentFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'attachments';

    /** With the fraction of the second, which the default drops: files are sorted by when they were added. */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** What the file is, where it is and who added it are set by the use cases, never from input. */
    protected $fillable = ['project_id', 'task_id', 'comment_id'];

    protected $casts = ['size_bytes' => 'integer'];

    /** The name of who uploaded it: set by AttachmentReader, never stored. */
    public ?string $uploaderName = null;

    protected static function newFactory(): AttachmentFactory
    {
        return AttachmentFactory::new();
    }
}
