<?php

namespace App\Modules\HRM\Presentation\Http\Controllers;

use App\Modules\HRM\Application\Exports\ExportEmployees;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * @group Employee export
 *
 * Exporting employees to a CSV file, from the workspace named by `X-Tenant-ID`. Needs a signed-in person (not an integration
 * token) who holds `employee.export` and `employee.view`.
 */
class EmployeeExportController
{
    /**
     * Export the employees
     *
     * The employees the person's `employee.view` scope reaches, narrowed by the filters and the order of the list
     * (`filter[department_id]`, `filter[position_id]`, `filter[status]`, `filter[q]`, `filter[national_id]`, `sort`; `page`
     * and `per_page` are ignored), as a CSV file in UTF-8 with a byte order mark: a header, then a row per employee, with the
     * columns that an import reads (`employee_code`, `full_name`, `email`, `phone`, `joined_date`, `department_code`,
     * `position_code`). The confidential columns (`salary`, `salary_currency`, `contract_type`, `contract_start_date`,
     * `contract_end_date`, `national_id`, `date_of_birth`, `address`, `bank_account`) are in the file only for a person who holds the
     * matching `employee.*.view`, and a row has them filled only when the scope of that permission reaches its employee. A
     * cell that starts with `=`, `+`, `-`, `@`, a tab or a line break gets a `'` in front so that a spreadsheet does not take
     * it for a formula. One export holds at most 10,000 employees; more is `422`. The export, and the confidential fields
     * it holds, are recorded in the audit log before the file is answered.
     *
     * @queryParam filter[department_id] string Only the employees of this department itself (a UUID). Example: 0198a1c2-0000-7000-8000-000000000021
     * @queryParam filter[position_id] string Only the employees with this position (a UUID). Example: 0198a1c2-0000-7000-8000-000000000030
     * @queryParam filter[status] string Only the employees with this status. Example: ACTIVE
     * @queryParam filter[q] string A part of the name, the code or the email. Example: nguyen
     * @queryParam filter[national_id] string Exactly this national id. Needs `employee.personal_data.view`. Example: 079201003456
     * @queryParam sort string Fields to sort by. Example: employee_code
     *
     * @response 200 scenario="The file" employee_code,full_name,email,phone,joined_date,department_code,position_code
     * @response 401 {"error": {"code": "unauthenticated", "message": "Authentication is required."}}
     * @response 403 {"error": {"code": "forbidden", "message": "This action is not permitted."}}
     * @response 422 {"error": {"code": "export_too_large", "message": "There are more employees than one export holds. Narrow the filters.", "details": {"limit": 10000, "count": 12000}}}
     */
    public function index(Request $request, ExportEmployees $export): Response
    {
        $file = $export->export($request);

        return response($file, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="employees-'.now()->format('Ymd').'.csv"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
