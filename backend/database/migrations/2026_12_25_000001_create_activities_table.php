<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Activities (P3-07): what people did in a project, for the people of that project. audit_logs stays the record for
     * administrators, with addresses and browsers.
     *
     * - task_id is null for what concerns the project itself. subject_type and subject_id say what was acted on, without a
     *   foreign key: labels, columns and sprints are really deleted and what was done to them stays.
     * - actor_id has no foreign key either, as in audit_logs: a row never changes, also when the account goes. Null: not a
     *   person (an integration).
     * - An action on many tasks at once (a sprint completed, a member gone) is one row for the project, and one for each
     *   task whose batch_id names that row, which is of the same project. The timeline of the project leaves the latter out.
     * - occurred_at is the time of writing, not of the start of the transaction: a request that waited for a lock comes
     *   after the one it waited for.
     * - The application only adds rows. They go with their task, project or tenant when that is really deleted.
     *
     * Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('activities', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('project_id');
            $table->uuid('task_id')->nullable();
            $table->uuid('batch_id')->nullable();
            $table->uuid('actor_id')->nullable();
            $table->string('action', 100);
            $table->string('subject_type', 30);
            $table->uuid('subject_id');
            $table->jsonb('old_values')->nullable();
            $table->jsonb('new_values')->nullable();
            $table->timestampTz('occurred_at', 6)->default(DB::raw('clock_timestamp()'));

            $table->unique(['tenant_id', 'id'], 'uq_activities_tenant_id_id');
            $table->unique(['tenant_id', 'project_id', 'id'], 'uq_activities_tenant_project_id');
            // The timeline of a task; it leads with the project, so it also serves the foreign key to it.
            $table->index(['tenant_id', 'project_id', 'task_id', 'occurred_at', 'id'], 'idx_activities_task');
            $table->index(['tenant_id', 'project_id', 'batch_id'], 'idx_activities_batch');
            $table->foreign(['tenant_id', 'project_id'], 'fk_activities_project')->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'task_id'], 'fk_activities_task')->references(['tenant_id', 'project_id', 'id'])->on('tasks')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'batch_id'], 'fk_activities_batch')->references(['tenant_id', 'project_id', 'id'])->on('activities');
        });

        // The timeline of a project.
        DB::statement('CREATE INDEX idx_activities_project ON activities (tenant_id, project_id, occurred_at, id) WHERE batch_id IS NULL');
        DB::statement("ALTER TABLE activities ADD CONSTRAINT chk_activities_subject_type CHECK (subject_type IN ('project', 'project_column', 'project_label', 'sprint', 'task', 'comment'))");
        DB::statement('ALTER TABLE activities ADD CONSTRAINT chk_activities_batch CHECK (batch_id IS NULL OR (task_id IS NOT NULL AND batch_id <> id))');

        DB::statement('ALTER TABLE activities ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE activities FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY tenant_isolation_activities ON activities USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
        DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON activities FROM nexus_app, nexus_rls_bypass');
    }

    public function down(): void
    {
        Schema::dropIfExists('activities');
    }
};
