<?php

namespace App\Modules\HRM\Presentation\Http\Controllers;

use App\Modules\HRM\Application\Imports\StartEmployeeImport;
use App\Modules\HRM\Infrastructure\Persistence\Models\ImportJob;
use App\Modules\HRM\Presentation\Http\Requests\StoreEmployeeImportRequest;
use App\Modules\HRM\Presentation\Http\Resources\ImportJobResource;
use Illuminate\Http\JsonResponse;

/**
 * @group Employee import
 *
 * Importing employees from a CSV file, in the workspace named by `X-Tenant-ID`. Needs a signed-in person (not an integration
 * token) who holds `employee.import` and `employee.create`; every row has to lie in the scope of `employee.create` of that
 * person, and a confidential column needs the matching `employee.*.update` for the row. Employees are only created, never
 * changed: a code or an email that is already used is an error of its row.
 */
class EmployeeImportController
{
    /**
     * Import employees from a file
     *
     * Takes the file and answers at once with `202` and the import, which the queue then works on: read `GET
     * /employees/imports/{import}` until its `status` is `SUCCEEDED` or `FAILED`. The whole file is checked before anything is
     * written (the codes of departments and positions, the rules of an employee, the codes, emails and ID numbers that are
     * taken, the scope of the person who imports). With `mode` `commit` and no error every row is written in one step; with one
     * error nothing is written at all, and the report says which rows and columns (never their values). `dry_run` does the
     * same checks and never writes. A workspace has one import at a time. The file is deleted as soon as the import has ended.
     *
     * A file that cannot be an import at all (not UTF-8, too big, no header, columns that are not known) is refused at once
     * with `422`, and one that has confidential columns the person may not fill with `403`.
     *
     * @response 202 {"data": {"id": "0198a1c2-0000-7000-8000-000000000060", "mode": "COMMIT", "status": "PENDING", "total_rows": null, "created_count": 0, "error_count": 0, "errors": [], "created_by_user_id": "0198a1c2-0000-7000-8000-000000000001", "started_at": null, "finished_at": null, "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 403 {"error": {"code": "import_columns_forbidden", "message": "The file has columns that you may not fill.", "details": {"groups": ["salary"]}}}
     * @response 409 {"error": {"code": "import_in_progress", "message": "An import of this workspace has not ended yet. Wait for it, then upload again."}}
     * @response 422 {"error": {"code": "csv_not_utf8", "message": "The file is not UTF-8. Save it as CSV UTF-8 and upload it again."}}
     * @response 422 {"error": {"code": "import_columns_unknown", "message": "The file has columns that an import does not know.", "details": {"columns": ["nickname"]}}}
     * @response 422 {"error": {"code": "validation_failed", "message": "The given data was invalid.", "details": {"fields": {"mode": ["The selected mode is invalid."]}}}}
     */
    public function store(StoreEmployeeImportRequest $request, StartEmployeeImport $imports): JsonResponse
    {
        $import = $imports->start(
            (string) $request->user()?->getAuthIdentifier(),
            (string) $request->file('file')?->get(),
            (string) $request->validated('mode'),
        );

        return (new ImportJobResource($import))->response()->setStatusCode(202);
    }

    /**
     * Show an import
     *
     * How an import is going and how it ended: `PENDING`, `RUNNING`, `SUCCEEDED` or `FAILED`; for a `commit` the number of
     * employees created; the report with the first 500 errors in the order of the file (`row` is the number of the row in the
     * file, the header being row 1; `column` and `code` say what is wrong) and `error_count` for all of them. A `FAILED`
     * import whose report has one entry on row `0` failed as a whole (`forbidden`, `unexpected_error`, `timed_out` ...).
     * A value of the file is never in the report.
     *
     * @urlParam import string required The import id. Example: 0198a1c2-0000-7000-8000-000000000060
     *
     * @response 200 {"data": {"id": "0198a1c2-0000-7000-8000-000000000060", "mode": "COMMIT", "status": "FAILED", "total_rows": 120, "created_count": 0, "error_count": 2, "errors": [{"row": 7, "column": "email", "code": "invalid_format"}, {"row": 9, "column": "employee_code", "code": "already_exists"}], "created_by_user_id": "0198a1c2-0000-7000-8000-000000000001", "started_at": "2026-11-04T00:00:01+00:00", "finished_at": "2026-11-04T00:00:02+00:00", "created_at": "2026-11-04T00:00:00+00:00"}}
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 404 {"error": {"code": "not_found", "message": "The resource was not found."}}
     */
    public function show(ImportJob $import): JsonResponse
    {
        return (new ImportJobResource($import))->response();
    }
}
