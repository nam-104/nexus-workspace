<?php

namespace App\Modules\Work\Presentation\Http\Resources;

use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A comment, as CommentReader reads it. body is the Markdown as written, to edit it; body_html the same made safe, to show
 * it, with the names of the people mentioned (@{user id} in body). A deleted comment keeps the place of its replies and says
 * nothing: both are null, nobody is mentioned and no file is shown.
 *
 * @property Comment $resource
 */
class CommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $comment = $this->resource;
        $deleted = $comment->deleted_at !== null;

        return [
            'id' => $comment->id,
            'project_id' => $comment->project_id,
            'task_id' => $comment->task_id,
            'parent_id' => $comment->parent_comment_id,
            'body' => $deleted ? null : $comment->body,
            'body_html' => $deleted ? null : $comment->bodyHtml,
            'mentions' => array_map(fn (string $id, string $name): array => ['id' => $id, 'full_name' => $name], array_keys($comment->mentioned), $comment->mentioned),
            'author' => $comment->created_by === null ? null : ['id' => $comment->created_by, 'full_name' => $comment->authorName],
            'attachments' => array_map(fn (Attachment $file): array => (new AttachmentResource($file))->toArray($request), $comment->files),
            'reply_count' => $comment->reply_count,
            'created_at' => $comment->created_at->toIso8601String(),
            'edited_at' => $comment->edited_at?->toIso8601String(),
            'deleted_at' => $comment->deleted_at?->toIso8601String(),
        ];
    }
}
