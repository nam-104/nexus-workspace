<?php

namespace App\Modules\Work\Application\Comments;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use App\Shared\Contracts\PermissionChecker;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Who may do what with the comments of a task or a project. Who sees the task or the project sees its comments; nobody
 * touches a comment on something they do not see (any more).
 *
 * - Writing: comment.create, and a role that does more than look (WorkPlaces::mayContribute).
 * - Changing: only the writer, while they may still write there.
 * - Deleting: the writer, while they may still write there; who runs the project; and comment.moderate.
 *
 * The routes to write and to change check comment.create; the one to delete has no single permission, so it is asked here.
 * Whether the project is archived is ManageComments' question, asked under its lock.
 */
final class CommentAccess
{
    public function __construct(
        private readonly WorkPlaces $places,
        private readonly PermissionChecker $permissions,
    ) {}

    public function forCreate(Request $request, WorkPlace $place): void
    {
        $this->require($this->places->mayContribute($request, $place));
    }

    /** What the comment is on, for reading what hangs on it. */
    public function forRead(Request $request, Comment $comment): WorkPlace
    {
        return $this->placeOf($request, $comment);
    }

    public function forUpdate(Request $request, Comment $comment): WorkPlace
    {
        $place = $this->placeOf($request, $comment);
        $this->require($this->wrote($request, $comment) && $this->places->mayContribute($request, $place));

        return $place;
    }

    public function forDelete(Request $request, Comment $comment): WorkPlace
    {
        $place = $this->placeOf($request, $comment);
        $this->require(
            ($this->wrote($request, $comment) && $this->holds($request, 'comment.create') && $this->places->mayContribute($request, $place))
            || $this->holds($request, 'comment.moderate')
            || $this->places->manages($request, $place));

        return $place;
    }

    /** What the comment is on, when the caller sees it: 404 when it is gone, 403 when it is out of their scope. */
    private function placeOf(Request $request, Comment $comment): WorkPlace
    {
        return $comment->task_id === null
            ? $this->places->project($request, $comment->project_id)
            : $this->places->task($request, $comment->task_id);
    }

    private function wrote(Request $request, Comment $comment): bool
    {
        return $comment->created_by !== null && $comment->created_by === self::callerId($request);
    }

    private function holds(Request $request, string $permission): bool
    {
        return $this->permissions->allows(self::callerId($request), $permission);
    }

    private static function callerId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    private function require(bool $allowed): void
    {
        if (! $allowed) {
            throw new AuthorizationException;
        }
    }
}
