<?php

namespace App\Modules\HRM\Application\Employees;

use App\Modules\HRM\Domain\NationalIdNormalizer;
use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\DepartmentRegistry;
use App\Shared\Contracts\EmployeeMembership;
use App\Shared\Contracts\MemberOffboarding;
use App\Shared\Contracts\PositionRegistry;
use App\Shared\Exceptions\BusinessException;
use App\Shared\Support\Normalizers\EmailNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Creating, changing, moving between statuses and deleting the employees of the current workspace. Runs inside the
 * tenant context; the route checks the employee.* permissions, EmployeeFieldGuard the confidential fields and
 * EmployeeAccess the scope. A key that is not in the data is left as it is; a key with null clears the field.
 *
 * The audit entries carry the plain fields as they are and the confidential ones only by name, as "[redacted]": a
 * salary or an id number that is easy to guess must not be found in the log (docs/security/security-policy.md, mục 7).
 */
final class ManageEmployees
{
    private const PLAIN = ['employee_code', 'full_name', 'email', 'phone', 'joined_date', 'department_id', 'position_id'];

    private const STATUSES = ['ACTIVE', 'LEAVE', 'TERMINATED'];

    /** How many times a status change starts again when the member linked to the employee changed under it. */
    private const LINK_ATTEMPTS = 3;

