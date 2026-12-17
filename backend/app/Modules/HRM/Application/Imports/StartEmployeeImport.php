<?php

namespace App\Modules\HRM\Application\Imports;

use App\Modules\HRM\Infrastructure\Jobs\ImportEmployees;
use App\Modules\HRM\Infrastructure\Persistence\Models\ImportJob;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Exceptions\BusinessException;
use App\Shared\Support\Csv\CsvLimits;
use App\Shared\Support\Csv\CsvReader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Takes a file of employees that somebody uploaded and has it imported by the queue. Everything that can be said about the
 * file as a whole is said here, at once, before it is kept: whether the person may import at all, whether it is a CSV file
 * in UTF-8 within the limits, whether its columns are the ones of an import and whether they may fill the confidential
 * ones. A file that fails any of these is refused with 422 (403 for the permissions) and is never stored.
 *
 * What is wrong with a row is found by the worker (RunEmployeeImport) and told in the report of the import.
 * A workspace has one import at a time (409 import_in_progress); one that was left without an end (a worker killed) is
 * ended here once it is older than imports.stale_after_minutes, so a workspace is never shut out for good.
 */
final class StartEmployeeImport
{
    public function __construct(
        private readonly ImportJobs $jobs,
        private readonly PermissionChecker $permissions,
    ) {}

    /**
     * @param  string  $mode  dry_run or commit
     *
     * @throws AuthorizationException when the person may not create employees
     * @throws BusinessException csv_* and import_columns_unknown, import_columns_missing, csv_no_rows (422), import_columns_forbidden (403), import_in_progress (409)
     */
    public function start(string $actorId, string $content, string $mode): ImportJob
    {
        if (! $this->permissions->allows($actorId, 'employee.create')) {
            throw new AuthorizationException;
        }

        $document = CsvReader::read($content, CsvLimits::fromConfig());
        if ($document->rows === []) {
            throw new BusinessException('csv_no_rows', 'The file has a header and no rows.', 422);
        }
        $unknown = EmployeeImportColumns::unknown($document->headers);
        if ($unknown !== []) {
            throw new BusinessException('import_columns_unknown', 'The file has columns that an import does not know.', 422, ['columns' => $unknown]);
        }
        $missing = EmployeeImportColumns::missing($document->headers);
        if ($missing !== []) {
            throw new BusinessException('import_columns_missing', 'The file lacks columns that an import needs.', 422, ['columns' => $missing]);
        }
        $forbidden = [];
        foreach (EmployeeImportColumns::groupsIn($document->headers) as $group) {
            if (! $this->permissions->allows($actorId, $group->updatePermission())) {
                $forbidden[] = $group->value;
            }
        }
        if ($forbidden !== []) {
            throw new BusinessException('import_columns_forbidden', 'The file has columns that you may not fill.', 403, ['groups' => $forbidden]);
        }

        $this->releaseStale();

        $path = 'imports/'.Str::uuid().'.csv';
        $this->jobs->store($path, $content);

        try {
            $job = DB::transaction(function () use ($actorId, $mode, $path): ImportJob {
                $job = new ImportJob;
                $job->forceFill([
                    'kind' => 'EMPLOYEES', 'mode' => $mode === 'commit' ? 'COMMIT' : 'DRY_RUN', 'status' => 'PENDING',
                    'file_path' => $path, 'created_by_user_id' => $actorId,
                ])->save();

                return $job;
            });
        } catch (QueryException $e) {
            $this->jobs->deleteFile($path);
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'uq_import_jobs_active')) {
                throw new BusinessException('import_in_progress', 'An import of this workspace has not ended yet. Wait for it, then upload again.', 409);
            }

            throw $e;
        }

        ImportEmployees::dispatch($job->id);

        return $job->refresh();
    }

    /** Ends the imports of this workspace that have been waiting or running for longer than anything honest takes. */
    private function releaseStale(): void
    {
        $limit = now()->subMinutes((int) config('imports.stale_after_minutes'));

        foreach (ImportJob::query()->whereIn('status', ['PENDING', 'RUNNING'])->where('updated_at', '<', $limit)->get() as $stale) {
            $this->jobs->abandon($stale->id, 'timed_out');
        }
    }
}
