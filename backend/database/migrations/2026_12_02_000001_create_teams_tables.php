<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Teams of a workspace (P2-04): a team belongs to exactly one department, and an employee can be in many teams, also
     * of another department. Both tables hang off composite keys so a team, a department or an employee of another
     * tenant is refused by the database. Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('teams', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('department_id');
            $table->string('name');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_teams_tenant_id_id');
            $table->index(['tenant_id', 'department_id'], 'idx_teams_tenant_department');
            $table->foreign(['tenant_id', 'department_id'])->references(['tenant_id', 'id'])->on('departments');
        });

        // A name is free again once its team is soft-deleted. Compared without regard to case, like a person would.
        DB::statement('CREATE UNIQUE INDEX uq_teams_name ON teams (tenant_id, department_id, lower(name)) WHERE deleted_at IS NULL');

        Schema::create('team_members', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('team_id');
            $table->uuid('employee_id');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->primary(['tenant_id', 'team_id', 'employee_id']);
            // "Which teams is this employee in" is asked on every request that narrows by TEAM.
            $table->index(['tenant_id', 'employee_id'], 'idx_team_members_tenant_employee');
            $table->foreign(['tenant_id', 'team_id'])->references(['tenant_id', 'id'])->on('teams')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'employee_id'])->references(['tenant_id', 'id'])->on('employees')->cascadeOnDelete();
        });

        foreach (['teams', 'team_members'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation_{$table} ON {$table} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('team_members');
        Schema::dropIfExists('teams');
    }
};
