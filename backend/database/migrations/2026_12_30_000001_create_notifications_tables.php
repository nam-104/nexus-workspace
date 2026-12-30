<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Notifications (P3-10): what one member of a tenant is told, and what they chose to be told.
     *
     * - A row says what happened and where, never the title of a task or the text of a comment: those are read when the
     *   notification is shown, with the rights the person has then.
     * - in_app and by_email are what the person had chosen when it was made; with neither there is no row. Read only counts
     *   in the app.
     * - email_taken_at is set before the email is sent, so that one is rather lost than sent twice. It is also set when the
     *   notification is left out of the email.
     * - The same thing is told once, by a key of its own for each type: a mention per comment, a due task per due date (a
     *   new date is told again). An assignment has none: a task that comes back to somebody is news.
     * - task_id is null for a comment on the project itself. actor_id has no foreign key, as in activities.
     * - Preferences: a type without a row is on in both channels.
     *
     * Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('tenant_user_id');
            $table->string('type', 30);
            $table->uuid('project_id');
            $table->uuid('task_id')->nullable();
            $table->uuid('comment_id')->nullable();
            $table->date('due_date')->nullable();
            $table->uuid('actor_id')->nullable();
            $table->boolean('in_app');
            $table->boolean('by_email');
            $table->timestampTz('read_at', 6)->nullable();
            $table->timestampTz('email_taken_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('clock_timestamp()'));

            $table->unique(['tenant_id', 'id'], 'uq_notifications_tenant_id_id');
            // The list of a person; also serves the foreign key to the membership.
            $table->index(['tenant_id', 'tenant_user_id', 'created_at', 'id'], 'idx_notifications_recipient');
            $table->index(['tenant_id', 'project_id', 'task_id'], 'idx_notifications_task');
            $table->index(['tenant_id', 'project_id', 'comment_id'], 'idx_notifications_comment');
            $table->foreign(['tenant_id', 'tenant_user_id'], 'fk_notifications_tenant_user')->references(['tenant_id', 'id'])->on('tenant_users')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id'], 'fk_notifications_project')->references(['tenant_id', 'id'])->on('projects')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'task_id'], 'fk_notifications_task')->references(['tenant_id', 'project_id', 'id'])->on('tasks')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'project_id', 'comment_id'], 'fk_notifications_comment')->references(['tenant_id', 'project_id', 'id'])->on('comments')->cascadeOnDelete();
        });

        DB::statement("CREATE UNIQUE INDEX uq_notifications_mention ON notifications (tenant_id, tenant_user_id, comment_id) WHERE type = 'comment_mentioned'");
        DB::statement("CREATE UNIQUE INDEX uq_notifications_due ON notifications (tenant_id, tenant_user_id, task_id, due_date) WHERE type = 'task_due'");
        DB::statement('CREATE INDEX idx_notifications_unread ON notifications (tenant_id, tenant_user_id) WHERE in_app AND read_at IS NULL');
        DB::statement('CREATE INDEX idx_notifications_email ON notifications (tenant_id, tenant_user_id, created_at) WHERE by_email AND email_taken_at IS NULL');

        // Each type names what it is about, and nothing else. An unknown type fits none.
        DB::statement(<<<'SQL'
            ALTER TABLE notifications ADD CONSTRAINT chk_notifications_type CHECK (
                (type = 'task_assigned' AND task_id IS NOT NULL AND comment_id IS NULL AND due_date IS NULL)
                OR (type = 'comment_mentioned' AND comment_id IS NOT NULL AND due_date IS NULL)
                OR (type = 'task_due' AND task_id IS NOT NULL AND comment_id IS NULL AND due_date IS NOT NULL)
            )
            SQL);
        DB::statement('ALTER TABLE notifications ADD CONSTRAINT chk_notifications_channel CHECK (in_app OR by_email)');
        DB::statement('ALTER TABLE notifications ADD CONSTRAINT chk_notifications_read CHECK (read_at IS NULL OR in_app)');
        DB::statement('ALTER TABLE notifications ADD CONSTRAINT chk_notifications_email_taken CHECK (email_taken_at IS NULL OR by_email)');

        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('tenant_user_id');
            $table->string('type', 30);
            $table->boolean('in_app');
            $table->boolean('by_email');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->primary(['tenant_id', 'tenant_user_id', 'type']);
            $table->foreign(['tenant_id', 'tenant_user_id'], 'fk_notification_preferences_tenant_user')->references(['tenant_id', 'id'])->on('tenant_users')->cascadeOnDelete();
        });

        DB::statement("ALTER TABLE notification_preferences ADD CONSTRAINT chk_notification_preferences_type CHECK (type IN ('task_assigned', 'comment_mentioned', 'task_due'))");

        foreach (['notifications', 'notification_preferences'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation_{$table} ON {$table} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notifications');
    }
};
