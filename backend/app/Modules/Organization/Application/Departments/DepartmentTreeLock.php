<?php

namespace App\Modules\Organization\Application\Departments;

use Illuminate\Support\Facades\DB;

/**
 * The advisory lock of the department structure of the current workspace: one change at a time (create under a parent,
 * move, delete), and the gift of a department to an employee waits in the same line. Held until the transaction ends.
 */
final class DepartmentTreeLock
{
    public static function acquire(): void
    {
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['departments:'.app('current_tenant_id')]);
    }
}
