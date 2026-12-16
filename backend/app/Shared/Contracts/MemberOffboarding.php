<?php

namespace App\Shared\Contracts;

use App\Shared\Exceptions\BusinessException;

/**
 * What happens to the member linked to an employee when the employee leaves (is terminated) and when they come back.
 * Implemented by the Tenant module, called by HRM inside the transaction of the status change: HRM never reads the
 * membership table or the tokens itself.
 *
 * Runs inside a tenant context and inside the transaction of the caller. Locks are taken member first, employee second
 * (see EmployeeAccountLink), so the caller reads the member with lockMemberOf() before it touches the employee row, and
 * checks with linkedMemberId() after it has locked that row that nobody linked or unlinked in between.
 */
interface MemberOffboarding
{
    /** Locks (SELECT ... FOR UPDATE) the member linked to the employee and returns the id of the membership, or null. */
    public function lockMemberOf(string $employeeId): ?string;

    /** The id of the membership linked to the employee, read without a lock, or null. */
    public function linkedMemberId(string $employeeId): ?string;

    /**
     * The employee has left. The linked member, when they are active, is suspended (and says why), and the integration
     * tokens they made in this workspace are revoked. The account, their device tokens and their other workspaces are left
     * as they are. A member who is already suspended keeps their status and their reason (only their tokens are revoked). Everything is audited.
     *
     * @throws BusinessException owner_cannot_be_offboarded (409) when the linked member owns the workspace
     */
    public function suspend(string $employeeId): void;

    /**
     * The employee came back. The linked member is active again if, and only if, they were suspended because the employee
     * left. A suspension of another kind stays; the tokens that were revoked are not given back.
     */
    public function reinstate(string $employeeId): void;
}
