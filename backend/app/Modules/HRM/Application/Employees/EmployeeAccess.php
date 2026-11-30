<?php

namespace App\Modules\HRM\Application\Employees;

use App\Modules\HRM\Infrastructure\Persistence\Models\Employee;
use App\Shared\Contracts\DataScopeFilter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * What the employee.* scope of the caller allows on the employees a request names. The route has already checked that
 * the caller holds the permission; here it is only a question of which employees. Refusals are the same 403 the
 * permission middleware gives. (404 for an employee that is not there is the route binding's business, so this runs on
 * an employee already loaded.)
 */
final class EmployeeAccess
{
    public function __construct(private readonly DataScopeFilter $scope) {}

    /**
     * May the caller use the permission on this employee, as they are?
     */
    public function assertInScope(Request $request, string $permission, Employee $employee): void
    {
        $this->require($this->scope->covers($request, $permission, $employee));
    }

    /**
     * May the caller use the permission on this employee as they would be in $departmentId (null: in none)? A narrow
     * scope reaches only the departments it reaches, and nobody who is in none; whether the department exists is not
     * told to someone who may not reach it, so an unknown department is a 403 for them (and a 422 for the whole
     * workspace, from ManageEmployees).
     */
    public function assertMayPlace(Request $request, string $permission, Employee $employee, ?string $departmentId): void
    {
        $placed = clone $employee;
        $placed->department_id = $departmentId;

        $this->assertInScope($request, $permission, $placed);
    }

    private function require(bool $allowed): void
    {
        if (! $allowed) {
            throw new AuthorizationException;
        }
    }
}
