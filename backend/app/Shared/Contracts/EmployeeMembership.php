<?php

namespace App\Shared\Contracts;

/**
 * Whether a workspace member still points at an employee (tenant_users.employee_id). Implemented by the Tenant module,
 * asked by HRM before it deletes an employee: HRM does not read the membership table itself.
 *
 * Runs inside a tenant context. A removed (soft-deleted) membership does not count; a suspended one does, because
 * its pointer is still there.
 */
interface EmployeeMembership
{
    public function isLinked(string $employeeId): bool;
}
