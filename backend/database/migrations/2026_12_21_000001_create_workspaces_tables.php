<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Project workspaces (P3-01): a group of projects inside one tenant, with its own members. Not the tenant itself, which
     * the rest of the code calls a workspace too. The members are what the PARTICIPANT data scope reads.
     *
     * workspace_members hangs off (tenant_id, tenant_user_id), not (tenant_id, user_id): uq_tenant_user is a partial index
     * (live rows only), which a foreign key cannot reference, and a user who left and came back has two tenant_users rows.
     * A member whose tenant_users row is suspended or soft-deleted keeps the row here, and the membership contract skips it.
     * Rows are hard-deleted, like team_members, so adding a person back is a plain insert. Mirrors
     * docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('workspaces', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_workspaces_tenant_id_id');
            $table->index('created_by', 'idx_workspaces_created_by');
        });

        // A code is free again once its workspace is soft-deleted. Compared without regard to case.
        DB::statement('CREATE UNIQUE INDEX uq_workspaces_code ON workspaces (tenant_id, lower(code)) WHERE deleted_at IS NULL');

        Schema::create('workspace_members', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('workspace_id');
            $table->uuid('tenant_user_id');
            $table->string('role', 20);
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->primary(['tenant_id', 'workspace_id', 'tenant_user_id']);
            // "Which workspaces is this member in" is asked on every request that narrows by PARTICIPANT.
            $table->index(['tenant_id', 'tenant_user_id'], 'idx_workspace_members_tenant_member');
            $table->foreign(['tenant_id', 'workspace_id'])->references(['tenant_id', 'id'])->on('workspaces')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'tenant_user_id'])->references(['tenant_id', 'id'])->on('tenant_users')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE workspace_members ADD CONSTRAINT chk_workspace_members_role CHECK (role IN ('OWNER', 'MEMBER', 'VIEWER'))");

        foreach (['workspaces', 'workspace_members'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation_{$table} ON {$table} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_members');
        Schema::dropIfExists('workspaces');
    }
};
