<?php

namespace App\Shared\Contracts;

/**
 * An employee as the link to a member sees it: enough to decide whether it may be linked and whether the person who
 * links it may reach it, without the Tenant module touching the employees table. A data scope is checked against it as
 * against the employee itself.
 */
final readonly class EmployeeLinkTarget implements ScopedRecord
{
    public function __construct(
        public string $id,
        public ?string $departmentId,
        public string $status,
        public ?string $userId,
    ) {}

    public function isTerminated(): bool
    {
        return $this->status === 'TERMINATED';
    }

    public function scopeEmployeeId(): string
    {
        return $this->id;
    }

    public function scopeDepartmentId(): ?string
    {
        return $this->departmentId;
    }

    public function scopeTeamId(): ?string
    {
        return null;
    }

    public function scopeWorkspaceId(): ?string
    {
        return null;
    }

    public function scopeProjectId(): ?string
    {
        return null;
    }

    public function scopeOwners(): ?array
    {
        return null;
    }
}
