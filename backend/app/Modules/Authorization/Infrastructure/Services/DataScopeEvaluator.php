<?php

namespace App\Modules\Authorization\Infrastructure\Services;

use App\Shared\Contracts\DataScope;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\DepartmentTree;
use App\Shared\Contracts\EmployeeDirectory;
use App\Shared\Contracts\EmployeePlacement;
use App\Shared\Contracts\MemberEmployee;
use App\Shared\Contracts\MembershipVerifier;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\ProjectMembership;
use App\Shared\Contracts\ScopeColumns;
use App\Shared\Contracts\ScopedRecord;
use App\Shared\Contracts\TeamMembership;
use App\Shared\Contracts\WorkspaceMembership;
use App\Shared\Http\Middleware\RequireHumanUser;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Narrows queries, and answers for single records, by the data scope of a permission (docs/plan/p1-11-data-scope-ke-hoach.md).
 *
 * - TENANT: everything in the workspace.
 * - DEPARTMENT: rows of the caller's department and of every department below it.
 * - OWN: the caller's own employee row; for a table whose rows do not belong to an employee, the caller's department.
 *   For a table whose rows belong to people (tasks): the rows the caller made or that are given to them, and only within
 *   the projects the caller reaches, so OWN is never more than PARTICIPANT (someone taken out of a project loses its tasks).
 * - TEAM: the caller's own employee row and the rows of everybody who shares a team with them (a table of employees); the
 *   teams they are in (the table of teams). Never less than OWN: someone in no team still reaches their own row. A table
 *   with neither an employee nor a team column cannot be narrowed by TEAM and gives nothing, with a warning in the log.
 * - Not held, no employee, no department (for OWN and DEPARTMENT), no employee (for TEAM), not a person: nothing.
 * - PARTICIPANT: for a table with a project column (the projects themselves, and what is in a project), the projects the
 *   caller reaches: the ones they are an active member of, and every one of a workspace they are an active OWNER of. For
 *   a table with only a workspace column (the workspaces themselves), the workspaces they are an active member of. A table
 *   with neither cannot be narrowed by PARTICIPANT and gives nothing, with a warning in the log.
 *
 * What a person reaches is worked out once per request and permission and kept on the request, so checking the rows of a
 * long list costs the same few statements as checking one. It is never kept longer: moving an employee to another
 * department, or into another team, sends no permission event.
 */
class DataScopeEvaluator implements DataScopeFilter
{
    public const string REQUEST_KEY = 'authz.data_scope';

    public function __construct(
        private readonly PermissionChecker $permissions,
        private readonly MemberEmployee $employees,
        private readonly EmployeePlacement $placement,
        private readonly DepartmentTree $tree,
        private readonly TeamMembership $teams,
        private readonly EmployeeDirectory $directory,
        private readonly WorkspaceMembership $workspaces,
        private readonly ProjectMembership $projects,
        private readonly MembershipVerifier $memberships,
        private readonly TenantContext $context,
    ) {}

    public function apply(EloquentBuilder|QueryBuilder $query, Request $request, string $permission, ScopeColumns $columns): void
    {
        $this->narrow($query, $this->reach($request, $permission), $permission, $columns);
    }

