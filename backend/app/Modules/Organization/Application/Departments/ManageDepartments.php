<?php

namespace App\Modules\Organization\Application\Departments;

use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Modules\Organization\Infrastructure\Persistence\Models\Team;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\DepartmentOccupancy;
use App\Shared\Contracts\DepartmentTree;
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
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DepartmentTree $tree,
        private readonly DepartmentOccupancy $occupancy,
    ) {}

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

    /**
     * New name and/or code (null leaves the field as it is). Not a structural change, so it does not take the tree lock.
     */
    public function rename(Department $department, ?string $name, ?string $code): Department
    {
        return DB::transaction(function () use ($department, $name, $code): Department {
            $old = [];
            $new = [];
            foreach (['name' => $name, 'code' => $code] as $field => $value) {
                if ($value !== null && $value !== $department->{$field}) {
                    $old[$field] = $department->{$field};
                    $new[$field] = $value;
                }
            }
            if ($new === []) {
                return $department;
            }

            if (isset($new['code']) && Department::query()->where('code', $new['code'])->whereKeyNot($department->id)->exists()) {
                throw self::codeTaken($new['code']);
            }

            try {
                $department->update($new);
            } catch (QueryException $e) {
                throw $e->getCode() === '23505' && isset($new['code']) ? self::codeTaken($new['code']) : $e;
            }

            $this->audit->record('department.updated', 'department', $department->id, $old, $new);

            return $department;
        });
    }

    /**
     * Puts the department, with everything below it, under another parent (null: a root). A parent that is the
     * department itself or lies below it would close a cycle. Nothing is written when the parent does not change.
     */
    public function move(Department $department, ?string $parentId): Department
    {
        return DB::transaction(function () use ($department, $parentId): Department {
            $this->lockTree();

            // Read again under the lock: it may have been moved or deleted while this request waited for it.
            $department = Department::query()->findOrFail($department->id);
            if ($department->parent_id === $parentId) {
                return $department;
            }

            if ($parentId !== null) {
                if (Department::query()->whereKey($parentId)->doesntExist()) {
                    throw self::parentNotFound();
                }
                if (in_array($parentId, $this->tree->subtreeIds($department->id), true)) {
                    throw new BusinessException('department_cycle', 'A department cannot be moved under itself or one of its own sub-departments.', 422);
                }
            }

            $old = $department->parent_id;
            $department->update(['parent_id' => $parentId]);
            $this->audit->record('department.moved', 'department', $department->id, ['parent_id' => $old], ['parent_id' => $parentId]);

            return $department;
        });
    }

    /**
     * Soft-deletes an empty department: nothing below it, no team and nobody working in it. Its code is free again afterwards.
     */
    public function delete(Department $department): void
    {
        DB::transaction(function () use ($department): void {
            $this->lockTree();

            // Read again under the lock: a child may have been added or moved here while this request waited.
            $department = Department::query()->findOrFail($department->id);

            if ($department->children()->exists()) {
                throw new BusinessException('department_has_children', 'This department still has sub-departments. Move or delete them first.', 409);
            }
            if (Team::query()->where('department_id', $department->id)->exists()) {
                throw new BusinessException('department_has_teams', 'This department still has teams. Delete them first.', 409);
            }
            if ($this->occupancy->hasEmployees($department->id)) {
                throw new BusinessException('department_has_employees', 'People still work in this department. Move them to another department first.', 409);
            }

            $department->delete();
            $this->audit->record('department.deleted', 'department', $department->id, ['name' => $department->name, 'code' => $department->code, 'parent_id' => $department->parent_id]);
        });
    }

    /** One structural change at a time per workspace. */
    private function lockTree(): void
    {
        DepartmentTreeLock::acquire();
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
