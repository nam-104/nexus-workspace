<?php

namespace App\Shared\Contracts;

/**
 * Whether a department can still be given to an employee. Implemented by the Organization module, asked by HRM when it
 * sets an employee's department (the foreign key does not refuse a soft-deleted department).
 *
 * Runs inside a tenant context and inside the transaction that writes the employee. It first takes the advisory lock
 * that every change of the department structure takes (departments:<tenant>), so a department being deleted and an
 * employee being given to it are one after the other, never both at once: the delete then sees the employee, or this
 * answers false.
 */
interface DepartmentRegistry
{
    public function isLiveUnderLock(string $departmentId): bool;
}
