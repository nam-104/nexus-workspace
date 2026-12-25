<?php

namespace App\Modules\Work\Application\Attachments;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Domain\AttachmentName;
use App\Modules\Work\Domain\AttachmentType;
use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Modules\Work\Infrastructure\Persistence\Models\Comment;
use App\Modules\Work\Infrastructure\Services\AttachmentReader;
use App\Modules\Work\Infrastructure\Services\FileInspector;
use App\Shared\Exceptions\BusinessException;
use App\Shared\Infrastructure\Storage\TenantStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Files attached to the tasks, projects and comments of the current tenant. Runs inside the tenant context;
 * AttachmentAccess or CommentAccess has checked who.
 *
 * - The kind is that of the extension, and the content must be it (422 attachment_type_not_allowed otherwise).
 * - The file is written first, under a name of its own, so that no lock waits for the disk; then the place is held
 *   (404 when it is gone, 409 when the project is archived) and the row written. When that fails the file is removed.
 *   The request's own transaction is around all of it: should that one fail at its commit, the file stays behind, for the
 *   cleanup of files without a row.
 * - A file of a comment hangs where the comment does.
 * - Attaching is written down (AttachmentJournal).
 */
final class ManageAttachments
{
    public function __construct(
        private readonly WorkPlaces $places,
        private readonly AttachmentReader $reader,
        private readonly FileInspector $inspector,
        private readonly TenantStorage $storage,
        private readonly AttachmentJournal $journal,
    ) {}

    public function upload(WorkPlace $place, ?Comment $comment, UploadedFile $file, string $uploaderId): Attachment
    {
        $name = AttachmentName::clean($file->getClientOriginalName());
        $type = AttachmentType::ofName($name);

        if ($type === null || ! $this->inspector->holds($type, $file->getPathname())) {
            throw new BusinessException('attachment_type_not_allowed', 'Only PNG, JPEG, GIF, WebP, PDF, text, CSV and Office files without macros can be attached, and the content must match the extension.', 422);
        }

        $contents = $file->get();

        if ($contents === false) {
            throw new RuntimeException('The uploaded file could not be read.');
        }

        $path = 'attachments/'.Str::uuid7();
        $this->storage->put($path, $contents);

        try {
            $id = DB::transaction(function () use ($place, $comment, $name, $type, $contents, $path, $uploaderId): string {
                $this->places->hold($place);

                if ($comment !== null) {
                    // Deleted meanwhile is a 404 like any other; the lock makes deleting it wait.
                    Comment::query()->whereKey($comment->id)->sharedLock()->firstOrFail();
                }

                $attachment = new Attachment(['project_id' => $place->projectId, 'task_id' => $place->taskId, 'comment_id' => $comment?->id]);
                $attachment->forceFill([
                    'original_name' => $name, 'mime_type' => $type->mimeType(), 'size_bytes' => strlen($contents),
                    'storage_path' => $path, 'created_by' => $uploaderId,
                ])->save();
                $this->journal->record('attachment.created', $attachment);

                return $attachment->id;
            });
        } catch (Throwable $e) {
            $this->storage->delete($path);

            throw $e;
        }

        return $this->reader->read($id);
    }
}
