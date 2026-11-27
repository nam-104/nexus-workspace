<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Member search (GET /members): `ilike '%text%'` on a name or an e-mail address cannot use a plain b-tree index, so with
// hundreds of thousands of accounts a rare piece of an address scans the whole users table (222 ms measured, 1.8 ms with
// these indexes). pg_trgm is a trusted extension (PostgreSQL 13+): the database owner can create it. down() drops the
// two indexes only, never the extension: a database administrator may have installed it, and others may share it.
// Kept in step with docs/database/schema_core_identity.sql (SchemaMatchesReferenceTest).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE INDEX idx_users_full_name_trgm ON users USING gin (full_name gin_trgm_ops)');
        DB::statement('CREATE INDEX idx_users_email_trgm ON users USING gin (email gin_trgm_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_users_email_trgm');
        DB::statement('DROP INDEX IF EXISTS idx_users_full_name_trgm');
    }
};
