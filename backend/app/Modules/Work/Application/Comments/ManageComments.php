<?php

namespace App\Modules\Work\Application\Comments;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use App\Modules\Work\Infrastructure\Services\CommentReader;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;

/**
 * Comments on the tasks and projects of the current tenant. Runs inside the tenant context; CommentAccess has checked who.
 *
 * - The place is held first (WorkPlaces::hold: 404 when it is gone, 409 when the project is archived), then the comment.
 * - A reply goes under a live comment of the same task or project that is no reply itself (422 comment_parent_invalid
 *   otherwise), locked for share, which deleting it waits for.
 * - The same text again changes nothing. Deleting is soft; the replies stay.
 *
 * Every change writes one audit entry, which says who did what to which comment and never what the comment says.
 */
final class ManageComments
{
    public function __construct(
        private readonly WorkPlaces $places,
        private readonly CommentReader $reader,
        private readonly AuditLogger $audit,
    ) {}

    public function create(WorkPlace $place, string $body, ?string $parentId, string $writerId): Comment
    {
        $id = DB::transaction(function () use ($place, $body, $parentId, $writerId): string {
            $this->places->hold($place);
            $parent = $parentId === null ? null : $this->parent($place, $parentId);

            $comment = new Comment(['project_id' => $place->projectId, 'task_id' => $place->taskId, 'parent_comment_id' => $parent?->id, 'body' => $body]);
            $comment->forceFill(['created_by' => $writerId])->save();
            $this->audit->record('comment.created', 'comment', $comment->id, newValues: self::whereabouts($comment));

            return $comment->id;
        });

        return $this->reader->read($id);
    }

    public function update(WorkPlace $place, Comment $comment, string $body): Comment
    {
        DB::transaction(function () use ($place, $comment, $body): void {
            $comment = $this->lock($place, $comment);
            if ($comment->body === $body) {
                return;
            }
            $comment->forceFill(['body' => $body, 'edited_at' => now()])->save();
            $this->audit->record('comment.updated', 'comment', $comment->id, newValues: self::whereabouts($comment));
        });

        return $this->reader->read($comment->id);
    }

    public function delete(WorkPlace $place, Comment $comment): void
    {
        DB::transaction(function () use ($place, $comment): void {
            $comment = $this->lock($place, $comment);
            $comment->delete();
            // Whose it was: it may be another person's.
            $this->audit->record('comment.deleted', 'comment', $comment->id, self::whereabouts($comment) + ['created_by' => $comment->created_by]);
        });
    }

    /** The comment read again under its lock; deleted meanwhile is a 404 like any other. */
    private function lock(WorkPlace $place, Comment $comment): Comment
    {
        $this->places->hold($place);

        return Comment::query()->whereKey($comment->id)->lockForUpdate()->firstOrFail();
    }

    private function parent(WorkPlace $place, string $id): Comment
    {
        return Comment::query()
            ->where('project_id', $place->projectId)->where('task_id', $place->taskId)->whereNull('parent_comment_id')
            ->whereKey($id)->sharedLock()->first()
            ?? throw new BusinessException('comment_parent_invalid', 'A reply needs a comment of the same task or project that is not a reply itself.', 422);
    }

    /** @return array{project_id: string, task_id: string|null, parent_id: string|null} */
    private static function whereabouts(Comment $comment): array
    {
        return ['project_id' => $comment->project_id, 'task_id' => $comment->task_id, 'parent_id' => $comment->parent_comment_id];
    }
}
