<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Failed queue jobs (P1-16, step 16.4). One platform table, no row-level security: a job of any workspace, or of none (a
// password reset mail), lands here with its whole payload, so nothing a request runs may read it. The application role
// (the worker that logs the failure) can only INSERT; reading, retrying and deleting are done by an operator as the
// super-admin role (QUEUE_FAILED_CONNECTION=pgsql_admin php artisan queue:failed).
// Kept in step with docs/database/schema_core_identity.sql (SchemaMatchesReferenceTest).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE failed_jobs (
                id UUID PRIMARY KEY DEFAULT uuidv7(),
                uuid VARCHAR(255) NOT NULL UNIQUE,
                connection TEXT NOT NULL,
                queue TEXT NOT NULL,
                payload TEXT NOT NULL,
                exception TEXT NOT NULL,
                failed_at TIMESTAMPTZ(0) NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);

        DB::statement('REVOKE SELECT, UPDATE, DELETE, TRUNCATE ON failed_jobs FROM nexus_app');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS failed_jobs');
    }
};
