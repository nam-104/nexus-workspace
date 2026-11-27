<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\DepartmentTree;
use App\Shared\Contracts\EmployeePlacement;
use App\Shared\Contracts\MemberEmployee;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Contracts\ScopedRecord;
use App\Shared\Exceptions\UnsupportedDataScopeException;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use LogicException;

/**
 * Narrows queries, and answers for single records, by the data scope of a permission (docs/plan/p1-11-data-scope-ke-hoach.md).
 *
 * - TENANT: everything in the workspace.
 * - DEPARTMENT: rows of the caller's department and of every department below it.
 * - OWN: the caller's own employee row; for a table whose rows do not belong to an employee, the caller's department.
 * - Not held, no employee, no department (for OWN and DEPARTMENT), not a person: nothing.
 * - TEAM, PARTICIPANT: UnsupportedDataScopeException, never "nothing" and never "everything".
 *
 * What a person reaches is worked out once per request and permission and kept on the request, so checking the rows of a
 * long list costs the same few statements as checking one. It is never kept longer: moving an employee to another
 * department sends no permission event.
 */
class DataScopeEvaluator implements DataScopeFilter
{
    public const string REQUEST_KEY = 'authz.data_scope';

    public function __construct(
        private readonly PermissionChecker $permissions,
        private readonly MemberEmployee $employees,
        private readonly EmployeePlacement $placement,
        private readonly DepartmentTree $tree,
        private readonly TenantContext $context,
    ) {}

    public function apply(EloquentBuilder|QueryBuilder $query, Request $request, string $permission, ScopeColumns $columns): void
    {
        $reach = $this->reach($request, $permission);

        match ($reach->scope) {
            DataScope::Tenant => null,
            DataScope::Own => $this->applyOwn($query, $reach, $columns),
            DataScope::Department => $this->applyDepartment($query, $reach, $columns),
            default => $query->whereRaw('false'),
        };
    }

    public function covers(Request $request, string $permission, ScopedRecord $record): bool
    {
        $reach = $this->reach($request, $permission);

        return match ($reach->scope) {
            DataScope::Tenant => true,
            DataScope::Own => $this->ownCovers($reach, $record),
            DataScope::Department => $this->departmentCovers($reach, $record),
            default => false,
        };
    }

    public function coversTenant(Request $request, string $permission): bool
    {
        return $this->reach($request, $permission)->scope === DataScope::Tenant;
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    private function applyOwn(EloquentBuilder|QueryBuilder $query, ScopeReach $reach, ScopeColumns $columns): void
    {
        [$column, $value] = $columns->employee !== null
            ? [$columns->employee, $reach->employeeId]
            : [$columns->department, $reach->departmentId];

        if ($value === null || $column === null) {
            $query->whereRaw('false');

            return;
        }

        $query->where($column, $value);
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    private function applyDepartment(EloquentBuilder|QueryBuilder $query, ScopeReach $reach, ScopeColumns $columns): void
    {
        if ($columns->department === null) {
            throw new LogicException('A table without a department column cannot be narrowed by the DEPARTMENT scope.');
        }

        if ($reach->departmentId === null) {
            $query->whereRaw('false');

            return;
        }

        $this->tree->whereInSubtree($query, $columns->department, $reach->departmentId);
    }

    private function ownCovers(ScopeReach $reach, ScopedRecord $record): bool
    {
        $employee = $record->scopeEmployeeId();
        if ($employee !== null) {
            return $reach->employeeId !== null && $employee === $reach->employeeId;
        }

        $department = $record->scopeDepartmentId();

        return $department !== null && $department === $reach->departmentId;
    }

    private function departmentCovers(ScopeReach $reach, ScopedRecord $record): bool
    {
        $department = $record->scopeDepartmentId();
        if ($department === null || $reach->departmentId === null) {
            return false;
        }

        $reach->subtree ??= $this->tree->subtreeIds($reach->departmentId);

        return in_array($department, $reach->subtree, true);
    }

    private function reach(Request $request, string $permission): ScopeReach
    {
        $caller = $request->user();
        $tenantId = $this->context->current();
        if ($caller === null || ! RequireHumanUser::isPerson($caller) || $tenantId === null) {
            return new ScopeReach(null);
        }

        $userId = (string) $caller->getAuthIdentifier();
        $key = "{$tenantId}:{$userId}:{$permission}";
        $known = $request->attributes->get(self::REQUEST_KEY);
        $known = is_array($known) ? $known : [];
        if (($known[$key] ?? null) instanceof ScopeReach) {
            return $known[$key];
        }

        $reach = $this->work($tenantId, $userId, $permission);
        $request->attributes->set(self::REQUEST_KEY, [...$known, $key => $reach]);

        return $reach;
    }

    private function work(string $tenantId, string $userId, string $permission): ScopeReach
    {
        $scope = $this->permissions->scope($userId, $permission);

        if ($scope === DataScope::Team || $scope === DataScope::Participant) {
            throw new UnsupportedDataScopeException($permission, $scope);
        }
        if ($scope !== DataScope::Own && $scope !== DataScope::Department) {
            return new ScopeReach($scope);
        }

        $employeeId = $this->employees->employeeIdOf($tenantId, $userId);

        return new ScopeReach($scope, $employeeId, $employeeId === null ? null : $this->placement->departmentIdOf($employeeId));
    }
}
