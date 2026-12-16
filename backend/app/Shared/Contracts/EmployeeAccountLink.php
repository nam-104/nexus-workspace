<?php

namespace App\Shared\Contracts;

/**
 * The employee's side of the link between a member and an employee (employees.user_id, the mirror of
 * tenant_users.employee_id). Implemented by the HRM module, used by the Tenant module, which keeps the member's side: the
 * Tenant module never reads or writes the employees table itself.
 *
 * Runs inside a tenant context and inside the transaction of the caller. Locks are always taken in the same order,
 * the member row first and the employee row second (deleting an employee takes only the employee row and then reads the
 * members), so the two can never wait for each other.
 */
interface EmployeeAccountLink
{
    /**
     * The employee, read with SELECT ... FOR UPDATE, or null when there is none of this workspace that is not deleted.
     */
    public function lockForLinking(string $employeeId): ?EmployeeLinkTarget;

    /**
     * The employee of the workspace that is not deleted and has this email (compared in lower case), read with
     * SELECT ... FOR UPDATE, or null when there is none. For linking a person who accepts an invitation by the address
     * it was sent to.
     */
    public function lockMatchingEmail(string $email): ?EmployeeLinkTarget;

    /** Points the employee at the user. Take lockForLinking() first. */
    public function assignUser(string $employeeId, string $userId): void;

    /**
     * Clears the pointer, also of an employee that was deleted since. With $expectedUserId the pointer is cleared only
     * while it still names that user.
     */
    public function clearUser(string $employeeId, ?string $expectedUserId = null): void;
}
