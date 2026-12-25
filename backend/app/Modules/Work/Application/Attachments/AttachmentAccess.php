<?php

namespace App\Modules\Work\Application\Attachments;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Shared\Contracts\PermissionChecker;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Who may do what with attached files. Who sees the task or the project sees its files.
 *
 * - Attaching to a task or a project: attachment.create (checked by the route) and a role there that does more than look.
 *   A file on a comment is a change of the comment: CommentAccess::forUpdate asks for its writer.
 * - Deleting: who uploaded it, while they may still attach there; who runs the project; and attachment.moderate. The route
 *   has no single permission, so it is asked here.
 */
final class AttachmentAccess
{
    public function __construct(
        private readonly WorkPlaces $places,
        private readonly PermissionChecker $permissions,
    ) {}

    /** What the file is on, when the caller sees it: 404 when it is gone, 403 when it is out of their scope. */
    public function forView(Request $request, Attachment $attachment): WorkPlace
    {
        return $attachment->task_id === null
            ? $this->places->project($request, $attachment->project_id)
            : $this->places->task($request, $attachment->task_id);
    }

    public function forDelete(Request $request, Attachment $attachment): WorkPlace
    {
        $place = $this->forView($request, $attachment);
        $caller = (string) $request->user()?->getAuthIdentifier();
        $allowed = ($attachment->created_by === $caller && $this->permissions->allows($caller, 'attachment.create') && $this->places->mayContribute($request, $place))
            || $this->permissions->allows($caller, 'attachment.moderate')
            || $this->places->manages($request, $place);

        if (! $allowed) {
            throw new AuthorizationException;
        }

        return $place;
    }

    public function forUpload(Request $request, WorkPlace $place): void
    {
        if (! $this->places->mayContribute($request, $place)) {
            throw new AuthorizationException;
        }
    }
}
