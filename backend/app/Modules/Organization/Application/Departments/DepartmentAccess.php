<?php

namespace App\Modules\Organization\Application\Departments;

use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * What the department.* scope of the caller allows on the nodes a request names. The route has already checked that the
 * caller holds the permission; here it is only a question of which departments. Refusals are the same 403 the permission
 * middleware gives.
 */
final class DepartmentAccess
{
    public function __construct(private readonly DataScopeFilter $scope) {}

    /**
     * May the caller create under $parentId (a root when null)? A root needs the whole workspace; a parent must exist
     * (422 otherwise) and lie in the caller's scope (403).
     */
    public function forCreate(Request $request, ?string $parentId): void
    {
        if ($parentId === null) {
            $this->require($this->scope->coversTenant($request, 'department.create'));

            return;
        }

        $parent = Department::query()->find($parentId)
            ?? throw new BusinessException('department_parent_not_found', 'The parent department does not exist.', 422);

        $this->require($this->scope->covers($request, 'department.create', $parent));
    }

    /**
     * May the caller change this department with the permission? (404 for a node that is not there is the route's
     * business, so this runs on a node already loaded.)
     */
    public function forNode(Request $request, string $permission, Department $department): void
    {
        $this->require($this->scope->covers($request, $permission, $department));
    }

    private function require(bool $allowed): void
    {
        if (! $allowed) {
            throw new AuthorizationException;
        }
    }
}
