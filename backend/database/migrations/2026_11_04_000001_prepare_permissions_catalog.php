<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// RBAC (P1-10): the permissions table becomes a copy of the catalog in code (App\Modules\Authorization\Domain\
// PermissionCatalog), written by authorization:sync-permissions after every migration. A code that leaves the catalog
// is marked with deprecated_at instead of being deleted, so the roles that hold it are not changed behind anyone's back.
//
// The list is global and shared by every tenant, so the application role may read it but not change it: a bug or an
// injection in tenant code cannot invent a permission. The BYPASSRLS role keeps writing (platform jobs, test set-up).
// Kept in step with docs/database/schema_core_identity.sql (SchemaMatchesReferenceTest).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE permissions ADD COLUMN deprecated_at TIMESTAMP(6) WITH TIME ZONE');
        DB::statement('REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON TABLE permissions FROM nexus_app');
    }

    public function down(): void
    {
        DB::statement('GRANT INSERT, UPDATE, DELETE ON TABLE permissions TO nexus_app');
        DB::statement('ALTER TABLE permissions DROP COLUMN IF EXISTS deprecated_at');
    }
};
