<?php

namespace App\Modules\HRM\Application\Employees;

use App\Shared\Contracts\AuditLogger;
use App\Shared\Http\Resources\GuardedResource;
use Illuminate\Http\Request;

/**
 * Writes the audit entry for a response that shows confidential employee fields (docs/security/security-policy.md,
 * mục 7: reading Confidential data is audited). The controller calls flush() after every EmployeeResource of the
 * response is built and before it returns; the entry is written inside the transaction of the request, so when the log
 * cannot be written the request fails with 500 and nobody gets the data.
 *
 * One entry for the whole response, which can be a page of employees: the ids and the names of the fields, never the
 * values. A response that shows nothing confidential writes nothing.
 */
final class ConfidentialReadAudit
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  string|null  $employeeId  the employee of a single-record response, null for a list
     */
    public function flush(Request $request, ?string $employeeId = null): void
    {
        $disclosed = GuardedResource::takeDisclosed($request);
        if ($disclosed === []) {
            return;
        }

        $fields = array_values(array_unique(array_merge(...array_values($disclosed))));
        sort($fields);

        $this->audit->record('employee.confidential_read', 'employee', $employeeId, newValues: [
            'fields' => $fields,
            'employee_ids' => array_map('strval', array_keys($disclosed)),
            'count' => count($disclosed),
        ]);
    }
}
