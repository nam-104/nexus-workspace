<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tasks (P3-03), each in one project, and the labels of a project.
     *
     * - A task is numbered in its project (projects.next_task_number, taken under the project's row lock, never given
     *   again); code is "<project code>-<number>", kept for search. Only the number is unique (per project): a project
     *   code is freed when its project is soft-deleted, so a later project may give out the same codes.
     * - A subtask is in the same project as its parent: the foreign key names the project, so the database holds to it.
     *   That a subtask has no subtask of its own is the API's rule.
     * - The assignee is a tenant membership; when that row goes, only the assignee column is cleared (SET NULL on one
     *   column, PostgreSQL 15+), not the tenant. That the assignee is an active MANAGER or MEMBER of the project is the
     *   API's rule.
     * - task_labels carries the project, so a task only gets labels of its own project.
     *
     * Tasks are soft-deleted; labels and the rows of task_labels are hard-deleted. Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE projects ADD COLUMN next_task_number INTEGER NOT NULL DEFAULT 1');
        DB::statement('ALTER TABLE projects ADD CONSTRAINT chk_projects_next_task_number CHECK (next_task_number > 0)');

        Schema::create('tasks', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('project_id');
            $table->uuid('parent_task_id')->nullable();
            $table->integer('number');
            $table->string('code', 70);
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status', 20)->default('TODO');
            $table->string('priority', 20)->default('MEDIUM');
            $table->date('due_date')->nullable();
            $table->uuid('assignee_tenant_user_id')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_tasks_tenant_id_id');
            $table->unique(['tenant_id', 'project_id', 'id'], 'uq_tasks_tenant_project_id');
            $table->unique(['tenant_id', 'project_id', 'number'], 'uq_tasks_number');
            $table->index(['tenant_id', 'project_id', 'status'], 'idx_tasks_tenant_project_status');
            $table->index(['tenant_id', 'project_id', 'parent_task_id'], 'idx_tasks_parent');
            $table->index(['tenant_id', 'assignee_tenant_user_id'], 'idx_tasks_tenant_assignee');
            $table->index('created_by', 'idx_tasks_created_by');
            $table->foreign(['tenant_id', 'project_id'], 'fk_tasks_project')->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'parent_task_id'], 'fk_tasks_parent')->references(['tenant_id', 'project_id', 'id'])->on('tasks');
        });

        DB::statement('ALTER TABLE tasks ADD CONSTRAINT fk_tasks_assignee FOREIGN KEY (tenant_id, assignee_tenant_user_id) REFERENCES tenant_users (tenant_id, id) ON DELETE SET NULL (assignee_tenant_user_id)');
        DB::statement("ALTER TABLE tasks ADD CONSTRAINT chk_tasks_status CHECK (status IN ('TODO', 'IN_PROGRESS', 'IN_REVIEW', 'DONE', 'CANCELLED'))");
        DB::statement("ALTER TABLE tasks ADD CONSTRAINT chk_tasks_priority CHECK (priority IN ('LOW', 'MEDIUM', 'HIGH', 'URGENT'))");
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT chk_tasks_number CHECK (number > 0)');
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT chk_tasks_not_own_parent CHECK (parent_task_id IS NULL OR parent_task_id <> id)');
        // Search by title and code (filter[q], ILIKE), P3-03 point 10.
        DB::statement('CREATE INDEX idx_tasks_title_trgm ON tasks USING gin (title gin_trgm_ops)');
        DB::statement('CREATE INDEX idx_tasks_code_trgm ON tasks USING gin (code gin_trgm_ops)');

        Schema::create('project_labels', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('tenant_id');
            $table->uuid('project_id');
            $table->string('name', 50);
            $table->string('color', 7);
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['tenant_id', 'id'], 'uq_project_labels_tenant_id_id');
            $table->unique(['tenant_id', 'project_id', 'id'], 'uq_project_labels_tenant_project_id');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id'], 'fk_project_labels_project')->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
        });

        DB::statement('CREATE UNIQUE INDEX uq_project_labels_name ON project_labels (tenant_id, project_id, lower(name))');
        DB::statement("ALTER TABLE project_labels ADD CONSTRAINT chk_project_labels_color CHECK (color ~ '^#[0-9A-F]{6}$')");

        Schema::create('task_labels', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('project_id');
            $table->uuid('task_id');
            $table->uuid('label_id');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->primary(['tenant_id', 'task_id', 'label_id']);
            // "Which tasks carry this label" (filter by label).
            $table->index(['tenant_id', 'project_id', 'label_id'], 'idx_task_labels_label');
            $table->index(['tenant_id', 'project_id', 'task_id'], 'idx_task_labels_task');
            $table->foreign(['tenant_id', 'project_id', 'task_id'], 'fk_task_labels_task')->references(['tenant_id', 'project_id', 'id'])->on('tasks')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'label_id'], 'fk_task_labels_label')->references(['tenant_id', 'project_id', 'id'])->on('project_labels')->cascadeOnDelete();
        });

        foreach (['tasks', 'project_labels', 'task_labels'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation_{$table} ON {$table} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('task_labels');
        Schema::dropIfExists('project_labels');
        Schema::dropIfExists('tasks');
        DB::statement('ALTER TABLE projects DROP CONSTRAINT IF EXISTS chk_projects_next_task_number');
        DB::statement('ALTER TABLE projects DROP COLUMN IF EXISTS next_task_number');
    }
};
