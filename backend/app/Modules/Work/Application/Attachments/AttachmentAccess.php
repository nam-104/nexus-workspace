<?php

namespace App\Modules\Work\Application\Attachments;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Who may attach a file to a task or a project: attachment.create (checked by the route) and a role there that does more
 * than look. A file on a comment is a change of the comment: CommentAccess::forUpdate asks for its writer.
 */
final class AttachmentAccess
{
    public function __construct(private readonly WorkPlaces $places) {}

    public function forUpload(Request $request, WorkPlace $place): void
    {
        if (! $this->places->mayContribute($request, $place)) {
            throw new AuthorizationException;
        }
    }
}
