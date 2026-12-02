<?php

namespace App\Shared\Contracts;

/**
 * Which employees exist. Implemented by the HRM module, asked by modules that may not read the employees table.
 *
 * Runs inside a tenant context; an employee of another tenant is as unknown as a made-up id.
 */
interface EmployeeDirectory
{
    /**
     * Of the given ids, the ones that belong to an employee who has not been soft-deleted, one statement.
     *
     * @param  list<string>  $employeeIds
     * @return list<string>
     */
    public function existingIds(array $employeeIds): array;
}
