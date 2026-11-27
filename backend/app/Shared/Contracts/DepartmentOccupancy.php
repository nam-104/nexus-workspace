<?php

namespace App\Shared\Contracts;

/**
 * Whether people work in a department. Implemented by the HRM module, asked by Organization before it removes one.
 *
 * Runs inside a tenant context. A soft-deleted employee does not count.
 */
interface DepartmentOccupancy
{
    public function hasEmployees(string $departmentId): bool;
}
