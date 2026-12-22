<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Projects (P3-02): each in one project workspace, with its own members. The code is unique in the tenant (not only in
     * the workspace) among live projects, compared without regard to case; it becomes the prefix of task keys (P3-03).
     *
     * A project is archived through its status: status_before_archive holds what to go back to, and only an archived project
     * has one. A workspace that still holds a project cannot be deleted outright (the API refuses a soft delete too, with
     * workspace_has_projects). project_members hangs off tenant_users like workspace_members; that a member of a project is
     * a member of its workspace is the API's rule. Rows of project_members are hard-deleted. Mirrors
     * docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('workspace_id');
            $table->string('code', 50);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('status', 20)->default('PLANNED');
            $table->string('status_before_archive', 20)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_projects_tenant_id_id');
            $table->index(['tenant_id', 'workspace_id'], 'idx_projects_tenant_workspace');
            $table->index('created_by', 'idx_projects_created_by');
            $table->foreign(['tenant_id', 'workspace_id'], 'fk_projects_workspace')->references(['tenant_id', 'id'])->on('workspaces')->restrictOnDelete();
        });

        // A code is free again once its project is soft-deleted. Compared without regard to case.
        DB::statement('CREATE UNIQUE INDEX uq_projects_code ON projects (tenant_id, lower(code)) WHERE deleted_at IS NULL');
        DB::statement("ALTER TABLE projects ADD CONSTRAINT chk_projects_status CHECK (status IN ('PLANNED', 'ACTIVE', 'ON_HOLD', 'COMPLETED', 'ARCHIVED'))");
        // IS NOT NULL is spelled out: NULL IN (...) is NULL, which a CHECK lets through.
        DB::statement("ALTER TABLE projects ADD CONSTRAINT chk_projects_status_before_archive CHECK (
            (status = 'ARCHIVED' AND status_before_archive IS NOT NULL AND status_before_archive IN ('PLANNED', 'ACTIVE', 'ON_HOLD', 'COMPLETED'))
            OR (status <> 'ARCHIVED' AND status_before_archive IS NULL)
        )");

        Schema::create('project_members', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('project_id');
            $table->uuid('tenant_user_id');
            $table->string('role', 20);
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->primary(['tenant_id', 'project_id', 'tenant_user_id']);
            // "Which projects is this member in" is asked on every request that narrows by PARTICIPANT.
            $table->index(['tenant_id', 'tenant_user_id'], 'idx_project_members_tenant_member');
            $table->foreign(['tenant_id', 'project_id'])->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'tenant_user_id'])->references(['tenant_id', 'id'])->on('tenant_users')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE project_members ADD CONSTRAINT chk_project_members_role CHECK (role IN ('MANAGER', 'MEMBER', 'VIEWER'))");

        foreach (['projects', 'project_members'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation_{$table} ON {$table} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_members');
        Schema::dropIfExists('projects');
    }
};
