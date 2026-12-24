<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The sprints of a project (P3-05), the sprint of a task, and what happened to the tasks of a running sprint.
     *
     * - A sprint goes PLANNED, ACTIVE, COMPLETED; started_at and completed_at follow the status. A project has one ACTIVE
     *   sprint at most, and the days (both ends included) of its sprints not completed never overlap: a sprint completed
     *   early leaves its last days to the next one. That a sprint is at most 90 days long is the API's rule.
     * - tasks.sprint_id is null in the backlog. The foreign key names the project, so a task is only in a sprint of its own
     *   project; when the sprint goes, only that column is cleared, on the deleted tasks too.
     * - sprint_task_events is what the burndown adds up: total_delta is the change in the tasks of the sprint,
     *   remaining_delta the change in those still to do. The application only adds rows. A sprint or a task with events is
     *   not deleted on its own; both go with their project.
     *
     * btree_gist is a trusted extension, as pg_trgm is: the database owner can create it, and down() leaves it. Mirrors
     * docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        Schema::create('sprints', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('project_id');
            $table->string('name', 100);
            $table->text('goal')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('PLANNED');
            $table->timestampTz('started_at', 6)->nullable();
            $table->timestampTz('completed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['tenant_id', 'id'], 'uq_sprints_tenant_id_id');
            $table->unique(['tenant_id', 'project_id', 'id'], 'uq_sprints_tenant_project_id');
            $table->foreign(['tenant_id', 'project_id'], 'fk_sprints_project')->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE sprints ADD CONSTRAINT chk_sprints_status CHECK (status IN ('PLANNED', 'ACTIVE', 'COMPLETED'))");
        DB::statement('ALTER TABLE sprints ADD CONSTRAINT chk_sprints_dates CHECK (end_date >= start_date)');
        DB::statement("ALTER TABLE sprints ADD CONSTRAINT chk_sprints_started_at CHECK ((status = 'PLANNED') = (started_at IS NULL))");
        DB::statement("ALTER TABLE sprints ADD CONSTRAINT chk_sprints_completed_at CHECK ((status = 'COMPLETED') = (completed_at IS NOT NULL))");
        DB::statement("ALTER TABLE sprints ADD CONSTRAINT ex_sprints_dates EXCLUDE USING gist (tenant_id WITH =, project_id WITH =, daterange(start_date, end_date, '[]') WITH &&) WHERE (status <> 'COMPLETED')");
        DB::statement("CREATE UNIQUE INDEX uq_sprints_active ON sprints (tenant_id, project_id) WHERE status = 'ACTIVE'");

        DB::statement('ALTER TABLE tasks ADD COLUMN sprint_id UUID');
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT fk_tasks_sprint FOREIGN KEY (tenant_id, project_id, sprint_id) REFERENCES sprints (tenant_id, project_id, id) ON DELETE SET NULL (sprint_id)');
        DB::statement('CREATE INDEX idx_tasks_sprint ON tasks (tenant_id, project_id, sprint_id)');

        Schema::create('sprint_task_events', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('project_id');
            $table->uuid('sprint_id');
            $table->uuid('task_id');
            $table->smallInteger('total_delta');
            $table->smallInteger('remaining_delta');
            $table->timestampTz('occurred_at', 6)->useCurrent();

            $table->index(['tenant_id', 'project_id', 'sprint_id', 'occurred_at'], 'idx_sprint_task_events_sprint');
            $table->index(['tenant_id', 'project_id', 'task_id'], 'idx_sprint_task_events_task');
            $table->foreign(['tenant_id', 'project_id'], 'fk_sprint_task_events_project')->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'sprint_id'], 'fk_sprint_task_events_sprint')->references(['tenant_id', 'project_id', 'id'])->on('sprints');
            $table->foreign(['tenant_id', 'project_id', 'task_id'], 'fk_sprint_task_events_task')->references(['tenant_id', 'project_id', 'id'])->on('tasks');
        });

        // In or out, to do or not; or staying in and done, or to do again. Nothing else, and never no change at all.
        DB::statement('ALTER TABLE sprint_task_events ADD CONSTRAINT chk_sprint_task_events_deltas CHECK ((total_delta, remaining_delta) IN ((1, 1), (1, 0), (-1, -1), (-1, 0), (0, 1), (0, -1)))');

        foreach (['sprints', 'sprint_task_events'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation_{$table} ON {$table} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
        }

        // Rows go only with their project or tenant: a cascade runs as the owner of the table.
        DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON sprint_task_events FROM nexus_app, nexus_rls_bypass');
    }

    public function down(): void
    {
        Schema::dropIfExists('sprint_task_events');
        DB::statement('ALTER TABLE tasks DROP CONSTRAINT IF EXISTS fk_tasks_sprint');
        DB::statement('DROP INDEX IF EXISTS idx_tasks_sprint');
        DB::statement('ALTER TABLE tasks DROP COLUMN IF EXISTS sprint_id');
        Schema::dropIfExists('sprints');
    }
};