    public function applyForUser(EloquentBuilder|QueryBuilder $query, string $userId, string $permission, ScopeColumns $columns): void
    {
        $tenantId = $this->context->current();
        $this->narrow($query, $tenantId === null ? new ScopeReach(null) : $this->work($tenantId, $userId, $permission), $permission, $columns);
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    private function narrow(EloquentBuilder|QueryBuilder $query, ScopeReach $reach, string $permission, ScopeColumns $columns): void
    {
        match ($reach->scope) {
            DataScope::Tenant => null,
            DataScope::Own => $this->applyOwn($query, $reach, $columns),
            DataScope::Department => $this->applyDepartment($query, $reach, $columns),
            DataScope::Team => $this->applyTeam($query, $reach, $columns, $permission),
            DataScope::Participant => $this->applyParticipant($query, $reach, $columns, $permission),
            default => $query->whereRaw('false'),
        };
    }

    public function covers(Request $request, string $permission, ScopedRecord $record): bool
    {
        return $this->reaches($this->reach($request, $permission), $permission, $record);
    }

    public function coversForUser(string $userId, string $permission, ScopedRecord $record): bool
    {
        $tenantId = $this->context->current();

        return $tenantId !== null && $this->reaches($this->work($tenantId, $userId, $permission), $permission, $record);
    }

    public function coversTenant(Request $request, string $permission): bool
    {
        return $this->reach($request, $permission)->scope === DataScope::Tenant;
    }

    private function reaches(ScopeReach $reach, string $permission, ScopedRecord $record): bool
    {
        return match ($reach->scope) {
            DataScope::Tenant => true,
            DataScope::Own => $this->ownCovers($reach, $record),
            DataScope::Department => $this->departmentCovers($reach, $record),
            DataScope::Team => $this->teamCovers($reach, $record, $permission),
            DataScope::Participant => $this->participantCovers($reach, $record, $permission),
            default => false,
        };
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    private function applyOwn(EloquentBuilder|QueryBuilder $query, ScopeReach $reach, ScopeColumns $columns): void
    {
        if ($columns->ownedByPeople()) {
            $this->applyOwnByPeople($query, $reach, $columns);

            return;
        }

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

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    private function applyTeam(EloquentBuilder|QueryBuilder $query, ScopeReach $reach, ScopeColumns $columns, string $permission): void
    {
        if ($columns->employee !== null) {
            $this->applyTeamOfEmployees($query, $reach, $columns->employee);
        } elseif ($columns->team !== null) {
            $query->whereIn($columns->team, $reach->teamIds ?? []);
        } else {
            $this->cannotNarrow($permission);
            $query->whereRaw('false');
        }
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    private function applyParticipant(EloquentBuilder|QueryBuilder $query, ScopeReach $reach, ScopeColumns $columns, string $permission): void
    {
        if ($columns->project !== null) {
            $query->whereIn($columns->project, $this->projectIdsOf($reach));
        } elseif ($columns->workspace !== null) {
            $query->whereIn($columns->workspace, $this->workspaceIdsOf($reach));
        } else {
            $this->cannotNarrow($permission, DataScope::Participant);
            $query->whereRaw('false');
        }
    }

    /**
     * Own row, or an employee who shares a team with the caller. Written as one group so the rest of the query keeps
     * its own conditions; with no team the second half keeps nothing and the own row is all that is left.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    private function applyTeamOfEmployees(EloquentBuilder|QueryBuilder $query, ScopeReach $reach, string $column): void
    {
        if ($reach->employeeId === null) {
            $query->whereRaw('false');

            return;
        }

        $query->where(function ($group) use ($reach, $column): void {
            $group->where($column, $reach->employeeId)
                ->orWhere(function ($shared) use ($reach, $column): void {
                    $this->teams->whereEmployeeInTeams($shared, $column, $reach->teamIds ?? []);
                });
        });
    }

    private function ownCovers(ScopeReach $reach, ScopedRecord $record): bool
    {
        $owners = $record->scopeOwners();
        if ($owners !== null) {
            return $this->ownByPeopleCovers($reach, $record, $owners);
        }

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

    private function teamCovers(ScopeReach $reach, ScopedRecord $record, string $permission): bool
    {
        $employee = $record->scopeEmployeeId();
        if ($employee !== null) {
            if ($reach->employeeId !== null && $employee === $reach->employeeId) {
                return true;
            }

            $reach->teamMembers ??= $this->teams->memberIdsOf($reach->teamIds ?? []);

            return in_array($employee, $reach->teamMembers, true);
        }

        $team = $record->scopeTeamId();
        if ($team !== null) {
            return in_array($team, $reach->teamIds ?? [], true);
        }

        $this->cannotNarrow($permission);

        return false;
    }

    /** The project when the record is in one (the workspace is not looked at then), the workspace otherwise. */
    private function participantCovers(ScopeReach $reach, ScopedRecord $record, string $permission): bool
    {
        $project = $record->scopeProjectId();
        if ($project !== null) {
            return in_array($project, $this->projectIdsOf($reach), true);
        }

        $workspace = $record->scopeWorkspaceId();
        if ($workspace !== null) {
            return in_array($workspace, $this->workspaceIdsOf($reach), true);
        }

        $this->cannotNarrow($permission, DataScope::Participant);

        return false;
    }

    /**
     * Made by the caller or given to them, within the projects the caller reaches (when the table has a project column).
     * One group, so the rest of the query keeps its own conditions.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    private function applyOwnByPeople(EloquentBuilder|QueryBuilder $query, ScopeReach $reach, ScopeColumns $columns): void
    {
        if ($reach->userId === null) {
            $query->whereRaw('false');

            return;
        }
        if ($columns->project !== null) {
            $query->whereIn($columns->project, $this->projectIdsOf($reach));
        }

        $membership = $this->membershipIdOf($reach);
        $query->where(function ($mine) use ($columns, $reach, $membership): void {
            $mine->whereRaw('false');
            if ($columns->creator !== null) {
                $mine->orWhere($columns->creator, $reach->userId);
            }
            if ($columns->assignee !== null && $membership !== null) {
                $mine->orWhere($columns->assignee, $membership);
            }
        });
    }

    /**
     * @param  array{user: string|null, membership: string|null}  $owners
     */
    private function ownByPeopleCovers(ScopeReach $reach, ScopedRecord $record, array $owners): bool
    {
        if ($reach->userId === null) {
            return false;
        }
        $project = $record->scopeProjectId();
        if ($project !== null && ! in_array($project, $this->projectIdsOf($reach), true)) {
            return false;
        }
        if ($owners['user'] !== null && $owners['user'] === $reach->userId) {
            return true;
        }
        $membership = $owners['membership'] === null ? null : $this->membershipIdOf($reach);

        return $membership !== null && $owners['membership'] === $membership;
    }

    private function membershipIdOf(ScopeReach $reach): ?string
    {
        if (! $reach->membershipAsked) {
            $tenantId = $this->context->current();
            $reach->membershipId = $reach->userId === null || $tenantId === null ? null : $this->memberships->activeMembershipId($tenantId, $reach->userId);
            $reach->membershipAsked = true;
        }

        return $reach->membershipId;
    }

    /**
     * @return list<string>
     */
    private function workspaceIdsOf(ScopeReach $reach): array
    {
        return $reach->workspaceIds ??= $reach->userId === null ? [] : $this->workspaces->workspaceIdsOf($reach->userId);
    }

    /**
     * @return list<string>
     */
    private function projectIdsOf(ScopeReach $reach): array
    {
        return $reach->projectIds ??= $reach->userId === null ? [] : $this->projects->projectIdsOf($reach->userId);
    }

    /**
     * A permission was given the TEAM scope for rows that are neither of an employee nor teams (departments). The API
     * does not offer it, so the data was changed by hand: it reaches nothing, as it would with no scope at all, and the
     * log says why (a 500 for every request of the person would be worse than a warning for the operator). The same for
     * PARTICIPANT on rows that are in no workspace and no project.
     */
    private function cannotNarrow(string $permission, DataScope $scope = DataScope::Team): void
    {
        $rows = $scope === DataScope::Team ? 'belong to no employee and are no team' : 'are in no workspace and no project, and are neither';
        Log::warning('data_scope_'.strtolower($scope->value)."_not_applicable: [{$permission}] is given the {$scope->value} scope for rows that {$rows}; it reaches nothing.");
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

        if ($scope === DataScope::Participant) {
            // The workspaces and the projects are asked for when a table needs them (workspaceIdsOf, projectIdsOf below).
            return new ScopeReach($scope, userId: $userId);
        }
        if ($scope !== DataScope::Own && $scope !== DataScope::Department && $scope !== DataScope::Team) {
            return new ScopeReach($scope);
        }

        $employeeId = $this->employees->employeeIdOf($tenantId, $userId);

        if ($scope === DataScope::Team) {
            // An employee who was deleted is nobody (the placement says the same for DEPARTMENT), whatever team rows are left.
            $employeeId = $employeeId !== null && $this->directory->existingIds([$employeeId]) !== [] ? $employeeId : null;
            $reach = new ScopeReach($scope, $employeeId);
            $reach->teamIds = $employeeId === null ? [] : $this->teams->teamIdsOf($employeeId);

            return $reach;
        }

        return new ScopeReach($scope, $employeeId, $employeeId === null ? null : $this->placement->departmentIdOf($employeeId), $userId);
    }
}
