<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Platform administrators (P1-12, docs/plan/p1-12-tenant-admin-audit-ke-hoach.md): the people who may use /admin/*.
// No API grants it. Rows are added and removed by the artisan commands platform-admin:grant and :revoke, which run as the
// super-admin role (nexus_rls_bypass); the application role can only read the table, so a request that has been taken
// over cannot make anyone an administrator.
// Kept in step with docs/database/schema_core_identity.sql (SchemaMatchesReferenceTest).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE platform_admins (
                user_id UUID PRIMARY KEY REFERENCES users (id) ON DELETE CASCADE,
                created_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);

        DB::statement('REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON platform_admins FROM nexus_app');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS platform_admins');
    }
};
