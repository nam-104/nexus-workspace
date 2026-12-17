<?php

namespace App\Modules\HRM\Application\Imports;

use App\Modules\HRM\Infrastructure\Persistence\Models\ImportJob;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\DepartmentRegistry;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\PositionRegistry;
use App\Shared\Exceptions\BusinessException;
use App\Shared\Support\Csv\CsvLimits;
use App\Shared\Support\Csv\CsvReader;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Does an import that was asked for: reads the file, checks all of it, and when there is nothing wrong and the import is
 * not a trial, writes every row in one transaction. Runs in the queue, inside the workspace of the import, on behalf of the
 * person who asked (the permissions and the scopes it applies are theirs, asked again now: they may have changed).
 *
 * All or nothing: one row that is wrong and nothing is written. The report holds the first errors and how many there were,
 * and never a value of the file. Whatever happens, the import ends (an import that never ends would block the workspace)
 * and the file it came from is deleted.
 */
final class RunEmployeeImport
{
    public function __construct(
        private readonly ImportJobs $jobs,
        private readonly EmployeeImportChecker $checker,
        private readonly EmployeeBulkWriter $writer,
        private readonly DepartmentRegistry $departments,
        private readonly PositionRegistry $positions,
        private readonly PermissionChecker $permissions,
        private readonly AuditLogger $audit,
    ) {}

    public function run(string $importJobId): void
    {
        $job = $this->jobs->claim($importJobId);
        if ($job === null) {
            return;
        }
        $path = $job->file_path;

        try {
            $this->process($job, $path);
        } catch (Throwable $e) {
            report($e);
            $this->jobs->finish($job->id, 'FAILED', null, 0, [['row' => 0, 'column' => null, 'code' => 'unexpected_error']], 1);
        } finally {
            $this->jobs->deleteFile($path);
        }
    }

    private function process(ImportJob $job, ?string $path): void
    {
        $actor = $job->created_by_user_id;
        if ($actor === null || ! $this->permissions->allows($actor, 'employee.import') || ! $this->permissions->allows($actor, 'employee.create')) {
            $this->fail($job, 'forbidden');

            return;
        }

        $content = $path === null ? null : $this->jobs->read($path);
        if ($content === null) {
            $this->fail($job, 'file_missing');

            return;
        }

        try {
            $document = CsvReader::read($content, CsvLimits::fromConfig());
        } catch (BusinessException $e) {
            $this->fail($job, $e->errorCode);

            return;
        }
        if ($document->rows === []) {
            $this->fail($job, 'no_rows');

            return;
        }

        $plan = $this->checker->check($document, $actor);
        if (! $plan->valid()) {
            $this->jobs->finish($job->id, 'FAILED', $plan->totalRows, 0, $plan->errors, $plan->errorCount);

            return;
        }
        if ($job->mode === 'DRY_RUN') {
            $this->jobs->finish($job->id, 'SUCCEEDED', $plan->totalRows, 0, [], 0);

            return;
        }

        $this->commit($job, $plan, $actor);
    }

    private function commit(ImportJob $job, EmployeeImportPlan $plan, string $actor): void
    {
        try {
            DB::transaction(function () use ($job, $plan, $actor): void {
                $this->assertStillLive($plan);

                $created = $this->writer->write($plan->rows, (int) config('imports.chunk'));

                // One entry for the whole import, with the names of the confidential groups it had and never a value.
                $this->audit->record('employee.imported', 'import_job', $job->id, newValues: [
                    'import_job_id' => $job->id, 'created_count' => $created, 'total_rows' => $plan->totalRows, 'sensitive_groups' => $plan->sensitiveGroups,
                ], actorId: $actor);
                $this->jobs->finish($job->id, 'SUCCEEDED', $plan->totalRows, $created, [], 0);
            });
        } catch (ImportRowsChanged $e) {
            $this->jobs->finish($job->id, 'FAILED', $plan->totalRows, 0, $e->errors, count($e->errors));
        } catch (QueryException $e) {
            // Somebody took a code, an email or an ID number between the check and the write.
            if ($e->getCode() !== '23505') {
                throw $e;
            }
            $column = match (true) {
                str_contains($e->getMessage(), 'uq_employees_code') => 'employee_code',
                str_contains($e->getMessage(), 'uq_employees_email') => 'email',
                str_contains($e->getMessage(), 'uq_employees_national_id') => 'national_id',
                default => null,
            };
            $this->jobs->finish($job->id, 'FAILED', $plan->totalRows, 0, [['row' => 0, 'column' => $column, 'code' => 'already_exists']], 1);
        }
    }

    /**
     * The departments and positions the rows use must still be live now that the locks that keep them from being deleted are
     * held (one lock for all the departments, one for all the positions).
     *
     * @throws ImportRowsChanged
     */
    private function assertStillLive(EmployeeImportPlan $plan): void
    {
        $used = ['department_id' => [], 'position_id' => []];
        foreach ($plan->rows as $row) {
            foreach (array_keys($used) as $field) {
                if (isset($row['attributes'][$field])) {
                    $used[$field][$row['attributes'][$field]][] = $row['row'];
                }
            }
        }

        $gone = [
            'department_code' => array_diff(array_keys($used['department_id']), $this->departments->liveIdsUnderLock(array_keys($used['department_id']))),
            'position_code' => array_diff(array_keys($used['position_id']), $this->positions->liveIdsUnderLock(array_keys($used['position_id']))),
        ];

        $errors = [];
        foreach ($gone['department_code'] as $id) {
            foreach ($used['department_id'][$id] as $row) {
                $errors[] = ['row' => $row, 'column' => 'department_code', 'code' => 'department_not_found'];
            }
        }
        foreach ($gone['position_code'] as $id) {
            foreach ($used['position_id'][$id] as $row) {
                $errors[] = ['row' => $row, 'column' => 'position_code', 'code' => 'position_not_found'];
            }
        }
        if ($errors !== []) {
            usort($errors, fn (array $a, array $b): int => $a['row'] <=> $b['row']);

            throw new ImportRowsChanged(array_slice($errors, 0, (int) config('imports.max_errors')));
        }
    }

    private function fail(ImportJob $job, string $code): void
    {
        $this->jobs->finish($job->id, 'FAILED', null, 0, [['row' => 0, 'column' => null, 'code' => $code]], 1);
    }
}
