<?php

namespace App\Modules\Work\Application\Attachments;

use App\Modules\Project\Contracts\WorkPlace;
use App\Modules\Project\Contracts\WorkPlaces;
use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Shared\Infrastructure\Storage\TenantStorage;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes one attached file of the current tenant. AttachmentAccess has checked who. The row stays, marked deleted; the
 * file leaves the disk once that is committed, never before, so a rollback loses nothing. A file that could not be
 * removed then is left for the cleanup (PurgeOrphanFiles).
 */
final class DeleteAttachment
{
    public function __construct(
        private readonly WorkPlaces $places,
        private readonly TenantStorage $storage,
        private readonly AttachmentJournal $journal,
    ) {}

    public function delete(WorkPlace $place, Attachment $attachment): void
    {
        DB::transaction(function () use ($place, $attachment): void {
            $this->places->hold($place);
            // Deleted meanwhile is a 404 like any other.
            $found = Attachment::query()->whereKey($attachment->id)->lockForUpdate()->firstOrFail();
            $found->delete();
            $this->journal->record('attachment.deleted', $found);

            DB::afterCommit(function () use ($found): void {
                try {
                    $this->storage->delete($found->storage_path);
                } catch (Throwable $e) {
                    report($e);
                }
            });
        });
    }
}
