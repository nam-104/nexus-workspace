<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Integration tokens (P1-09): a token that belongs to one tenant, not to a person. Its owner ("tokenable") is the
// tenant itself, so it keeps working when the person who created it leaves; created_by_user_id only records who made it.
// Mobile tokens keep tenant_id NULL and stay owned by their user.
//
// The table now has row-level security: integration tokens are visible only inside their own tenant, mobile tokens
// (no tenant) as before. Sanctum looks a token up BEFORE any tenant is chosen, so that lookup goes through the
// function find_personal_access_token, owned by the BYPASSRLS role like list_user_tenants: it can only answer for a
// SHA-256 value, which nobody can produce without holding the secret.
// Kept in step with docs/database/schema_core_identity.sql (SchemaMatchesReferenceTest).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE personal_access_tokens ADD COLUMN tenant_id UUID REFERENCES tenants (id) ON DELETE CASCADE');
        DB::statement('ALTER TABLE personal_access_tokens ADD COLUMN created_by_user_id UUID REFERENCES users (id) ON DELETE SET NULL');
        DB::statement(<<<'SQL'
            ALTER TABLE personal_access_tokens ADD CONSTRAINT chk_personal_access_tokens_owner CHECK (
                (tenant_id IS NULL AND tokenable_type = 'user')
                OR (tenant_id IS NOT NULL AND tokenable_type = 'tenant' AND tokenable_id = tenant_id)
            )
            SQL);
        DB::statement('CREATE INDEX idx_personal_access_tokens_tenant ON personal_access_tokens (tenant_id)');
        DB::statement('CREATE INDEX idx_personal_access_tokens_created_by ON personal_access_tokens (created_by_user_id)');

        DB::statement('ALTER TABLE personal_access_tokens ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE personal_access_tokens FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY tenant_isolation_personal_access_tokens ON personal_access_tokens
                USING (tenant_id IS NULL OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION find_personal_access_token(p_token VARCHAR)
            RETURNS SETOF personal_access_tokens
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT * FROM personal_access_tokens WHERE token = p_token LIMIT 1;
            $$
            SQL);
        // Grants first, then the hand-over: after the owner changes, nexus_owner no longer holds the privileges to grant.
        DB::statement('REVOKE ALL ON FUNCTION find_personal_access_token(VARCHAR) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION find_personal_access_token(VARCHAR) TO nexus_app');
        DB::statement('ALTER FUNCTION find_personal_access_token(VARCHAR) OWNER TO nexus_rls_bypass');
    }

    public function down(): void
    {
        // The function belongs to nexus_rls_bypass; nexus_owner may SET ROLE to it (docs/database/provisioning.md).
        DB::statement('SET LOCAL ROLE nexus_rls_bypass');
        DB::statement('DROP FUNCTION IF EXISTS find_personal_access_token(VARCHAR)');
        DB::statement('RESET ROLE');

        DB::statement('DROP POLICY IF EXISTS tenant_isolation_personal_access_tokens ON personal_access_tokens');
        DB::statement('ALTER TABLE personal_access_tokens NO FORCE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE personal_access_tokens DISABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE personal_access_tokens DROP CONSTRAINT IF EXISTS chk_personal_access_tokens_owner');
        DB::statement('DROP INDEX IF EXISTS idx_personal_access_tokens_tenant');
        DB::statement('DROP INDEX IF EXISTS idx_personal_access_tokens_created_by');
        DB::statement('ALTER TABLE personal_access_tokens DROP COLUMN IF EXISTS created_by_user_id');
        DB::statement('ALTER TABLE personal_access_tokens DROP COLUMN IF EXISTS tenant_id');
    }
};
