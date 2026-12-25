<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Files attached (P3-08) to a project itself (task_id and comment_id null), to a task, or to a comment on either. The
     * row says what the file is; the file is in the storage of the tenant, at storage_path.
     *
     * - The foreign keys to the task and to the comment are apart, each with the project and no other column that may be
     *   null: PostgreSQL skips a composite key as soon as one of its columns is null, so one key naming both would check
     *   nothing for a file of a comment on a project. That a file of a comment names the task of that comment is the
     *   API's rule.
     * - original_name is what the person called the file. It is only shown and offered when downloading, never a path.
     * - A row that goes with its task or project leaves its file behind; the cleaning command removes files without a row.
     *
     * Attachments are soft-deleted; their file is removed. Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('project_id');
            $table->uuid('task_id')->nullable();
            $table->uuid('comment_id')->nullable();
            $table->string('original_name', 255);
            $table->string('mime_type', 127);
            $table->bigInteger('size_bytes');
            $table->string('storage_path', 255);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->softDeletesTz('deleted_at', 6);

            $table->unique(['tenant_id', 'id'], 'uq_attachments_tenant_id_id');
            // One row for one file: removing the file of a row must not remove that of another.
            $table->unique(['tenant_id', 'storage_path'], 'uq_attachments_storage_path');
            // The files of a task, or of the project itself (task_id null), oldest first; and those of comments.
            $table->index(['tenant_id', 'project_id', 'task_id', 'created_at'], 'idx_attachments_task');
            $table->index(['tenant_id', 'project_id', 'comment_id', 'created_at'], 'idx_attachments_comment');
            $table->index('created_by', 'idx_attachments_created_by');
            $table->foreign(['tenant_id', 'project_id'], 'fk_attachments_project')->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'task_id'], 'fk_attachments_task')->references(['tenant_id', 'project_id', 'id'])->on('tasks')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'comment_id'], 'fk_attachments_comment')->references(['tenant_id', 'project_id', 'id'])->on('comments')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE attachments ADD CONSTRAINT chk_attachments_name CHECK (original_name <> '')");
        DB::statement('ALTER TABLE attachments ADD CONSTRAINT chk_attachments_size CHECK (size_bytes > 0)');
        DB::statement('ALTER TABLE attachments ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE attachments FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY tenant_isolation_attachments ON attachments USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
