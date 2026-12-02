<?php

namespace App\Modules\Organization\Application\Teams;

use App\Modules\Organization\Application\Departments\DepartmentTreeLock;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Organization\Infrastructure\Persistence\Models\Team;
use App\Modules\Organization\Infrastructure\Persistence\Models\TeamMember;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\EmployeeDirectory;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Teams of the current workspace and who is in them. Runs inside the tenant context; the route checks the team.*
 * permission, TeamAccess the scope.
 *
 * - A team is made in a department and stays there. Making one takes the department structure lock, the same one
 *   deleting a department takes, so a team is never made in a department that is being deleted.
 * - Changes to the members and the deletion of a team take the row lock of the team, so a team that is being deleted
 *   cannot gain a member in the same instant.
 * - Anybody who is an employee of the workspace can be in a team, of any department.
 */
final class ManageTeams
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EmployeeDirectory $employees,
    ) {}

    public function create(string $name, string $departmentId): Team
    {
        return DB::transaction(function () use ($name, $departmentId): Team {
            DepartmentTreeLock::acquire();

            if (Department::query()->whereKey($departmentId)->doesntExist()) {
                throw new BusinessException('team_department_not_found', 'The department does not exist.', 422);
            }
            if ($this->nameTaken($departmentId, $name)) {
                throw self::nameTakenError($name);
            }

            try {
                $team = Team::query()->create(['name' => $name, 'department_id' => $departmentId]);
            } catch (QueryException $e) {
                // The unique index on live names, should a writer outside this use case have raced us.
                throw $e->getCode() === '23505' ? self::nameTakenError($name) : $e;
            }

            $this->audit->record('team.created', 'team', $team->id, newValues: ['name' => $name, 'department_id' => $departmentId]);

            return $team;
        });
    }

    public function rename(Team $team, string $name): Team
    {
        return DB::transaction(function () use ($team, $name): Team {
            if ($name === $team->name) {
                return $team;
            }
            if ($this->nameTaken($team->department_id, $name, $team->id)) {
                throw self::nameTakenError($name);
            }

            $old = $team->name;
            try {
                $team->update(['name' => $name]);
            } catch (QueryException $e) {
                throw $e->getCode() === '23505' ? self::nameTakenError($name) : $e;
            }

            $this->audit->record('team.updated', 'team', $team->id, ['name' => $old], ['name' => $name]);

            return $team;
        });
    }

    /**
     * Soft-deletes a team nobody is in. Its name is free again afterwards.
     */
    public function delete(Team $team): void
    {
        DB::transaction(function () use ($team): void {
            // Read again under the lock: a member may have been added while this request waited for it.
            $team = $this->lock($team);

            // The same people the member list shows: an employee who was deleted does not keep the team from going.
            $members = TeamMember::query()->where('team_id', $team->id);
            $this->employees->whereExist($members, 'team_members.employee_id');
            if ($members->exists()) {
                throw new BusinessException('team_has_members', 'People are still in this team. Take them out first.', 409);
            }

            $team->delete();
            $this->audit->record('team.deleted', 'team', $team->id, ['name' => $team->name, 'department_id' => $team->department_id]);
        });
    }

    public function addMember(Team $team, string $employeeId): TeamMember
    {
        return DB::transaction(function () use ($team, $employeeId): TeamMember {
            $team = $this->lock($team);

            if ($this->employees->existingIds([$employeeId]) === []) {
                throw new BusinessException('team_employee_not_found', 'The employee does not exist.', 422);
            }
            if (TeamMember::query()->where('team_id', $team->id)->where('employee_id', $employeeId)->exists()) {
                throw new BusinessException('team_member_exists', 'This employee is already in the team.', 409);
            }

            TeamMember::query()->create(['team_id' => $team->id, 'employee_id' => $employeeId]);
            $this->audit->record('team.member_added', 'team', $team->id, newValues: ['employee_id' => $employeeId]);

            // Read back for created_at, which the database sets (the key has no single id to refresh by).
            return TeamMember::query()->where('team_id', $team->id)->where('employee_id', $employeeId)->firstOrFail();
        });
    }

    public function removeMember(Team $team, string $employeeId): void
    {
        DB::transaction(function () use ($team, $employeeId): void {
            $team = $this->lock($team);

            $member = TeamMember::query()->where('team_id', $team->id)->where('employee_id', $employeeId)->first()
                ?? throw (new ModelNotFoundException)->setModel(TeamMember::class);

            $member->delete();
            $this->audit->record('team.member_removed', 'team', $team->id, ['employee_id' => $employeeId]);
        });
    }

    /** The team read again with its row locked; gone (deleted meanwhile) is a 404 like any other. */
    private function lock(Team $team): Team
    {
        return Team::query()->whereKey($team->id)->lockForUpdate()->firstOrFail();
    }

    private function nameTaken(string $departmentId, string $name, ?string $exceptId = null): bool
    {
        return Team::query()
            ->where('department_id', $departmentId)
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    private static function nameTakenError(string $name): BusinessException
    {
        return new BusinessException('team_name_taken', "Another team of this department is already called [{$name}].", 409);
    }
}
