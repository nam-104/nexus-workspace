<?php

namespace App\Modules\Organization\Application\Departments;

use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Changing the department tree of the current workspace. Runs inside the tenant context; the route checks the
 * department.* permission, DepartmentAccess the scope. Every change of the structure takes the workspace's advisory
 * lock before it reads anything, so two requests cannot each see a tree that is fine and together make a cycle.
 */
final class ManageDepartments
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * A new department, a root when $parentId is null.
     */
    public function create(string $name, string $code, ?string $parentId): Department
    {
        return DB::transaction(function () use ($name, $code, $parentId): Department {
            $this->lockTree();

            if ($parentId !== null && Department::query()->whereKey($parentId)->doesntExist()) {
                throw self::parentNotFound();
            }
            if (Department::query()->where('code', $code)->exists()) {
                throw self::codeTaken($code);
            }

            try {
                $department = Department::query()->create(['name' => $name, 'code' => $code, 'parent_id' => $parentId]);
            } catch (QueryException $e) {
                // The unique index on live codes, should a writer outside this use case have raced us.
                throw $e->getCode() === '23505' ? self::codeTaken($code) : $e;
            }

            $this->audit->record('department.created', 'department', $department->id, newValues: ['name' => $name, 'code' => $code, 'parent_id' => $parentId]);

            return $department;
        });
    }

    /** One structural change at a time per workspace. */
    private function lockTree(): void
    {
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['departments:'.app('current_tenant_id')]);
    }

    private static function parentNotFound(): BusinessException
    {
        return new BusinessException('department_parent_not_found', 'The parent department does not exist.', 422);
    }

    private static function codeTaken(string $code): BusinessException
    {
        return new BusinessException('department_code_taken', "Another department already uses the code [{$code}].", 409);
    }
}
