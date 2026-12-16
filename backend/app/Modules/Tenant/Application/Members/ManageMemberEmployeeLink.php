<?php

namespace App\Modules\Tenant\Application\Members;

use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\EmployeeAccountLink;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Linking a member of the current workspace to their employee record, and ending the link. Runs inside the tenant
 * context; the route checks member.update.
 *
 * - The link is one to one and written on both sides in one transaction: tenant_users.employee_id (the source) and
 *   employees.user_id (its mirror, kept through EmployeeAccountLink). The database refuses a second link on either side.
 * - Locks are taken member first, employee second, everywhere. Deleting an employee locks the employee and then reads
 *   the members, so a link and a delete of the same employee wait for each other instead of crossing.
 * - Whoever links needs employee.view over the employee. An employee outside their scope answers like one that does not
 *   exist, so the answer cannot be used to find out which ids exist.
 */
final class ManageMemberEmployeeLink
{
    public function __construct(
        private readonly EmployeeAccountLink $employees,
        private readonly AuditLogger $audit,
        private readonly DataScopeFilter $scope,
        private readonly PermissionChecker $permissions,
    ) {}

    /**
     * @throws AuthorizationException when the person who links does not hold employee.view at all
     * @throws BusinessException member_not_active (409), member_already_linked (409), employee_not_found (422), employee_terminated (422), employee_already_linked (409)
     */
    public function link(Request $request, TenantUser $member, string $employeeId): TenantUser
    {
        $actorId = (string) $request->user()?->getAuthIdentifier();
        if ($actorId === '' || ! $this->permissions->allows($actorId, 'employee.view')) {
            throw new AuthorizationException;
        }

        try {
            return DB::transaction(function () use ($request, $member, $employeeId): TenantUser {
                $current = $this->lockedMember($member);

                if ($current->status === 'INVITED') {
                    throw new BusinessException('member_not_active', 'This person has not accepted the invitation yet.', 409);
                }
                if ($current->employee_id !== null) {
                    throw new BusinessException('member_already_linked', 'This member is already linked to an employee. Unlink them first.', 409);
                }

                $target = $this->employees->lockForLinking($employeeId);
                if ($target === null || ! $this->scope->covers($request, 'employee.view', $target)) {
                    throw new BusinessException('employee_not_found', 'The employee does not exist.', 422);
                }
                if ($target->isTerminated()) {
                    throw new BusinessException('employee_terminated', 'This employee has left. A member cannot be linked to them.', 422);
                }
                if ($target->userId !== null) {
                    throw new BusinessException('employee_already_linked', 'This employee is already linked to a member.', 409);
                }

                $current->forceFill(['employee_id' => $employeeId])->save();
                $this->employees->assignUser($employeeId, $current->user_id);

                $this->audit->record('member.employee_linked', 'member', $current->id, [], ['user_id' => $current->user_id, 'employee_id' => $employeeId]);

                return $current;
            });
        } catch (QueryException $e) {
            // Last line of defence: the unique indexes, if something got past the checks above.
            throw $this->conflictOf($e) ?? $e;
        }
    }

    /**
     * Ends the link in every status of the member and of the employee (also an employee deleted since). The account and
     * the employee are left as they are.
     *
     * @throws BusinessException member_not_linked (409)
     */
    public function unlink(TenantUser $member): TenantUser
    {
        return DB::transaction(function () use ($member): TenantUser {
            $current = $this->lockedMember($member);
            $employeeId = $current->employee_id;

            if ($employeeId === null) {
                throw new BusinessException('member_not_linked', 'This member is not linked to an employee.', 409);
            }

            $current->forceFill(['employee_id' => null])->save();
            $this->employees->clearUser($employeeId, $current->user_id);

            $this->audit->record('member.employee_unlinked', 'member', $current->id, ['user_id' => $current->user_id, 'employee_id' => $employeeId]);

            return $current;
        });
    }

    /** The member read again under the lock; gone meanwhile (removed) is a 404 like any other missing member. */
    private function lockedMember(TenantUser $member): TenantUser
    {
        return TenantUser::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
    }

    private function conflictOf(QueryException $e): ?BusinessException
    {
        if ($e->getCode() !== '23505') {
            return null;
        }

        return str_contains($e->getMessage(), 'uq_employees_user')
            ? new BusinessException('member_already_linked', 'This member is already linked to an employee.', 409)
            : new BusinessException('employee_already_linked', 'This employee is already linked to a member.', 409);
    }
}
