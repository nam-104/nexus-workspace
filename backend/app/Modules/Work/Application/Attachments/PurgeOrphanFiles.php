<?php

namespace App\Modules\Work\Application\Attachments;

use App\Modules\Work\Infrastructure\Persistence\Models\Attachment;
use App\Shared\Infrastructure\Storage\TenantStorage;

/**
 * Removes the files of the current tenant that no live attachment points at: those of an upload whose transaction failed
 * at the end, of a deletion that could not reach the disk, and of rows that went with their project. A young file is left
 * alone: it may belong to an upload that has not committed yet.
 */
final class PurgeOrphanFiles
{
    public function __construct(private readonly TenantStorage $storage) {}

    /** @return int how many files were removed */
    public function __invoke(int $olderThanSeconds): int
    {
        $removed = 0;

        foreach (array_chunk($this->storage->filesOlderThan('attachments', $olderThanSeconds), 500) as $paths) {
            $kept = Attachment::query()->whereIn('storage_path', $paths)->pluck('storage_path')->all();

            foreach (array_diff($paths, $kept) as $path) {
                $removed += $this->storage->delete($path) ? 1 : 0;
            }
        }

        return $removed;
    }
}
