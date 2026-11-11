<?php

namespace App\Shared\Contracts;

/**
 * Which employee a person is in a tenant (tenant_users.employee_id). Implemented by the Tenant module.
 *
 * Runs inside a tenant context. Only an ACTIVE, not soft-deleted membership has an employee here; anyone else, and a
 * member who is not linked to an employee, gets null. Called on every request; the answer is never cached across
 * requests.
 */
interface MemberEmployee
{
    public function employeeIdOf(string $tenantId, string $userId): ?string;
}
