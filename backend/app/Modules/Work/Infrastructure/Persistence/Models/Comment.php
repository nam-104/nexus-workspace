<?php

namespace App\Modules\Work\Infrastructure\Persistence\Models;

use App\Shared\MultiTenancy\Concerns\BelongsToTenant;
use Database\Factories\CommentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A comment on a task, or on a project itself (task_id null). A reply has a parent on the same task or project, and no
 * reply of its own. body is the Markdown as written: never show it as HTML.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $project_id
 * @property string|null $task_id
 * @property string|null $parent_comment_id
 * @property string $body
 * @property string|null $created_by
 * @property Carbon|null $edited_at null: as first written
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $deleted_at
 * @property int $reply_count live replies, only on a comment read by CommentReader (no column)
 */
class Comment extends Model
{
    /** @use HasFactory<CommentFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    /** The longest body, in characters; the database holds to it too. */
    public const MAX_BODY = 10000;

    /** The most people one comment mentions, since each of them is notified. */
    public const MAX_MENTIONS = 20;

    protected $table = 'comments';

    /** With the fraction of the second, which the default drops: comments are sorted by when they were written. */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** The writer and the time of an edit are set by the use cases, never from input. */
    protected $fillable = ['project_id', 'task_id', 'parent_comment_id', 'body'];

    protected $casts = ['edited_at' => 'datetime', 'reply_count' => 'integer'];

    /** The text as safe HTML and the name of the writer: set by CommentReader, never stored. */
    public ?string $bodyHtml = null;

    public ?string $authorName = null;

    /** @var array<string, string> the people mentioned, user id => name, in the order of the text; set by CommentReader too */
    public array $mentioned = [];

    /** @var list<Attachment> its files, the oldest first; set by CommentReader too */
    public array $files = [];

    protected static function newFactory(): CommentFactory
    {
        return CommentFactory::new();
    }
}
