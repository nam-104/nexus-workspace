<?php

namespace App\Modules\HRM\Application\Imports;

use App\Modules\HRM\Infrastructure\Persistence\Models\ImportJob;
use App\Shared\Infrastructure\Storage\TenantStorage;
use Throwable;

/**
 * The life of an import row: taken by the worker, ended with its report, and, whatever happens, the file it came from gone.
 * An import that is not ended blocks the next one of its workspace, so every way out ends it (ImportJob has one at a time).
 */
final class ImportJobs
{
    public function __construct(private readonly TenantStorage $storage) {}

    /** Takes a PENDING import for the worker; null when it is not PENDING any more (somebody else has it, or it is over). */
    public function claim(string $id): ?ImportJob
    {
        $taken = ImportJob::query()->whereKey($id)->where('status', 'PENDING')->update(['status' => 'RUNNING', 'started_at' => now(), 'updated_at' => now()]);

        return $taken === 1 ? ImportJob::query()->find($id) : null;
    }

    /**
     * Ends an import: its status, its counts and its report, and no file path any more.
     *
     * @param  list<array{row: int, column: string|null, code: string}>  $errors
     */
    public function finish(string $id, string $status, ?int $totalRows, int $created, array $errors, int $errorCount): bool
    {
        // Only an import that is still open: one that has just been ended is never overwritten.
        return ImportJob::query()->whereKey($id)->whereIn('status', ['PENDING', 'RUNNING'])->update([
            'status' => $status,
            'total_rows' => $totalRows,
            'created_count' => $created,
            'error_count' => $errorCount,
            'errors' => $errors === [] ? null : json_encode($errors, JSON_THROW_ON_ERROR),
            'file_path' => null,
            'finished_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }

    /** Ends an import that did not end by itself (the worker was killed, the time ran out): FAILED with the reason. */
    public function abandon(string $id, string $code): void
    {
        $job = ImportJob::query()->whereKey($id)->whereIn('status', ['PENDING', 'RUNNING'])->first();
        if ($job === null) {
            return;
        }

        if ($this->finish($id, 'FAILED', null, 0, [['row' => 0, 'column' => null, 'code' => $code]], 1)) {
            $this->deleteFile($job->file_path);
        }
    }

    /** Deletes the file of an import and forgets where it was; never throws, so it can sit in a finally. */
    public function deleteFile(?string $path): void
    {
        if ($path === null) {
            return;
        }

        try {
            $this->storage->deleteTemporary($path);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function read(string $path): ?string
    {
        return $this->storage->getTemporary($path);
    }

    /** Puts an uploaded file where the worker reads it. */
    public function store(string $path, string $content): void
    {
        $this->storage->putTemporary($path, $content);
    }
}
