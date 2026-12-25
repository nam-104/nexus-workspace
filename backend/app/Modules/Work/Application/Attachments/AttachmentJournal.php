<?php

namespace App\Modules\Work\Application\Attachments;

use App\Modules\Work\Events\AttachmentActivityRecorded;
use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Http\Middleware\RequireHumanUser;
use Illuminate\Http\Request;

/**
 * Writes down that a file was attached or deleted: one audit entry and AttachmentActivityRecorded, in the transaction of
 * the action. The name of the file, its size and its comment; after a deletion also whose it was.
 */
final class AttachmentJournal
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Request $request,
    ) {}

    public function record(string $action, Attachment $attachment): void
    {
        $deleted = $attachment->deleted_at !== null;
        $values = ['comment_id' => $attachment->comment_id, 'file_name' => $attachment->original_name, 'size_bytes' => $attachment->size_bytes];
        if ($deleted) {
            $values['created_by'] = $attachment->created_by;
        }
        [$old, $new] = $deleted ? [$values, []] : [[], $values];
        $place = ['project_id' => $attachment->project_id, 'task_id' => $attachment->task_id];

        $this->audit->record($action, 'attachment', $attachment->id, $old === [] ? [] : $place + $old, $new === [] ? [] : $place + $new);
        event(new AttachmentActivityRecorded($action, $attachment->project_id, $attachment->task_id, $attachment->id, RequireHumanUser::personId($this->request), $old, $new));
    }
}
