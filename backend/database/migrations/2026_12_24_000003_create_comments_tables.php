<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Comments (P3-06) on a task, or on a project itself (task_id null), and who is mentioned in them.
     *
     * - body is the Markdown as written; the HTML is made and cleaned when it is read, never stored.
     * - The foreign keys to the task and to the parent are apart, each with the project and no other column that may be
     *   null: PostgreSQL skips a composite key as soon as one of its columns is null, so a key naming both task_id and
     *   parent_comment_id would check nothing for the comments of a project. That a reply is on the same task as its
     *   parent, and that a reply has no reply of its own, are the API's rules.
     * - A mention points at the tenant membership and goes with it. That the person is in the project is the API's rule.
     *
     * Comments are soft-deleted, mentions hard-deleted. Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('comments', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('project_id');
            $table->uuid('task_id')->nullable();
            $table->uuid('parent_comment_id')->nullable();
            $table->text('body');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('edited_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_comments_tenant_id_id');
            $table->unique(['tenant_id', 'project_id', 'id'], 'uq_comments_tenant_project_id');
            // The comments of a task, or of the project itself (task_id null), oldest first; and the replies to one.
            $table->index(['tenant_id', 'project_id', 'task_id', 'created_at'], 'idx_comments_task');
            $table->index(['tenant_id', 'project_id', 'parent_comment_id', 'created_at'], 'idx_comments_parent');
            $table->index('created_by', 'idx_comments_created_by');
            $table->foreign(['tenant_id', 'project_id'], 'fk_comments_project')->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'task_id'], 'fk_comments_task')->references(['tenant_id', 'project_id', 'id'])->on('tasks')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'parent_comment_id'], 'fk_comments_parent')->references(['tenant_id', 'project_id', 'id'])->on('comments');
        });

        DB::statement('ALTER TABLE comments ADD CONSTRAINT chk_comments_body CHECK (char_length(body) BETWEEN 1 AND 10000)');
        DB::statement('ALTER TABLE comments ADD CONSTRAINT chk_comments_not_own_parent CHECK (parent_comment_id IS NULL OR parent_comment_id <> id)');

        Schema::create('comment_mentions', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('comment_id');
            $table->uuid('tenant_user_id');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->primary(['tenant_id', 'comment_id', 'tenant_user_id']);
            $table->index(['tenant_id', 'tenant_user_id'], 'idx_comment_mentions_tenant_user');
            $table->foreign(['tenant_id', 'comment_id'], 'fk_comment_mentions_comment')->references(['tenant_id', 'id'])->on('comments')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'tenant_user_id'], 'fk_comment_mentions_tenant_user')->references(['tenant_id', 'id'])->on('tenant_users')->cascadeOnDelete();
        });

        foreach (['comments', 'comment_mentions'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation_{$table} ON {$table} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_mentions');
        Schema::dropIfExists('comments');
    }
};
