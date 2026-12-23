<?php

namespace App\Shared\Contracts;

/**
 * A record a data scope can be checked against, one at a time (the other way to ask the question DataScopeFilter::apply
 * answers for a whole query). The two answers match the ScopeColumns of the record's table.
 */
interface ScopedRecord
{
    /** The employee the record belongs to, or null when records of this kind do not belong to an employee. */
    public function scopeEmployeeId(): ?string;

    /** The department of the record (the id itself for a department), or null when it has none. */
    public function scopeDepartmentId(): ?string;

    /** The team the record is (the id itself for a team), or null when records of this kind are not teams. */
    public function scopeTeamId(): ?string;

    /** The workspace the record is in (the id itself for a workspace), or null when records of this kind are in none. */
    public function scopeWorkspaceId(): ?string;

    /**
     * The project the record is in (the id itself for a project), or null when records of this kind are in none. When it
     * is not null, PARTICIPANT looks at the project only, never at the workspace.
     */
    public function scopeProjectId(): ?string;

    /**
     * Who owns the record as a person, for OWN on records that belong to people rather than to an employee (a task: the
     * user who made it, and the tenant membership it is given to, each null when there is none). Null when records of
     * this kind have no such owners; OWN then looks at the employee and the department.
     *
     * @return array{user: string|null, membership: string|null}|null
     */
    public function scopeOwners(): ?array;
}
