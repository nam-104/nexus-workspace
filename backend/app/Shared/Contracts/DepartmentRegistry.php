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

    /**
     * The live departments of the workspace with these codes, as code => id; a code nobody has is not in the answer. One
     * query for any number of codes (split inside), no lock: for checking a file before anything is written.
     *
     * @param  list<string>  $codes
     * @return array<string, string>
     */
    public function idsByCodes(array $codes): array;

    /**
     * The codes of these departments, as id => code; a department that is gone or is not the workspace's is not in the answer.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function codesByIds(array $ids): array;

    /**
     * Which of these departments are still live, under the same advisory lock as isLiveUnderLock, taken once for the lot
     * (an import gives many employees a department in one transaction).
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function liveIdsUnderLock(array $ids): array;
}
