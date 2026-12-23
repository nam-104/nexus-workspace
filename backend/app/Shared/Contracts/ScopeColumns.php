<?php

namespace App\Shared\Contracts;

use InvalidArgumentException;

/**
 * Where a table keeps the two things a data scope looks at, so DataScopeFilter can narrow a query on it.
 *
 * - $employee: the column that holds the employee a row belongs to (employees.id for employees), or null when rows of
 *   the table do not belong to an employee. Then OWN means "the department I am in" instead of "my own row".
 * - $department: the column that holds the department of the row (employees.department_id, departments.id), or null
 *   when rows have none; such a table cannot be narrowed by DEPARTMENT.
 * - $team: the column that holds the team a row is (teams.id), or null when rows are not teams. A table with an employee
 *   column is narrowed by TEAM through that column (the employees who share a team with the caller); one with only a team
 *   column (the teams themselves) through this one (the teams the caller is in).
 * - $workspace: the column that holds the project workspace a row is in (workspaces.id for workspaces), or null when rows
 *   are in none.
 * - $project: the column that holds the project a row is in (projects.id for projects), or null when rows are in none.
 *   PARTICIPANT narrows by the project when there is one, and by the workspace otherwise: a member of a workspace does
 *   not reach its projects that way (only an OWNER of the workspace does, through the projects they reach). A table with
 *   neither reaches nothing with that scope.
 * - $creator and $assignee: the columns of a table whose rows belong to people (a task: the user who made it, the tenant
 *   membership it is given to). With either, OWN means "made by me or given to me", and only within the projects the
 *   caller reaches (OWN is never more than PARTICIPANT); without them OWN looks at the employee and the department.
 *
 * Columns are written as "table.column" or "column".
 */
final readonly class ScopeColumns
{
    public function __construct(public ?string $employee, public ?string $department, public ?string $team = null, public ?string $workspace = null, public ?string $project = null, public ?string $creator = null, public ?string $assignee = null)
    {
        if ($employee === null && $department === null && $team === null && $workspace === null && $project === null && $creator === null && $assignee === null) {
            throw new InvalidArgumentException('A table that has no employee, department, team, workspace or project column cannot be narrowed by a data scope.');
        }
    }

    public static function employees(): self
    {
        return new self('employees.id', 'employees.department_id');
    }

    public static function departments(): self
    {
        return new self(null, 'departments.id');
    }

    public static function teams(): self
    {
        return new self(null, 'teams.department_id', 'teams.id');
    }

    public static function workspaces(): self
    {
        return new self(null, null, null, 'workspaces.id');
    }

    public static function projects(): self
    {
        return new self(null, null, null, 'projects.workspace_id', 'projects.id');
    }

    public static function tasks(): self
    {
        return new self(null, null, null, null, 'tasks.project_id', 'tasks.created_by', 'tasks.assignee_tenant_user_id');
    }

    /** Whether rows belong to people (OWN by creator or assignee) rather than to an employee. */
    public function ownedByPeople(): bool
    {
        return $this->creator !== null || $this->assignee !== null;
    }
}
