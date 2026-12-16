<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The imports of a workspace (P2-08): one row per file that somebody asked to import, from the moment it is accepted until
     * its report has been read.
     *
     * - file_path points at the uploaded file in the temporary area of the workspace and is cleared as soon as the file has
     *   been dealt with: the file may hold salaries and ID numbers, and nothing keeps it after the job.
     * - errors is the report: at most 500 entries, each saying the row, the column and what is wrong (never the value, which
     *   may be confidential); error_count is how many there were in all.
     * - One import at a time for a workspace (uq_import_jobs_active): a second file is refused until the first has ended.
     * Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE import_jobs (
                id UUID PRIMARY KEY DEFAULT uuidv7(),
                tenant_id UUID NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                kind VARCHAR(30) NOT NULL,
                mode VARCHAR(10) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
                file_path VARCHAR(255),
                total_rows INTEGER,
                created_count INTEGER NOT NULL DEFAULT 0,
                error_count INTEGER NOT NULL DEFAULT 0,
                errors JSONB,
                created_by_user_id UUID REFERENCES users(id) ON DELETE SET NULL,
                started_at TIMESTAMP(6) WITH TIME ZONE,
                finished_at TIMESTAMP(6) WITH TIME ZONE,
                created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP(6) WITH TIME ZONE NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT uq_import_jobs_tenant_id_id UNIQUE (tenant_id, id),
                CONSTRAINT chk_import_jobs_kind CHECK (kind IN ('EMPLOYEES')),
                CONSTRAINT chk_import_jobs_mode CHECK (mode IN ('DRY_RUN', 'COMMIT')),
                CONSTRAINT chk_import_jobs_status CHECK (status IN ('PENDING', 'RUNNING', 'SUCCEEDED', 'FAILED')),
                CONSTRAINT chk_import_jobs_counts CHECK ((total_rows IS NULL OR total_rows >= 0) AND created_count >= 0 AND error_count >= 0),
                CONSTRAINT chk_import_jobs_errors CHECK (errors IS NULL OR (jsonb_typeof(errors) = 'array' AND jsonb_array_length(errors) <= 500)),
                CONSTRAINT chk_import_jobs_finished CHECK ((status IN ('SUCCEEDED', 'FAILED')) = (finished_at IS NOT NULL))
            )
            SQL);
        DB::statement("CREATE UNIQUE INDEX uq_import_jobs_active ON import_jobs (tenant_id, kind) WHERE status IN ('PENDING', 'RUNNING')");
        DB::statement('CREATE INDEX idx_import_jobs_tenant_created ON import_jobs (tenant_id, created_at DESC)');
        DB::statement('CREATE INDEX idx_import_jobs_created_by ON import_jobs (created_by_user_id)');

        DB::statement('ALTER TABLE import_jobs ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE import_jobs FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY tenant_isolation_import_jobs ON import_jobs USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS import_jobs');
    }
};
