<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Why a member is suspended (P2-07).
     *
     * A member is suspended when their employee record is terminated, and comes back when the employee does. Which
     * suspensions come back has to be told from those somebody else made (an administrator suspending a member by
     * hand, when that exists), or reinstating an employee would undo a suspension nobody asked to undo. NULL means
     * "not decided by the offboarding", which is every suspension that exists today.
     * Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE tenant_users ADD COLUMN suspension_reason VARCHAR(30)');
        DB::statement("ALTER TABLE tenant_users ADD CONSTRAINT chk_tenant_users_suspension_reason CHECK (suspension_reason IS NULL OR (status = 'SUSPENDED' AND suspension_reason IN ('EMPLOYEE_TERMINATED')))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE tenant_users DROP CONSTRAINT IF EXISTS chk_tenant_users_suspension_reason');
        DB::statement('ALTER TABLE tenant_users DROP COLUMN IF EXISTS suspension_reason');
    }
};
