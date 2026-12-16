<?php

namespace App\Modules\Organization\Infrastructure\Services;

use App\Modules\Organization\Application\Departments\DepartmentTreeLock;
use App\Modules\Organization\Infrastructure\Persistence\Models\Department;
use App\Shared\Contracts\DepartmentRegistry;

class EloquentDepartmentRegistry implements DepartmentRegistry
{
    /** How many codes or ids one query takes: far below the limit of bound parameters. */
    private const CHUNK = 1000;

    public function isLiveUnderLock(string $departmentId): bool
    {
        DepartmentTreeLock::acquire();

        // SoftDeletes leaves out the removed ones; TenantScope and RLS narrow to the workspace.
        return Department::query()->whereKey($departmentId)->exists();
    }

    public function idsByCodes(array $codes): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($codes)), self::CHUNK) as $chunk) {
            foreach (Department::query()->whereIn('code', $chunk)->pluck('id', 'code') as $code => $id) {
                $found[(string) $code] = (string) $id;
            }
        }

        return $found;
    }

    public function codesByIds(array $ids): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            foreach (Department::query()->whereIn('id', $chunk)->pluck('code', 'id') as $id => $code) {
                $found[(string) $id] = (string) $code;
            }
        }

        return $found;
    }

    public function liveIdsUnderLock(array $ids): array
    {
        DepartmentTreeLock::acquire();

        $live = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            foreach (Department::query()->whereIn('id', $chunk)->pluck('id') as $id) {
                $live[] = (string) $id;
            }
        }

        return $live;
    }
}
