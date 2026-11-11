<?php

namespace App\Shared\Contracts;

/**
 * Where an employee sits in the organisation. Implemented by the HRM module.
 *
 * Runs inside a tenant context. A soft-deleted employee, an employee without a department and an unknown id all give
 * null. Called on every request; the answer is never cached across requests.
 */
interface EmployeePlacement
{
    public function departmentIdOf(string $employeeId): ?string;
}
