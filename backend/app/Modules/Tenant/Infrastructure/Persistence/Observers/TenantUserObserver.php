<?php

namespace App\Modules\Tenant\Infrastructure\Persistence\Observers;

use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\EmployeeAccountLink;

/**
 * A member who is removed lets go of their employee: employees.user_id is cleared in the transaction of the removal, so
 * the link never stays on the employee's side alone. The member row keeps its own pointer as a trace of who they were,
 * and drops it when the member is restored.
 *
 * Runs after the row is updated, so the member row is locked before the employee row (the order the link takes them).
 * The removal has to run in a transaction; a delete through a query builder skips model events and must not be used.
 */
final class TenantUserObserver
{
    public function __construct(private readonly EmployeeAccountLink $employees) {}

    public function deleted(TenantUser $member): void
    {
        if ($member->employee_id !== null) {
            $this->employees->clearUser($member->employee_id, $member->user_id);
        }
    }

    /**
     * A member who comes back starts unlinked: the pointer they kept is a trace, and the employee it names may have been
     * deleted or linked to someone else since. restore() on a row that was never removed changes nothing.
     */
    public function restoring(TenantUser $member): void
    {
        if ($member->trashed()) {
            $member->employee_id = null;
        }
    }
}
