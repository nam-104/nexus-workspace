<?php

namespace App\Modules\HRM\Infrastructure\Jobs;

use App\Modules\HRM\Application\Imports\ImportJobs;
use App\Modules\HRM\Application\Imports\RunEmployeeImport;
use App\Shared\Infrastructure\Queue\TenantScopedJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs an import of employees in the queue, inside the workspace that was current when it was asked for (the queue hook
 * writes it into the payload). Carries only the id of the import: the file, the person and the mode are read from its row.
 * Not tried again: an import that stopped half way would have to be checked again from the top, and the person can upload
 * the file once more. If the worker is killed or the time runs out, failed() ends the import so the workspace is not shut out.
 */
final class ImportEmployees implements ShouldQueue, TenantScopedJob
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(private readonly string $importJobId)
    {
        $this->afterCommit();
    }

    public function handle(RunEmployeeImport $import): void
    {
        $import->run($this->importJobId);
    }

    public function failed(Throwable $e): void
    {
        app(ImportJobs::class)->abandon($this->importJobId, 'interrupted');
    }
}
