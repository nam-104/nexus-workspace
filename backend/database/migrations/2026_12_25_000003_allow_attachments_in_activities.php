<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An activity can be about an attached file (P3-08).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->allow("'project', 'project_column', 'project_label', 'sprint', 'task', 'comment', 'attachment'");
    }

    /** The activities of files stay (the table only grows), so the narrower rule is for new rows only. */
    public function down(): void
    {
        $this->allow("'project', 'project_column', 'project_label', 'sprint', 'task', 'comment'", ' NOT VALID');
    }

    private function allow(string $kinds, string $how = ''): void
    {
        DB::statement('ALTER TABLE activities DROP CONSTRAINT chk_activities_subject_type');
        DB::statement("ALTER TABLE activities ADD CONSTRAINT chk_activities_subject_type CHECK (subject_type IN ({$kinds})){$how}");
    }
};
