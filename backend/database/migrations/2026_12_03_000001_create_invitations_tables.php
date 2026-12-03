<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Invitations to a workspace (P2-05).
     *
     * - users.password_set_at: when the person chose a password. NULL means the account was made for an invitation and
     *   nobody knows its password yet (the random one it was given is never shown). Every account that exists today
     *   counts as having one: a hash cannot tell a random password from a chosen one, and the safe mistake is to take
     *   "chosen" (an owner still waiting for a first invitation sets the password through the reset link, as before).
     * - invitations: one per invited member, open until it is accepted or revoked. Only the SHA-256 of the token is kept.
     *   The roles to give go in invitation_roles and are written to user_roles when the invitation is accepted, so an
     *   invitation that is revoked leaves nothing behind.
     * - find_invitation_by_token: the one way to reach an invitation before a tenant is chosen (accepting needs no
     *   X-Tenant-ID). It is owned by the BYPASSRLS role like find_personal_access_token and can only answer for the
     *   SHA-256 of a token, which nobody can produce without the token.
     * Mirrors docs/database/schema_core_identity.sql.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE users ADD COLUMN password_set_at TIMESTAMPTZ(6)');
        DB::statement('UPDATE users SET password_set_at = created_at');

        Schema::create('invitations', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('tenant_user_id');
            $table->string('email');
            $table->string('token_hash', 64);
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('accepted_at', 6)->nullable();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->foreignUuid('invited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->unique(['tenant_id', 'id'], 'uq_invitations_tenant_id_id');
            $table->unique('token_hash', 'uq_invitations_token_hash');
            $table->index(['tenant_id', 'tenant_user_id'], 'idx_invitations_tenant_member');
            $table->index('invited_by_user_id', 'idx_invitations_invited_by');
            $table->foreign(['tenant_id', 'tenant_user_id'])->references(['tenant_id', 'id'])->on('tenant_users')->cascadeOnDelete();
        });

        // One open invitation per member: inviting again replaces the token of the open one (resend) rather than adding.
        DB::statement('CREATE UNIQUE INDEX uq_invitations_open ON invitations (tenant_id, tenant_user_id) WHERE accepted_at IS NULL AND revoked_at IS NULL');
        DB::statement('ALTER TABLE invitations ADD CONSTRAINT chk_invitations_email CHECK (email = lower(email))');
        DB::statement('ALTER TABLE invitations ADD CONSTRAINT chk_invitations_token_hash CHECK (token_hash ~ \'^[0-9a-f]{64}$\')');
        DB::statement('ALTER TABLE invitations ADD CONSTRAINT chk_invitations_one_end CHECK (accepted_at IS NULL OR revoked_at IS NULL)');

        Schema::create('invitation_roles', function (Blueprint $table) {
            $table->uuid('tenant_id');
            $table->uuid('invitation_id');
            $table->uuid('role_id');

            $table->primary(['tenant_id', 'invitation_id', 'role_id']);
            $table->index(['tenant_id', 'role_id'], 'idx_invitation_roles_tenant_role');
            $table->foreign(['tenant_id', 'invitation_id'])->references(['tenant_id', 'id'])->on('invitations')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles')->cascadeOnDelete();
        });

        foreach (['invitations', 'invitation_roles'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation_{$table} ON {$table} USING (tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::uuid)");
        }

        // migrate:fresh does not run down() and drops no function whose result type is not a table (this one returns its
        // own columns), so a previous copy may still exist owned by nexus_rls_bypass; only its owner can replace it, and
        // nexus_owner may SET ROLE to it (docs/database/provisioning.md).
        DB::statement('SET LOCAL ROLE nexus_rls_bypass');
        DB::statement('DROP FUNCTION IF EXISTS find_invitation_by_token(VARCHAR)');
        DB::statement('RESET ROLE');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION find_invitation_by_token(p_token_hash VARCHAR)
            RETURNS TABLE (id UUID, tenant_id UUID, expires_at TIMESTAMPTZ, accepted_at TIMESTAMPTZ, revoked_at TIMESTAMPTZ)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$
                SELECT i.id, i.tenant_id, i.expires_at, i.accepted_at, i.revoked_at
                FROM invitations i
                WHERE i.token_hash = p_token_hash
                LIMIT 1;
            $$
            SQL);
        // Grants first, then the hand-over: after the owner changes, nexus_owner no longer holds the privileges to grant.
        DB::statement('REVOKE ALL ON FUNCTION find_invitation_by_token(VARCHAR) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION find_invitation_by_token(VARCHAR) TO nexus_app');
        DB::statement('ALTER FUNCTION find_invitation_by_token(VARCHAR) OWNER TO nexus_rls_bypass');
    }

    public function down(): void
    {
        // The function belongs to nexus_rls_bypass; nexus_owner may SET ROLE to it (docs/database/provisioning.md).
        DB::statement('SET LOCAL ROLE nexus_rls_bypass');
        DB::statement('DROP FUNCTION IF EXISTS find_invitation_by_token(VARCHAR)');
        DB::statement('RESET ROLE');

        Schema::dropIfExists('invitation_roles');
        Schema::dropIfExists('invitations');
        DB::statement('ALTER TABLE users DROP COLUMN IF EXISTS password_set_at');
    }
};
