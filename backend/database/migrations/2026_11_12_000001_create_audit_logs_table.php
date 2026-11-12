<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Audit log (P1-12, docs/plan/p1-12-tenant-admin-audit-ke-hoach.md): append-only. Rows are written by the action they
// record, in its transaction, through Shared\Contracts\AuditLogger, and are never changed or removed:
// - the application and super-admin roles lose UPDATE, DELETE and TRUNCATE on the table, and
// - a trigger refuses UPDATE, DELETE and TRUNCATE for anyone, the table owner included.
// Removing old rows (retention) comes with P7: monthly partitions dropped by the owner, never DELETE.
//
// Row-level security has two policies instead of one USING clause. Reading: only the rows of the current tenant (rows
// without a tenant, such as a sign-in lockout, are seen by nobody through the application). Writing: tenant_id must be
// the current tenant, or NULL when there is none, so a request of one tenant can write neither NULL nor another tenant.
// No UPDATE or DELETE policy exists.
// Kept in step with docs/database/schema_core_identity.sql (SchemaMatchesReferenceTest).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE audit_logs (
                id UUID PRIMARY KEY DEFAULT uuidv7(),
                tenant_id UUID REFERENCES tenants (id),
                actor_id UUID,
                action VARCHAR(100) NOT NULL,
                resource_type VARCHAR(100),
                resource_id VARCHAR(255),
                old_values JSONB,
                new_values JSONB,
                ip_address INET,
                user_agent VARCHAR(1000),
                created_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        DB::statement('CREATE INDEX idx_audit_logs_tenant_created ON audit_logs (tenant_id, created_at DESC)');
        DB::statement('CREATE INDEX idx_audit_logs_tenant_action ON audit_logs (tenant_id, action)');
        DB::statement('CREATE INDEX idx_audit_logs_actor ON audit_logs (actor_id)');

        DB::statement('ALTER TABLE audit_logs ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE audit_logs FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY audit_logs_read ON audit_logs FOR SELECT
                USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)
            SQL);
        DB::statement(<<<'SQL'
            CREATE POLICY audit_logs_write ON audit_logs FOR INSERT
                WITH CHECK (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)
            SQL);

        DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON audit_logs FROM nexus_app, nexus_rls_bypass');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_logs_append_only()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                RAISE EXCEPTION 'audit_logs is append-only: % is not allowed', TG_OP USING ERRCODE = '42501';
            END;
            $$
            SQL);
        DB::statement('CREATE TRIGGER trg_audit_logs_no_change BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION audit_logs_append_only()');
        DB::statement('CREATE TRIGGER trg_audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_append_only()');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS audit_logs');
        DB::statement('DROP FUNCTION IF EXISTS audit_logs_append_only()');
    }
};