    private const REDACTED = '[redacted]';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DepartmentRegistry $departments,
        private readonly PositionRegistry $positions,
        private readonly EmployeeMembership $memberships,
        private readonly MemberOffboarding $offboarding,
    ) {}

    /**
     * @param  array<string, mixed>  $data  employee_code, full_name and email are required; the rest is optional
     */
    public function create(array $data): Employee
    {
        $data = self::normalized($data);

        return DB::transaction(function () use ($data): Employee {
            $this->assertAssignable($data['department_id'] ?? null, $data['position_id'] ?? null);
            $this->assertFree($data['employee_code'], $data['email'], null);

            try {
                $employee = Employee::query()->create(self::attributes($data))->refresh();
            } catch (QueryException $e) {
                throw self::conflict($e) ?? $e;
            }

            $this->audit->record('employee.created', 'employee', $employee->id, newValues: self::shown($data));

            return $employee;
        });
    }

    /**
     * @param  array<string, mixed>  $data  only the fields to change
     */
    public function update(Employee $employee, array $data): Employee
    {
        $data = self::normalized($data);

        return DB::transaction(function () use ($employee, $data): Employee {
            $changes = [];
            $old = [];
            foreach (self::attributes($data) as $field => $given) {
                $current = self::current($employee, $field);
                if (self::canonical($current) !== self::canonical($given)) {
                    $changes[$field] = $given;
                    $old[$field] = $current;
                }
            }
            if ($changes === []) {
                return $employee;
            }

            $this->assertAssignable(
                array_key_exists('department_id', $changes) ? $changes['department_id'] : null,
                array_key_exists('position_id', $changes) ? $changes['position_id'] : null,
            );
            $this->assertFree($changes['employee_code'] ?? null, $changes['email'] ?? null, $employee->id);

            try {
                $employee->update($changes);
            } catch (QueryException $e) {
                throw self::conflict($e) ?? $e;
            }

            $this->audit->record('employee.updated', 'employee', $employee->id, self::shown($old, $changes), self::shown($changes));

            return $employee;
        });
    }

    /**
     * Nothing happens, and nothing is audited, when the employee already has the status.
     *
     * Leaving (TERMINATED) takes the linked member out of the workspace in the same transaction: they are suspended and the
     * integration tokens they made are revoked (MemberOffboarding). Coming back (from TERMINATED to ACTIVE or LEAVE) lets the
     * member in again if the employee leaving was why they were out. A change between ACTIVE and LEAVE does not touch the
     * member. If the member cannot be taken out (the owner of the workspace, 409), nothing changes, not even the status.
     *
     * The member row is locked before the employee row, as everywhere (EmployeeAccountLink). The member is found first, so
     * the link is read again once the employee row is locked; if somebody linked or unlinked in between, the change starts
     * again from the top (the transaction rolled back, nothing held).
     *
     * @throws BusinessException invalid_status (422), owner_cannot_be_offboarded (409), employee_status_conflict (409)
     */
    public function changeStatus(Employee $employee, string $status, ?string $reason): Employee
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new BusinessException('invalid_status', 'The status must be ACTIVE, LEAVE or TERMINATED.', 422);
        }

        for ($attempt = 1; $attempt <= self::LINK_ATTEMPTS; $attempt++) {
            try {
                return DB::transaction(fn (): Employee => $this->applyStatus($employee, $status, $reason));
            } catch (LinkChangedWhileLocking) {
                // The transaction is gone, with its locks: look at the link again.
            }
        }

        throw new BusinessException('employee_status_conflict', 'The employee was being linked or unlinked at the same time. Try again.', 409);
    }

    /** @throws LinkChangedWhileLocking */
    private function applyStatus(Employee $employee, string $status, ?string $reason): Employee
    {
        $memberId = $this->offboarding->lockMemberOf($employee->id);
        $current = Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
        if ($this->offboarding->linkedMemberId($employee->id) !== $memberId) {
            throw new LinkChangedWhileLocking;
        }

        if ($current->status === $status) {
            return $current;
        }

        $before = $current->status;
        // status is not mass assignable on purpose: it changes here, through this use case, and nowhere else.
        $current->forceFill(['status' => $status])->save();

        $this->audit->record('employee.status_changed', 'employee', $current->id, ['status' => $before], array_filter(['status' => $status, 'reason' => $reason], fn (?string $v): bool => $v !== null));

        if ($status === 'TERMINATED') {
            $this->offboarding->suspend($current->id);
        } elseif ($before === 'TERMINATED') {
            $this->offboarding->reinstate($current->id);
        }

        return $current;
    }

    /**
     * Soft-deletes an employee no member of the workspace points at; the code, the email and the national id are free
     * again afterwards.
     */
    public function delete(Employee $employee): void
    {
        DB::transaction(function () use ($employee): void {
            // The employee row is held while the members are read, so a link made at the same moment (it locks the
            // member and then this row) waits for the delete and is refused, or is seen here and refuses the delete.
            Employee::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();

            if ($this->memberships->isLinked($employee->id)) {
                throw new BusinessException('employee_linked_to_member', 'A member of this workspace is linked to this employee. Unlink them first.', 409);
            }

            $employee->delete();
            $this->audit->record('employee.deleted', 'employee', $employee->id, ['employee_code' => $employee->employee_code, 'full_name' => $employee->full_name, 'email' => $employee->email]);
        });
    }

    /**
     * Department and position are given only while they are live; the check takes the locks that keep a delete from
     * running at the same time (DepartmentRegistry, PositionRegistry).
     */
    private function assertAssignable(mixed $departmentId, mixed $positionId): void
    {
        if (is_string($departmentId) && ! $this->departments->isLiveUnderLock($departmentId)) {
            throw new BusinessException('department_not_found', 'The department does not exist.', 422);
        }
        if (is_string($positionId) && ! $this->positions->isLiveUnderLock($positionId)) {
            throw new BusinessException('position_not_found', 'The position does not exist.', 422);
        }
    }

    private function assertFree(?string $code, ?string $email, ?string $exceptId): void
    {
        if ($code !== null && Employee::query()->where('employee_code', $code)->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists()) {
            throw self::codeTaken();
        }
        if ($email !== null && Employee::query()->whereRaw('lower(email) = ?', [$email])->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists()) {
            throw self::emailTaken();
        }
    }

    /**
     * The email in its normal form; the national id in its normal form too, or refused when it is not an id.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function normalized(array $data): array
    {
        if (is_string($data['email'] ?? null)) {
            $data['email'] = EmailNormalizer::normalize($data['email']);
        }
        if (is_string($data['national_id'] ?? null)) {
            $data['national_id'] = NationalIdNormalizer::normalize($data['national_id'])
                ?? throw new BusinessException('validation_failed', 'The national id must have 9 or 12 digits.', 422);
        }

        return $data;
    }

    /**
     * The fields of the data that an employee has, in the order of the data.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function attributes(array $data): array
    {
        return array_intersect_key($data, array_flip([...self::PLAIN, ...array_keys(Employee::CONFIDENTIAL)]));
    }

    private static function current(Employee $employee, string $field): mixed
    {
        return $field === 'joined_date' ? $employee->joined_date?->toDateString() : $employee->{$field};
    }

    /** Arrays compare by content whatever the order of their keys. */
    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            ksort($value);

            return array_map(self::canonical(...), $value);
        }

        return $value;
    }

    /**
     * What an audit entry may carry: plain fields as they are, confidential ones as a redaction (also when cleared).
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>|null  $onlyKeysOf  keep the fields of these keys (the old values of what changed)
     * @return array<string, mixed>
     */
    private static function shown(array $values, ?array $onlyKeysOf = null): array
    {
        $shown = [];
        foreach (self::attributes($values) as $field => $value) {
            $shown[$field] = array_key_exists($field, Employee::CONFIDENTIAL) ? self::REDACTED : $value;
        }

        return $onlyKeysOf === null ? $shown : array_intersect_key($shown, $onlyKeysOf);
    }

    private static function conflict(QueryException $e): ?BusinessException
    {
        if ($e->getCode() !== '23505') {
            return null;
        }

        return match (true) {
            str_contains($e->getMessage(), 'uq_employees_code') => self::codeTaken(),
            str_contains($e->getMessage(), 'uq_employees_email') => self::emailTaken(),
            str_contains($e->getMessage(), 'uq_employees_national_id') => new BusinessException('national_id_taken', 'Another employee already has this national id.', 409),
            default => null,
        };
    }

    private static function codeTaken(): BusinessException
    {
        return new BusinessException('employee_code_taken', 'Another employee already uses this employee code.', 409);
    }

    private static function emailTaken(): BusinessException
    {
        return new BusinessException('employee_email_taken', 'Another employee already uses this email.', 409);
    }
}
