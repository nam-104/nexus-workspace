<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Kanban board of a project (P3-04): its columns, and the place of each task on it.
     *
     * - A column stands for one status; a status may have several columns. The foreign key from tasks names the status, so
     *   the database holds a task to a column of its own project and its own status.
     * - tasks.position orders the live cards of a column, in steps of 1024 so a card fits between two others. Only live
     *   tasks are unique in it: a deleted one keeps its column and holds no place.
     * - tasks.board_version moves on when the card changes its place, and only then.
     * - project_columns.position is unique but deferrable: one UPDATE may give all columns of a project a new order.
     *
     * Every project there is gets the five default columns, archived and deleted ones too, and every task goes to the
     * column of its status in the order of its number. Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('project_columns', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('project_id');
            $table->string('name', 50);
            $table->string('status', 20);
            $table->integer('position');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['tenant_id', 'id'], 'uq_project_columns_tenant_id_id');
            $table->unique(['tenant_id', 'project_id', 'id', 'status'], 'uq_project_columns_status');
            $table->foreign(['tenant_id', 'project_id'], 'fk_project_columns_project')->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
        });

        DB::statement('CREATE UNIQUE INDEX uq_project_columns_name ON project_columns (tenant_id, project_id, lower(name))');
        DB::statement('ALTER TABLE project_columns ADD CONSTRAINT uq_project_columns_position UNIQUE (tenant_id, project_id, position) DEFERRABLE INITIALLY IMMEDIATE');
        DB::statement("ALTER TABLE project_columns ADD CONSTRAINT chk_project_columns_status CHECK (status IN ('TODO', 'IN_PROGRESS', 'IN_REVIEW', 'DONE', 'CANCELLED'))");
        DB::statement('ALTER TABLE project_columns ADD CONSTRAINT chk_project_columns_position CHECK (position > 0)');

        DB::statement('ALTER TABLE project_columns ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE project_columns FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY tenant_isolation_project_columns ON project_columns USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");

        DB::statement('ALTER TABLE tasks ADD COLUMN column_id UUID');
        DB::statement('ALTER TABLE tasks ADD COLUMN position BIGINT');
        DB::statement('ALTER TABLE tasks ADD COLUMN board_version INTEGER NOT NULL DEFAULT 1');

        $this->fillBoards();

        // These read every row whatever the policies say, so a task the fill missed stops the migration here.
        DB::statement('ALTER TABLE tasks ALTER COLUMN column_id SET NOT NULL');
        DB::statement('ALTER TABLE tasks ALTER COLUMN position SET NOT NULL');
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT chk_tasks_position CHECK (position > 0)');
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT chk_tasks_board_version CHECK (board_version > 0)');
        DB::statement('ALTER TABLE tasks ADD CONSTRAINT fk_tasks_column FOREIGN KEY (tenant_id, project_id, column_id, status) REFERENCES project_columns (tenant_id, project_id, id, status)');
        DB::statement('CREATE UNIQUE INDEX uq_tasks_board_position ON tasks (tenant_id, project_id, column_id, position) WHERE deleted_at IS NULL');
        // For the foreign key: the unique index above leaves out the deleted tasks, which hold on to their column too.
        DB::statement('CREATE INDEX idx_tasks_column ON tasks (tenant_id, project_id, column_id, status)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE tasks DROP CONSTRAINT IF EXISTS fk_tasks_column');
        DB::statement('DROP INDEX IF EXISTS uq_tasks_board_position');
        DB::statement('DROP INDEX IF EXISTS idx_tasks_column');
        DB::statement('ALTER TABLE tasks DROP COLUMN IF EXISTS board_version');
        DB::statement('ALTER TABLE tasks DROP COLUMN IF EXISTS position');
        DB::statement('ALTER TABLE tasks DROP COLUMN IF EXISTS column_id');
        Schema::dropIfExists('project_columns');
    }

    /** One tenant after the other, in its own context: row-level security is forced on the owner of the tables too. */
    private function fillBoards(): void
    {
        foreach (DB::table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
            DB::statement("SELECT set_config('app.current_tenant_id', ?, true)", [$tenantId]);
            DB::statement(<<<'SQL'
                INSERT INTO project_columns (tenant_id, project_id, name, status, position)
                SELECT p.tenant_id, p.id, d.name, d.status, d.position
                FROM projects p
                CROSS JOIN (VALUES
                    ('Cần làm', 'TODO', 1), ('Đang làm', 'IN_PROGRESS', 2), ('Đang duyệt', 'IN_REVIEW', 3),
                    ('Hoàn thành', 'DONE', 4), ('Đã huỷ', 'CANCELLED', 5)
                ) AS d (name, status, position)
                SQL);
            DB::statement(<<<'SQL'
                UPDATE tasks t
                SET column_id = c.id, position = n.place * 1024
                FROM project_columns c,
                    (SELECT id, row_number() OVER (PARTITION BY project_id, status ORDER BY number) AS place FROM tasks) n
                WHERE n.id = t.id AND c.tenant_id = t.tenant_id AND c.project_id = t.project_id AND c.status = t.status
                SQL);
        }
        DB::statement("SELECT set_config('app.current_tenant_id', '', true)");
    }
};
